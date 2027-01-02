<?php

declare(strict_types=1);

namespace Modules\Assistant\Services;

use Illuminate\Support\Facades\Validator;
use Modules\Assistant\Contracts\WriteTool;
use Modules\Assistant\DTO\Asked;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Enums\ActionStatus;
use Modules\Assistant\Enums\ToolOutcome;
use Modules\Assistant\Exceptions\NotReady;
use Modules\Assistant\Models\Action;
use Modules\Assistant\Models\Event;
use Modules\Assistant\Models\Import;
use Modules\Assistant\Models\Message;
use Modules\Assistant\Models\Turn;
use Modules\Assistant\Support\Words;
use Modules\Assistant\Tools\ChangeRecordTool;
use Modules\Assistant\Tools\FillProfilesTool;
use Modules\User\Models\User;
use Throwable;

/**
 * Changes, from the card to the result. The model can only put a card in front of the user: the
 * routes that confirm one need the user's own login, and the model never learns the card's id.
 */
class ActionService
{
    public function __construct(
        private readonly AssistantAccess $access,
        private readonly Toolbox $toolbox,
        private readonly EventLog $log,
    ) {}

    /**
     * @param  array<string, mixed>  $arguments  validated
     * @param  list<string>|null  $refused  gets what the user has no permission for
     *
     * @throws NotReady
     */
    public function propose(WriteTool $tool, array $arguments, Turn $turn, Viewer $viewer, ?array &$refused = null, ?Asked $asked = null): Action
    {
        $proposal = $tool->prepare($arguments, $viewer, $this->said($turn->conversation_id, $asked?->ask));
        $refused = $proposal->refused;

        // One open card per chat: a new one replaces the one before.
        Action::query()->where('conversation_id', $turn->conversation_id)
            ->where('status', ActionStatus::PENDING)
            ->update(['status' => ActionStatus::CANCELLED]);

        return Action::query()->create([
            'company_id' => $turn->company_id,
            'user_id' => $turn->user_id,
            'conversation_id' => $turn->conversation_id,
            'turn_id' => $turn->id,
            'tool' => $tool->name(),
            'status' => ActionStatus::PENDING,
            'arguments' => $arguments,
            'card' => [
                'title' => $tool->title($arguments),
                'lines' => $proposal->lines,
                'warning' => $proposal->warning,
                ...($proposal->groups === [] ? [] : ['groups' => $proposal->groups]),
                // Read the same way again when the button is pressed. Not for the dashboard.
                ...($asked === null ? [] : ['asked' => $asked->ask]),
            ],
            'fingerprint' => $proposal->fingerprint(),
            'expires_at' => now()->addSeconds(config($proposal->groups === [] ? 'assistant.action_ttl_seconds' : 'assistant.import.review_seconds')),
        ]);
    }

    /**
     * Small models add a record again when the user goes on talking about the one they have just added,
     * and edit one that is still on its card.
     *
     * @param  array<string, mixed>  $arguments  validated
     * @return array<string, mixed>
     */
    public function inChat(WriteTool $tool, array $arguments, Turn $turn, ?Asked $asked = null): array
    {
        if ($tool instanceof FillProfilesTool) {
            $arguments['import'] = Import::query()->where(['conversation_id' => $turn->conversation_id, 'user_id' => $turn->user_id])->latest()->value('id');
        }
        $last = Action::query()->where('conversation_id', $turn->conversation_id)->latest()->first();

        if ($tool instanceof ChangeRecordTool) {
            $arguments = $tool->asWritten($tool->tidy($arguments), $this->said($turn->conversation_id, $asked?->ask));
        }
        if ($tool instanceof ChangeRecordTool && ($open = $this->unfinished($turn)) !== null) {
            return $tool->correcting($arguments, $open);
        }
        if (! $tool instanceof ChangeRecordTool || $last?->tool !== $tool->name()) {
            return $arguments;
        }

        return match ($last->status) {
            ActionStatus::DONE => $tool->goingOn($arguments, $last->arguments),
            ActionStatus::PENDING => $tool->correcting($arguments, $last->arguments),
            default => $arguments,
        };
    }

    /**
     * What the user was asked to complete in their last message, when there is no card for it yet.
     *
     * @return array<string, mixed>|null
     */
    private function unfinished(Turn $turn): ?array
    {
        $before = Message::query()->where(['conversation_id' => $turn->conversation_id, 'role' => 'user'])->where('turn_id', '!=', $turn->id)
            ->orderByDesc('position')->value('turn_id');
        $last = Event::query()->where('turn_id', $before)->latest()->first();

        return $last?->tool === 'change_record' && $last->outcome === ToolOutcome::ASKED ? $last->arguments : null;
    }

    public function confirm(User $user, string $id): Action
    {
        $action = $this->actionOf($user, $id);

        // Only one request gets past this line, however often the button was pressed.
        $started = Action::query()->whereKey($action->id)
            ->where('status', ActionStatus::PENDING)->where('expires_at', '>', now())
            ->update(['status' => ActionStatus::RUNNING]);
        if (! $started) {
            return $action->refresh();
        }

        // The result is written in the language of the card.
        app()->setLocale(Words::languageOf($action->card['title']));
        $startedAt = microtime(true);
        [$status, $outcome, $message, $reason] = $this->run($action, $user);
        $action->update(['status' => $status, 'message' => mb_substr($message, 0, 500)]);
        $this->log->write($action, $action->tool, $outcome, $action->arguments, $startedAt, $reason);

        return $action;
    }

    public function cancel(User $user, string $id): Action
    {
        $action = $this->actionOf($user, $id);
        $cancelled = Action::query()->whereKey($action->id)
            ->where('status', ActionStatus::PENDING)
            ->update(['status' => ActionStatus::CANCELLED]);

        if ($cancelled) {
            $this->log->write($action, $action->tool, ToolOutcome::CANCELLED, $action->arguments, microtime(true));
        }

        return $action->refresh();
    }

    /**
     * Everything is checked again: minutes may have passed since the card was written.
     *
     * @return array{0: ActionStatus, 1: ToolOutcome, 2: string, 3: string|null}
     */
    private function run(Action $action, User $user): array
    {
        $refuse = fn (ToolOutcome $outcome, string $message, string $reason) => [ActionStatus::FAILED, $outcome, $message, $reason];

        $tool = $this->toolbox->find($action->tool);
        if (! $tool instanceof WriteTool || ! $this->access->isOpenFor($user)) {
            return $refuse(ToolOutcome::REFUSED, __('assistant.action_failed'), 'switched off');
        }

        try {
            $arguments = Validator::make($action->arguments, $tool->rules())->validate();
            if (! $this->toolbox->allows($tool, $arguments)) {
                return $refuse(ToolOutcome::REFUSED, $this->toolbox->refusal($tool, $arguments), 'missing permission');
            }

            $viewer = $this->access->viewer($user, 'local');
            $proposal = $tool->prepare($arguments, $viewer, $this->said($action->conversation_id, $action->card['asked'] ?? null));
            if (! hash_equals($action->fingerprint, $proposal->fingerprint())) {
                return $refuse(ToolOutcome::REFUSED, __('assistant.changed'), 'changed since the card');
            }

            return [ActionStatus::DONE, ToolOutcome::CONFIRMED, $tool->execute($proposal->payload, $viewer), null];
        } catch (NotReady $e) {
            return $refuse(ToolOutcome::REFUSED, $e->getMessage(), 'not possible any more');
        } catch (Throwable $e) {
            // Its message can hold a database error, so the user gets a fixed sentence.
            report($e);

            return $refuse(ToolOutcome::FAILED, __('assistant.action_failed'), $e::class);
        }
    }

    private function actionOf(User $user, string $id): Action
    {
        return Action::query()->where('user_id', $user->id)->where('company_id', $user->company_id)->findOrFail($id);
    }

    public function lastSaid(string $conversationId): string
    {
        return (string) Message::query()->where('conversation_id', $conversationId)->where('role', 'user')->orderByDesc('position')->value('content');
    }

    private function said(string $conversationId, ?string $asked = null): string
    {
        return Message::query()->where('conversation_id', $conversationId)->where('role', 'user')
            ->orderBy('position')->pluck('content')->when($asked, fn ($said) => $said->push($asked))->implode("\n");
    }
}

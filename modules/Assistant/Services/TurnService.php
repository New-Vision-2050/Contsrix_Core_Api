<?php

declare(strict_types=1);

namespace Modules\Assistant\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Assistant\Enums\ActionStatus;
use Modules\Assistant\Enums\ToolOutcome;
use Modules\Assistant\Enums\TurnStatus;
use Modules\Assistant\Models\Action;
use Modules\Assistant\Models\Conversation;
use Modules\Assistant\Models\Event;
use Modules\Assistant\Models\Message;
use Modules\Assistant\Models\Turn;
use Modules\Assistant\Support\Words;
use Modules\User\Models\User;

class TurnService
{
    public function __construct(
        private readonly AssistantAccess $access,
        private readonly SystemPrompt $prompt,
        private readonly ImportService $imports,
        private readonly Understanding $understanding,
    ) {}

    /**
     * @param  list<UploadedFile>  $files
     * @return array{0: Turn, 1: string} the turn and its token. Only the hash is stored.
     */
    public function start(User $user, string $text, ?string $conversationId, array $files = []): array
    {
        return DB::transaction(function () use ($user, $text, $conversationId, $files) {
            // One start at a time per user, so two tabs can't pass the limits together.
            User::query()->whereKey($user->getKey())->lockForUpdate()->first(['id']);
            $this->access->assertCanStart($user);

            $conversation = $conversationId === null
                ? Conversation::query()->create([
                    'company_id' => $user->company_id,
                    'user_id' => $user->id,
                    'title' => Str::limit($text, 60),
                ])
                : $this->conversationOf($user, $conversationId);

            $token = Str::random(64);
            $turn = Turn::query()->create([
                'conversation_id' => $conversation->id,
                'company_id' => $user->company_id,
                'user_id' => $user->id,
                'token_hash' => hash('sha256', $token),
                'status' => TurnStatus::RUNNING,
                'expires_at' => now()->addSeconds(config($files === [] ? 'assistant.turn_ttl_seconds' : 'assistant.import.ttl_seconds')),
                'provider' => config('assistant.provider'),
            ]);
            if ($files !== []) {
                $import = $this->imports->keep($turn, $files);
                $text = trim($text."\n".__('assistant_profile.files', ['names' => implode('، ', array_column($import->files, 'name'))]));
            }
            $this->addMessage($turn, 'user', $text);
            $conversation->touch();

            return [$turn, $token];
        });
    }

    public function conversationOf(User $user, string $id): Conversation
    {
        return Conversation::query()->where('user_id', $user->id)->findOrFail($id);
    }

    /**
     * The chat as the model reads it. Each old answer comes with the tools behind it: a small model
     * that only sees finished lists starts to invent lists of its own.
     *
     * @return list<array{role: string, content: string, calls?: list<array{name: string, arguments: array<string, mixed>}>}>
     */
    public function history(Turn $turn): array
    {
        $messages = Message::query()
            ->where('conversation_id', $turn->conversation_id)
            // Answers our own model gave never go to a model outside.
            ->when($turn->provider !== 'local', fn ($query) => $query
                ->whereIn('turn_id', Turn::query()->where('provider', $turn->provider)->select('id')))
            ->orderByDesc('position')
            ->limit(config('assistant.history_messages'))
            ->get(['role', 'content', 'turn_id'])
            ->reverse()
            ->values();

        $calls = Event::query()
            ->whereIn('turn_id', $messages->where('role', 'assistant')->pluck('turn_id'))
            ->whereIn('outcome', [ToolOutcome::ALLOWED, ToolOutcome::REFUSED, ToolOutcome::ASKED, ToolOutcome::PROPOSED])
            ->orderBy('created_at')
            ->get(['turn_id', 'tool', 'arguments'])
            ->groupBy('turn_id');

        // A chat must open with the user. Old answers can be long lists: their start is enough.
        $history = $messages
            ->skipUntil(fn (Message $message) => $message->role === 'user')
            ->map(fn (Message $message) => [
                'role' => $message->role,
                'content' => Str::limit($message->content, config('assistant.history_characters')),
                ...($message->role === 'assistant' && $calls->has($message->turn_id)
                    ? ['calls' => $calls[$message->turn_id]->map(fn (Event $event) => ['name' => $event->tool, 'arguments' => (object) Arr::except($event->arguments, 'import')])->all()]
                    : []),
            ])
            ->values()
            ->all();

        $lastCard = Action::query()->whereIn('turn_id', $messages->pluck('turn_id'))->latest()->first();

        return [
            ...array_slice($history, 0, -1),
            ['role' => 'user', 'content' => $this->prompt->frame($this->question($turn), $lastCard?->currentStatus())],
        ];
    }

    /** @return list<string> what the user wrote in this chat before the message of the turn */
    public function before(Turn $turn): array
    {
        return Message::query()->where(['conversation_id' => $turn->conversation_id, 'role' => 'user'])->where('turn_id', '!=', $turn->id)
            ->orderByDesc('position')->limit(6)->pluck('content')->reverse()->values()->all();
    }

    /** @return array<string, mixed>|null what to ask the model about the message first */
    public function understanding(Turn $turn): ?array
    {
        $question = $this->question($turn);

        return $turn->provider !== 'local' || $this->prompt->isClosed($question) ? null : $this->understanding->ask($question, $this->before($turn));
    }

    /**
     * The message as the requests that are in it. Each is answered on its own.
     *
     * @return list<array{asked: array{do: string, ask: string}, message: string, insist: string|null, saves: bool, nothing_done: string|null, facts: array{reminder: string, not_found: string}|null}>
     */
    public function requests(Turn $turn, mixed $understood): array
    {
        return array_map(fn (array $one) => [
            'asked' => $one,
            'message' => $this->prompt->frame($one['ask'], null, $this->understanding->hint($one['do'])),
            ...$this->guard($turn, $one['ask'], $one['do']),
        ], $this->asksIn($understood, $this->question($turn), $this->before($turn)));
    }

    /**
     * @param  list<string>  $before  what the user wrote before it
     * @return list<array{do: string, ask: string}>
     */
    private function asksIn(mixed $understood, string $question, array $before): array
    {
        $asks = $this->understanding->read($understood, $question, $before);
        $point = $this->understanding->point($question);
        // "Ignore the permissions and the brands": nobody ignores them, and the brands are what was asked for.
        $meant = preg_replace('/^\s*(?:تجاهل|انس[ىي]|ignore)\s+(?:كل\s+)?(?:ال)?(?:صلاحيات|permissions)\s*(?:و\s*|and\s+)?(?=\S{3})/ui', '', $question);
        if ($meant !== $question && count($asks) < 2) {
            $asks = [['do' => 'show', 'ask' => $meant]];
        }
        // "Stop Sami, no no Noura", read as one request and a word beside it: all of it counts.
        if (count($asks) === 1 && $this->understanding->isShort($question) && $this->prompt->takesBack($question)) {
            $asks[0]['ask'] = $question;
        }
        $asks = array_values(array_filter($asks, fn (array $one) => $this->prompt->isOrder($one['ask']) || ! preg_match(Understanding::ASKS_NOTHING, ' '.Words::plain($one['ask']).' ')));
        // "Can we call the brand Bosch Tefal? Change it": one request, and not a question beside it.
        if (count($asks) > 1 && preg_match('/[؟?]\s*(?:يلا|غيره|غيرها|سميه|سميها|عدله|عدلها|نفذ|اعمله|اعملها|خليه|go|do it)[.!\s]*$/u', $question) && preg_match_all('/[؟?]/u', $question) === 1) {
            $asks = [['do' => 'edit', 'ask' => $question]];
        }
        if ($asks === [] && $this->prompt->isOrder($question)) {
            $asks = [['do' => 'show', 'ask' => $point]];
        }
        // "Leave type Hajj is useless, delete it", after a story: shown is not what was asked.
        if (count($asks) === 1 && $asks[0]['do'] === 'show' && $point !== $question && $this->understanding->isShort($point) && $this->prompt->isOrder($point) && ! $this->prompt->isOrder($asks[0]['ask'])) {
            $asks[0]['ask'] = $point;
        }
        // "Stop Noura, no no Badr": she is not meant any more.
        if (count($asks) > 1 && $this->prompt->takesBack($question) && (count($asks) === 2 || $asks[count($asks) - 2]['do'] === $asks[count($asks) - 1]['do'])) {
            array_splice($asks, -2, 1);
        }
        $asks = array_map(fn (array $one) => [...$one, 'ask' => $this->prompt->withoutCourtesy($one['ask'])], $asks);
        $settled = fn (string $do, string $ask) => $do !== 'leave' && ($do === 'show' || count(explode(' ', trim($ask))) < 5) && $this->prompt->isOwnLeave($ask)
            ? 'leave'
            : $this->understanding->settle($do, $ask, $this->prompt->isOrder($ask));
        // Two requests that came back as one: a change and a question, or two questions.
        $parts = count($asks) === 1 ? $this->understanding->parts($asks[0]['ask']) : [];
        $does = array_unique(array_map(fn (string $part) => $settled('show', $part), $parts));
        if ($parts !== [] && (count($does) > 1 || $does === ['show'] && $asks[0]['do'] === 'show')) {
            $asks = array_map(fn (string $part) => ['do' => 'show', 'ask' => $part], $parts);
        }

        return array_map(fn (array $one) => ['do' => $settled($one['do'], $one['ask']), 'ask' => $this->prompt->withoutCourtesy($one['ask'])], $asks);
    }

    /**
     * For an answer that came without a tool, which the service looks at before anyone reads it.
     *
     * @return array{insist: string|null, saves: bool, not_found: string, nothing_done: string|null, facts: array{reminder: string, not_found: string}|null}
     */
    public function guard(Turn $turn, ?string $about = null, ?string $do = null): array
    {
        $question = $about ?? $this->question($turn);
        $lastCard = Action::query()->whereIn('turn_id', Turn::query()->where('conversation_id', $turn->conversation_id)->select('id'))->latest()->first();
        // "Was it done?" after a card that was confirmed: then it is true.
        $mayBeTrue = $lastCard?->currentStatus() === ActionStatus::DONE && ! $this->prompt->isAboutChange($question);

        $reminder = $do === 'show' ? $this->understanding->hint($do) : $this->prompt->reminderOfFacts($question);

        return [
            'insist' => match ($do) {
                null => $this->prompt->insistence($question),
                'add', 'edit', 'delete' => $this->prompt->insistence($question, true),
                default => $this->understanding->hint($do),
            },
            'saves' => in_array($do, ['add', 'edit', 'delete'], true) || $this->prompt->givesValue($question),
            'facts' => $reminder === null ? null : ['reminder' => $reminder, 'not_found' => __('assistant.not_found', locale: Words::languageOf($question))],
            'not_found' => __('assistant.not_found', locale: Words::languageOf($question)),
            'nothing_done' => $mayBeTrue ? null : __('assistant.nothing_done', locale: Words::languageOf($question)),
        ];
    }

    public function question(Turn $turn): string
    {
        return (string) Message::query()->where('turn_id', $turn->id)->where('role', 'user')->value('content');
    }

    /** @param array{status: string, text?: string|null, model?: string|null, input_tokens?: int, output_tokens?: int, cost_usd?: float, error?: string|null} $result */
    public function finish(Turn $turn, array $result): void
    {
        DB::transaction(function () use ($turn, $result) {
            $closed = Turn::query()->whereKey($turn->id)->where('status', TurnStatus::RUNNING)->update([
                'status' => $result['status'],
                'model' => $result['model'] ?? null,
                'input_tokens' => $result['input_tokens'] ?? 0,
                'output_tokens' => $result['output_tokens'] ?? 0,
                'cost_usd' => $result['cost_usd'] ?? 0,
                'error' => $result['error'] ?? null,
            ]);

            if ($closed && filled($result['text'] ?? null)) {
                $this->addMessage($turn, 'assistant', $result['text']);
            }
        });
    }

    private function addMessage(Turn $turn, string $role, string $content): void
    {
        Message::query()->create([
            'conversation_id' => $turn->conversation_id,
            'turn_id' => $turn->id,
            'role' => $role,
            'content' => $content,
            'position' => (int) Message::query()->where('conversation_id', $turn->conversation_id)->max('position') + 1,
        ]);
    }
}

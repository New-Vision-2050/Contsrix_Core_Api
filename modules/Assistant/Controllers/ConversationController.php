<?php

declare(strict_types=1);

namespace Modules\Assistant\Controllers;

use App\Exceptions\CustomException;
use BasePackage\Shared\Presenters\Json;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Modules\Assistant\Models\Action;
use Modules\Assistant\Models\Conversation;
use Modules\Assistant\Models\Import;
use Modules\Assistant\Models\Message;
use Modules\Assistant\Requests\SendMessageRequest;
use Modules\Assistant\Services\AssistantAccess;
use Modules\Assistant\Services\ImportService;
use Modules\Assistant\Services\Toolbox;
use Modules\Assistant\Services\TurnService;

/**
 * A user's own chats. Nobody reads someone else's, not even an admin.
 */
class ConversationController extends Controller
{
    public function __construct(
        private readonly AssistantAccess $access,
        private readonly TurnService $turns,
        private readonly Toolbox $toolbox,
        private readonly ImportService $imports,
    ) {}

    public function status(): JsonResponse
    {
        $user = auth()->user();
        $enabled = $this->access->isOpenFor($user);

        return Json::item([
            'enabled' => $enabled,
            'files' => $enabled && $this->takesFiles() ? [
                'max' => config('assistant.import.max_files'),
                'max_kilobytes' => config('assistant.import.max_kilobytes'),
                'extensions' => [...array_keys(ImportService::KINDS), 'zip'],
            ] : null,
            'remaining_today' => $enabled ? $this->access->remainingToday($user) : 0,
        ]);
    }

    public function index(): JsonResponse
    {
        return Json::items(
            Conversation::query()->where('user_id', auth()->id())->latest('updated_at')->limit(30)->get()
                ->map(fn (Conversation $conversation) => $this->present($conversation))->all(),
        );
    }

    public function show(string $id): JsonResponse
    {
        $conversation = $this->turns->conversationOf(auth()->user(), $id);
        $actions = Action::query()->where('conversation_id', $conversation->id)->get()->keyBy('turn_id');

        return Json::item([
            ...$this->present($conversation),
            'messages' => $conversation->messages->map(fn (Message $message) => [
                'id' => $message->id,
                'role' => $message->role,
                'text' => $message->content,
                'created_at' => $message->created_at?->toIso8601String(),
                'card' => $message->role === 'assistant' ? $actions->get($message->turn_id)?->present() : null,
            ])->all(),
        ]);
    }

    public function destroy(string $id): JsonResponse
    {
        $conversation = $this->turns->conversationOf(auth()->user(), $id);
        Import::query()->where('conversation_id', $conversation->id)->get()->each($this->imports->forget(...));
        $conversation->messages()->delete();
        $conversation->delete();

        return Json::success('success');
    }

    public function send(SendMessageRequest $request): JsonResponse
    {
        $files = array_values($request->validated('files') ?? []);
        if ($files !== [] && ! $this->takesFiles()) {
            throw new CustomException(__('assistant_profile.no_files_here'), 422);
        }

        [$turn, $token] = $this->turns->start(
            auth()->user(),
            (string) $request->validated('text'),
            $request->validated('conversation_id'),
            $files,
        );

        return Json::item([
            'conversation_id' => $turn->conversation_id,
            'turn_id' => $turn->id,
            // Opens the answer stream (/assistant-stream) of this turn only, for a few minutes.
            'stream_token' => $token,
        ]);
    }

    private function takesFiles(): bool
    {
        return config('assistant.provider') === 'local' && $this->toolbox->find('fill_profiles') !== null;
    }

    /** @return array<string, mixed> */
    private function present(Conversation $conversation): array
    {
        return [
            'id' => $conversation->id,
            'title' => $conversation->title,
            'updated_at' => $conversation->updated_at?->toIso8601String(),
        ];
    }
}

<?php

declare(strict_types=1);

namespace Modules\Assistant\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Assistant\Models\Turn;
use Modules\Assistant\Requests\FinishTurnRequest;
use Modules\Assistant\Services\AssistantAccess;
use Modules\Assistant\Services\SystemPrompt;
use Modules\Assistant\Services\ToolRegistry;
use Modules\Assistant\Services\TurnService;

/**
 * What the assistant service may do during one turn.
 */
class TurnController extends Controller
{
    public function __construct(
        private readonly AssistantAccess $access,
        private readonly SystemPrompt $prompt,
        private readonly ToolRegistry $tools,
        private readonly TurnService $turns,
    ) {}

    public function context(Request $request): JsonResponse
    {
        $turn = $this->turn($request);

        return response()->json([
            'provider' => $turn->provider,
            'max_steps' => config('assistant.max_steps'),
            'system' => $this->prompt->text(),
            'tools' => $this->tools->availableToCurrentUser(),
            'messages' => $this->turns->history($turn),
        ]);
    }

    public function tool(Request $request, string $tool): JsonResponse
    {
        $turn = $this->turn($request);

        return response()->json($this->tools->call(
            $tool,
            (array) $request->json('arguments', []),
            $turn,
            $this->access->viewer(auth()->user(), $turn->provider),
        ));
    }

    public function finish(FinishTurnRequest $request): JsonResponse
    {
        $this->turns->finish($this->turn($request), $request->validated());

        return response()->json(['ok' => true]);
    }

    private function turn(Request $request): Turn
    {
        return $request->attributes->get('assistant_turn');
    }
}

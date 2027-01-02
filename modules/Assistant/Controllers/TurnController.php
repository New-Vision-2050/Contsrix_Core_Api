<?php

declare(strict_types=1);

namespace Modules\Assistant\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Modules\Assistant\DTO\Asked;
use Modules\Assistant\Models\Import;
use Modules\Assistant\Models\Turn;
use Modules\Assistant\Requests\FinishTurnRequest;
use Modules\Assistant\Services\AssistantAccess;
use Modules\Assistant\Services\ImportService;
use Modules\Assistant\Services\SystemPrompt;
use Modules\Assistant\Services\Toolbox;
use Modules\Assistant\Services\ToolRegistry;
use Modules\Assistant\Services\TurnService;
use Modules\Assistant\Support\Words;

/**
 * What the assistant service may do during one turn.
 */
class TurnController extends Controller
{
    public function __construct(
        private readonly AssistantAccess $access,
        private readonly SystemPrompt $prompt,
        private readonly Toolbox $toolbox,
        private readonly ToolRegistry $tools,
        private readonly TurnService $turns,
        private readonly ImportService $imports,
    ) {}

    /** The part of every question that never changes. The service keeps the model warm with it. */
    public function prompt(): JsonResponse
    {
        return response()->json([
            'provider' => config('assistant.provider'),
            'system' => $this->prompt->text(),
            'tools' => $this->toolbox->definitions(),
        ]);
    }

    public function context(Request $request): JsonResponse
    {
        $turn = $this->turn($request);
        $import = $this->imports->of($turn);

        return response()->json([
            'provider' => $turn->provider,
            'max_steps' => config('assistant.max_steps'),
            'system' => $this->prompt->text(),
            'tools' => $this->toolbox->definitions(),
            'messages' => $this->turns->history($turn),
            ...$this->turns->guard($turn),
            'understand' => $import === null ? $this->turns->understanding($turn) : null,
            // Files go through fixed steps. The model is asked about them, but does not decide what happens.
            'files' => $import?->files,
        ]);
    }

    public function tool(Request $request, string $tool): JsonResponse
    {
        $turn = $this->turn($request);
        app()->setLocale(Words::languageOf($this->turns->question($turn)));

        return response()->json($this->tools->call(
            $tool,
            (array) $request->json('arguments', []),
            $turn,
            $this->access->viewer(auth()->user(), $turn->provider),
            Asked::from($request->json('asked')),
        ));
    }

    /** What the model made of the message. Answers what to put to it, one request at a time. */
    public function understood(Request $request): JsonResponse
    {
        return response()->json(['requests' => $this->turns->requests($this->turn($request), $request->json('answer'))]);
    }

    public function file(Request $request, string $file): Response
    {
        return response($this->imports->content($this->import($request), $file), 200, ['Content-Type' => 'application/octet-stream']);
    }

    /** The text of the files is here. Answers what the model still has to say about it. */
    public function read(Request $request): JsonResponse
    {
        $texts = array_filter((array) $request->json('texts', []), is_string(...));

        return response()->json(['asks' => $this->imports->questions($this->import($request), $texts)]);
    }

    /** The answers of the model are here. Ends in a card, or in what is missing for one. */
    public function fill(Request $request): JsonResponse
    {
        $turn = $this->turn($request);
        $this->imports->finish($this->import($request), (array) $request->json('answers', []), $request->boolean('is_cut'));

        return response()->json($this->tools->call('fill_profiles', [], $turn, $this->access->viewer(auth()->user(), $turn->provider)));
    }

    private function import(Request $request): Import
    {
        $turn = $this->turn($request);
        app()->setLocale(Words::languageOf($this->turns->question($turn)));

        return $this->imports->of($turn) ?? abort(404);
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

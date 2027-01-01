<?php

declare(strict_types=1);

namespace Modules\Assistant\Controllers;

use BasePackage\Shared\Presenters\Json;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Modules\Assistant\Services\ActionService;

/** The buttons on a confirmation card. */
class ActionController extends Controller
{
    public function __construct(private readonly ActionService $actions) {}

    public function confirm(string $id): JsonResponse
    {
        return Json::item($this->actions->confirm(auth()->user(), $id)->present());
    }

    public function cancel(string $id): JsonResponse
    {
        return Json::item($this->actions->cancel(auth()->user(), $id)->present());
    }
}

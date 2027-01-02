<?php

declare(strict_types=1);

namespace Modules\Audit\Controllers;

use BasePackage\Shared\Presenters\Json;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Audit\Handlers\DeleteAuditHandler;
use Modules\Audit\Presenters\AuditPresenter;
use Modules\Audit\Requests\DeleteAuditRequest;
use Modules\Audit\Requests\GetAuditListRequest;
use Modules\Audit\Requests\GetAuditRequest;
use Modules\Audit\Services\AuditCRUDService;
use Modules\RoleAndPermission\Access\AccessRecords;
use Modules\RoleAndPermission\Access\AccessRefusals;
use Modules\RoleAndPermission\Access\AccessSwitches;
use Modules\RoleAndPermission\Access\ApiAccess;
use OwenIt\Auditing\Models\Audit;
use Ramsey\Uuid\Uuid;

class AuditController extends Controller
{
    public function __construct(
        private AuditCRUDService   $auditService,
        private DeleteAuditHandler $deleteAuditHandler,
        private ApiAccess $access,
        private AccessRefusals $refusals,
    )
    {
    }

    public function index(GetAuditListRequest $request)
    {

        $list = $this->auditService->list(
            (int)$request->get('page', 1),
            (int)$request->get('per_page', 10),
            $this->whose($request),
        );
        return Json::items(AuditPresenter::collection($list['data']), paginationSettings: $list['pagination']);
    }

    public function activityLog(GetAuditListRequest $request)
    {
        try {
            $list = $this->auditService->groupedByDate();

            // Apply presenter to each audit item while maintaining date grouping
            $formattedList = [];
            foreach ($list as $date => $audits) {
                $formattedList[$date] = AuditPresenter::collection($audits);
            }

            return response([
                "code" => "SUCCESS_WITH_LIST_PAYLOAD_OBJECTS",
                "message" => null,
                "payload" => $formattedList
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('[AuditController@activityLog] ' . $e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response([
                "code" => "DEBUG_EXCEPTION",
                "message" => $e->getMessage(),
                "payload" => [
                    "exception" => get_class($e),
                    "file" => $e->getFile(),
                    "line" => $e->getLine(),
                    "trace" => explode("\n", $e->getTraceAsString()),
                ],
            ], 500);
        }
    }

    public function show(GetAuditRequest $request): JsonResponse
    {
        $item = $this->auditService->get(Uuid::fromString($request->route('id')));

        $presenter = new AuditPresenter($item);

        return Json::item($presenter->getData());
    }


    public function delete(DeleteAuditRequest $request): JsonResponse
    {
        $this->deleteAuditHandler->handle(Uuid::fromString($request->route('id')));

        return Json::deleted();
    }

    /**
     * Everyone's activity is the log screen's. The profile screens show the activity of the person they are about, and the
     * caller's own when they name nobody.
     *
     * @return array<int, callable>
     */
    private function whose(Request $request): array
    {
        $holds = fn (Request $asked) => $this->access->allows($asked, ['LOG_LIST']);
        if (! AccessSwitches::rules()) {
            $this->refusals->watch($request, AccessRefusals::SHORT, $holds);

            return [];
        }
        if ($holds($request)) {
            return [];
        }

        $user = auth('api')->user();

        $userIds = AccessRecords::valuesOf($request, ['user_id']) ?: [(string) $user->id];

        return [[fn ($query) => $query->whereIn('user_id', $userIds)]];
    }
}

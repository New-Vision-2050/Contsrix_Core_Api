<?php

declare(strict_types=1);

namespace Modules\Project\ProjectManagement\Repositories;

use BasePackage\Shared\Repositories\BaseRepository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Modules\Project\ProjectManagement\Models\ProjectEmployee;
use Modules\Project\ProjectManagement\Models\ProjectManagement;
use Modules\Project\ProjectManagement\Models\ProjectNotificationSiteStatusType;
use Modules\Project\ProjectType\Models\ProjectType;
use Modules\RoleAndPermission\Access\CompanyRecords;
use Modules\Shared\ResourceShare\Models\ResourceShare;

/**
 * @property ProjectNotificationSiteStatusType $model
 * @method ProjectNotificationSiteStatusType findOneOrFail($id)
 * @method ProjectNotificationSiteStatusType findOneByOrFail(array $data)
 */
class ProjectNotificationSiteStatusTypeRepository extends BaseRepository
{
    public function __construct(ProjectNotificationSiteStatusType $model)
    {
        parent::__construct($model);
    }

    public function listActive(?int $projectTypeId = null, ?string $notificationTypeId = null): Collection
    {
        return $this->ofCaller($projectTypeId)
            ->with('notificationTypes')
            ->where('is_active', true)
            ->when($projectTypeId, fn ($q) => $q->where('project_type_id', $projectTypeId))
            ->when($notificationTypeId, fn ($q) => $q->whereHas('notificationTypes', fn ($q2) => $q2->where('project_notification_types.id', $notificationTypeId)))
            ->orderBy('sort_order')
            ->get();
    }

    public function listWithActiveKeys(?int $projectTypeId = null, ?string $notificationTypeId = null): Collection
    {
        return $this->ofCaller($projectTypeId)
            ->with(['activeKeys' => fn ($q) => $q->where('is_active', true), 'notificationTypes'])
            ->where('is_active', true)
            ->when($projectTypeId, fn ($q) => $q->where('project_type_id', $projectTypeId))
            ->when($notificationTypeId, fn ($q) => $q->whereHas('notificationTypes', fn ($q2) => $q2->where('project_notification_types.id', $notificationTypeId)))
            ->orderBy('sort_order')
            ->get();
    }

    /**
     * The address checks a type that the request names. Without one: the common ones, those of the company's own project
     * types, and those of the projects that the caller works in.
     */
    private function ofCaller(?int $projectTypeId): Builder
    {
        $query = $this->model->newQuery();
        if ($projectTypeId) {
            return $query;
        }
        $user = auth('api')->user();
        $projects = ProjectManagement::query()->withoutGlobalScopes()->select('project_type_id')->where(fn (Builder $project) => $project
            ->where('company_id', $user?->company_id)
            ->orWhereIn('id', ResourceShare::query()->select('shareable_id')
                ->where('shared_with_company_id', $user?->company_id)->where('status', 'accepted'))
            ->orWhereIn('id', ProjectEmployee::query()->withoutGlobalScopes()->select('project_id')->where('user_id', $user?->id)));
        $types = ProjectType::query()->withoutGlobalScopes()->select('id')->where(fn (Builder $type) => $type
            ->where('company_id', $user?->company_id)
            ->orWhereIn('id', $projects));

        return CompanyRecords::commonOrOwn($query, 'project_type_id', $types);
    }
}

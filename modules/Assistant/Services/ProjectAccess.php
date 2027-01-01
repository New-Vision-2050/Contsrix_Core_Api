<?php

declare(strict_types=1);

namespace Modules\Assistant\Services;

use App\Support\Permission\PermissionCheck;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Exceptions\NotReady;
use Modules\Project\ProjectManagement\Models\ProjectManagement;
use Modules\RoleAndPermission\Enums\Permission;

/**
 * What a user may do inside a project. It has rules of its own, beside the permissions of the company:
 * the type of the project says which tabs it has, and the user's role in it says what they may do there.
 */
class ProjectAccess
{
    /** Kind of record => the settings that show its tab, any of them, and its group in the roles of a project, if it has one. */
    private const TABS = [
        'project_employee' => [['employeeContractSetting' => 'is_all_data_visible'], 'PROJECT_EMPLOYEE'],
        'project_contractor' => [['contractorSetting' => 'is_shown'], 'PROJECT_CONTRACTOR'],
        'project_section' => [['projectManagementSetting' => 'is_shown'], null],
        'work_order' => [['constructionSetting' => 'is_shown', 'projectOrderPermitSetting' => 'is_shown'], 'PROJECT_WORK_ORDER'],
        'document_requirement' => [['attachmentCycleSetting' => 'is_all_data_visible'], 'PROJECT_ARCHIVE_CYCLE'],
        'safety_visit' => [['safetyTaskSetting' => 'is_shown'], 'PROJECT_SAFETY'],
        'maintenance_notification' => [['maintenanceEmergencySetting' => 'is_shown'], 'PROJECT_NOTIFICATION'],
        'folder' => [['archiveLibrarySetting' => 'is_all_data_visible'], 'PROJECT_ARCHIVE'],
    ];

    /** Groups where someone without a role in the project goes by the company's permissions, as on its screen. */
    public const OPEN_TO_COMPANY = ['PROJECT_CONTRACTOR', 'PROJECT_WORK_ORDER', 'PROJECT_SAFETY'];

    private const ACTIONS = ['add' => 'CREATE', 'edit' => 'UPDATE', 'delete' => 'DELETE'];

    public function __construct(private readonly PermissionCheck $permissions) {}

    /** Is this kind kept by the rules of its project? Then "there is none" can also mean "not for you". */
    public static function keeps(string $type): bool
    {
        return isset(self::TABS[$type]);
    }

    /** As on the projects screen: the ones a user manages or works on. */
    public function projects(Viewer $viewer): Builder
    {
        $userId = (string) $viewer->user->id;

        return ProjectManagement::query()->where('projects.company_id', $viewer->user->company_id)
            ->unless($viewer->user->hasRole('super-admin'), fn ($query) => $query->where(fn ($mine) => $mine
                ->where('manager_id', $userId)
                ->orWhere('created_by_user_id', $userId)
                ->orWhereHas('employees', fn ($employees) => $employees->where('user_id', $userId))));
    }

    /** The ones where the user can open the tab with this kind of record. */
    public function withTab(Viewer $viewer, string $type): Builder
    {
        [$settings, $group] = self::TABS[$type];

        return $this->projects($viewer)
            ->where(fn (Builder $shown) => collect($settings)->each(fn (string $column, string $setting) => $shown
                ->orWhereHas("subSubProjectType.{$setting}", fn ($query) => $query->where($column, 1))))
            ->when($group, fn (Builder $query) => $query->where($this->mayDo($viewer, $group, self::seeing($group))));
    }

    /** @throws NotReady when its tab is closed to the user */
    public function assertSees(string $type, string $projectId, Viewer $viewer): void
    {
        throw_if(isset(self::TABS[$type]) && ! $this->withTab($viewer, $type)->whereKey($projectId)->exists(),
            new NotReady(__('assistant_records.not_in_project')));
    }

    /**
     * @param  list<string|null>  $projectIds  every project that the change touches
     *
     * @throws NotReady
     */
    public function assertMay(string $action, string $type, array $projectIds, Viewer $viewer): void
    {
        [, $group] = self::TABS[$type];
        // The roles of a project name no actions for these: opening the tab is enough.
        $needed = $type === 'document_requirement' ? self::seeing($group) : [self::ACTIONS[$action]];

        foreach (array_unique(array_filter($projectIds)) as $projectId) {
            throw_unless($this->withTab($viewer, $type)->whereKey($projectId)
                ->when($group, fn (Builder $query) => $query->where($this->mayDo($viewer, $group, $needed)))
                ->exists(), new NotReady(__('assistant_records.not_in_project')));
        }
    }

    /** @return array<int|string, string> what opens the tab, any of them */
    private static function seeing(string $group): array
    {
        return in_array($group, self::OPEN_TO_COMPANY, true) ? ['VIEW', 'LIST'] : ['VIEW', 'LIST', ...self::ACTIONS];
    }

    /** @param  array<int|string, string>  $actions  any of them */
    private function mayDo(Viewer $viewer, string $group, array $actions): Closure
    {
        $names = array_map(fn (string $action) => config("projectmanagement.permissions.{$group}_{$action}"), array_values($actions));
        $own = fn ($employees) => $employees->where('user_id', (string) $viewer->user->id);
        $needed = array_intersect($actions, ['VIEW', 'LIST']) === [] ? Permission::PROJECT_MANAGEMENT_UPDATE() : Permission::PROJECT_MANAGEMENT_VIEW();
        $asCompany = in_array($group, self::OPEN_TO_COMPANY, true) && $this->permissions->allowsAny([$needed]);

        return fn (Builder $query) => $query
            ->whereHas('projectEmployees', fn ($employees) => $own($employees)
                ->whereHas('projectRole.permissions', fn ($permissions) => $permissions->whereIn('name', $names)))
            ->when($asCompany, fn (Builder $query) => $query
                ->orWhereDoesntHave('projectEmployees', fn ($employees) => $own($employees)->whereHas('projectRole')));
    }
}

<?php

declare(strict_types=1);

namespace Modules\Assistant\Services;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Exceptions\NotReady;
use Modules\Project\ProjectManagement\Models\ProjectManagement;

/**
 * What a user may do inside a project. It has rules of its own, beside the permissions of the company:
 * the type of the project says which tabs it has, and the user's role in it says what they may do there.
 */
class ProjectAccess
{
    /** Kind of record => the settings that show its tab, any of them, and its group in the roles of a project, if it has one. */
    private const TABS = [
        'project_employee' => [['employeeContractSetting' => 'is_all_data_visible'], 'PROJECT_EMPLOYEE'],
        'project_contractor' => [['contractorSetting' => 'is_shown'], null],
        'project_section' => [['projectManagementSetting' => 'is_shown'], null],
        'work_order' => [['constructionSetting' => 'is_shown', 'projectOrderPermitSetting' => 'is_shown'], null],
        'document_requirement' => [['attachmentCycleSetting' => 'is_all_data_visible'], 'PROJECT_ARCHIVE_CYCLE'],
        'safety_visit' => [['safetyTaskSetting' => 'is_shown'], null],
        'maintenance_notification' => [['maintenanceEmergencySetting' => 'is_shown'], 'PROJECT_NOTIFICATION'],
        'folder' => [['archiveLibrarySetting' => 'is_all_data_visible'], 'PROJECT_ARCHIVE'],
    ];

    private const ACTIONS = ['add' => 'CREATE', 'edit' => 'UPDATE', 'delete' => 'DELETE'];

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
            ->when($group, fn (Builder $query) => $query->whereHas('projectEmployees', $this->mayDo($viewer, $group, ['VIEW', 'LIST', ...self::ACTIONS])));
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
        $needed = $type === 'document_requirement' ? ['VIEW', 'LIST', ...self::ACTIONS] : [self::ACTIONS[$action]];

        foreach (array_unique(array_filter($projectIds)) as $projectId) {
            throw_unless($this->withTab($viewer, $type)->whereKey($projectId)
                ->when($group, fn (Builder $query) => $query->whereHas('projectEmployees', $this->mayDo($viewer, $group, $needed)))
                ->exists(), new NotReady(__('assistant_records.not_in_project')));
        }
    }

    /** @param  array<int|string, string>  $actions  any of them */
    private function mayDo(Viewer $viewer, string $group, array $actions): Closure
    {
        $names = array_map(fn (string $action) => config("projectmanagement.permissions.{$group}_{$action}"), array_values($actions));

        return fn ($employees) => $employees->where('user_id', (string) $viewer->user->id)
            ->whereHas('projectRole.permissions', fn ($permissions) => $permissions->whereIn('name', $names));
    }
}

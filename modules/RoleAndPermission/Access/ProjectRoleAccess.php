<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Access;

use App\Http\Middleware\PermissionMiddleware;
use Illuminate\Database\Eloquent\Builder;
use Modules\Project\ProjectManagement\Models\ContractualEngagement;
use Modules\Project\ProjectManagement\Models\ProjectEmployee;
use Modules\Project\ProjectManagement\Models\ProjectManagement;
use Modules\Shared\ResourceShare\Models\ResourceShare;
use Modules\User\Models\User;

/**
 * What a user may do in a project, the same way its screen decides:
 *
 *  - someone with a role in the project goes by the permissions of that role;
 *  - someone without one goes by the company's permission on projects, in the sections that are open to the company.
 *    The other sections are closed to them;
 *  - the contract screens show the records of many projects at once and send the contract instead of a project. There
 *    the company's permission is enough for someone without a role in the record's project, in every section.
 *
 * A request that names no project gets no: it would be answered with all of them.
 */
class ProjectRoleAccess
{
    /** Any section: the lists that several tabs of a project share. */
    public const ANY_SECTION = '*';

    public const OPEN_TO_COMPANY = ['PROJECT_CONTRACTOR', 'PROJECT_WORK_ORDER', 'PROJECT_SAFETY'];

    private const READS = ['VIEW', 'LIST', 'EXPORT'];

    public function __construct(private readonly HeldPermissions $held) {}

    /** @param  list<string>  $projectIds  all of them must allow it */
    public function allows(User $user, string $section, string $action, array $projectIds, bool $ofRecord = false): bool
    {
        if ($projectIds === []) {
            return false;
        }

        foreach ($projectIds as $projectId) {
            if (! $this->allowsIn($user, $section, $action, $projectId, $ofRecord)) {
                return false;
            }
        }

        return true;
    }

    /** The screens of a contract, which name it instead of a project. */
    public function allowsInContract(User $user, string $action, mixed $contract): bool
    {
        return is_string($contract) && $contract !== ''
            && ContractualEngagement::query()->where('code', $contract)->exists()
            && $this->byCompany($user, $action);
    }

    /** In one project at least. For lists that are the same in all of them, such as the names of the permissions. */
    public function allowsInAny(User $user, string $section, string $action): bool
    {
        return ProjectEmployee::query()->withoutGlobalScopes()
            ->where('user_id', (string) $user->id)
            ->whereHas('projectRole.permissions', fn ($permission) => $permission->whereIn('name', $this->names($section, $action)))
            ->exists()
            || (in_array($section, self::OPEN_TO_COMPANY, true) && $this->byCompany($user, $action));
    }

    /**
     * Ids of the projects that `allows()` says yes to for reading one record, for a list or a search that names no project.
     *
     * @param  list<string>  $sections  one of them is enough
     * @param  list<string>  $keys  permissions of the company that are enough in its own projects, besides the ones on projects
     */
    public function readable(User $user, array $sections = [self::ANY_SECTION], array $keys = []): Builder
    {
        $projects = ProjectManagement::query()->withoutGlobalScopes()->select('id');
        if (PermissionMiddleware::isSuperAdmin($user)) {
            return $projects;
        }

        $places = fn () => ProjectEmployee::query()->withoutGlobalScopes()->select('project_id')->where('user_id', (string) $user->id);
        $any = in_array(self::ANY_SECTION, $sections, true);
        $names = array_merge(...array_map(fn (string $section) => $this->names($section, 'VIEW'), $sections));
        $byCompany = $this->byCompany($user, 'VIEW');
        $byKeys = $keys !== [] && $this->held->any($user, $keys);

        return $projects->where(fn (Builder $one) => $one
            ->whereIn('id', $any ? $places() : $places()->whereHas('projectRole.permissions', fn ($permission) => $permission->whereIn('name', $names)))
            ->when($byCompany || $byKeys, fn (Builder $query) => $query->orWhere(fn (Builder $ours) => $ours
                ->where(fn (Builder $either) => $either->where('company_id', (string) $user->company_id)
                    ->orWhereIn('id', ResourceShare::query()->select('shareable_id')
                        ->where('shared_with_company_id', (string) $user->company_id)->where('status', 'accepted')))
                // Whoever has a role in a project goes by it
                ->when(! $byKeys, fn (Builder $query) => $query->whereNotIn('id', $places()->whereHas('projectRole'))))));
    }

    private function allowsIn(User $user, string $section, string $action, string $projectId, bool $ofRecord): bool
    {
        $member = ProjectEmployee::query()->withoutGlobalScopes()
            ->where('project_id', $projectId)
            ->where('user_id', (string) $user->id)
            ->with('projectRole.permissions:id,name')
            ->first();

        if ($member?->projectRole) {
            return $section === self::ANY_SECTION
                || $member->projectRole->permissions->pluck('name')->intersect($this->names($section, $action))->isNotEmpty();
        }

        if ($section === self::ANY_SECTION && $member) {
            return true;
        }

        return ($ofRecord || $section === self::ANY_SECTION || in_array($section, self::OPEN_TO_COMPANY, true))
            && $this->byCompany($user, $action)
            && $this->isOfCompany($projectId, (string) $user->company_id);
    }

    private function byCompany(User $user, string $action): bool
    {
        return $this->held->any($user, in_array($action, self::READS, true)
            ? ['PROJECT_MANAGEMENT_LIST', 'PROJECT_MANAGEMENT_VIEW', 'PROJECT_MANAGEMENT_UPDATE']
            : ['PROJECT_MANAGEMENT_UPDATE']);
    }

    /** @return list<string> */
    private function names(string $section, string $action): array
    {
        $actions = match (true) {
            ! in_array($action, ['VIEW', 'LIST'], true) => [$action],
            // Opening the tab takes any permission on it
            in_array($section, self::OPEN_TO_COMPANY, true) => ['VIEW', 'LIST'],
            default => ['VIEW', 'LIST', 'CREATE', 'UPDATE', 'DELETE'],
        };

        return array_values(array_filter(array_map(
            fn (string $one) => config("projectmanagement.permissions.{$section}_{$one}"),
            $actions,
        )));
    }

    private function isOfCompany(string $projectId, string $companyId): bool
    {
        return ProjectManagement::query()->withoutGlobalScopes()->whereKey($projectId)->where('company_id', $companyId)->exists()
            || ResourceShare::query()
                ->where('shareable_id', $projectId)
                ->where('shared_with_company_id', $companyId)
                ->where('status', 'accepted')
                ->exists();
    }
}

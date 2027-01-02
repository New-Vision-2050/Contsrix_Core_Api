<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Access;

use App\Http\Middleware\PermissionMiddleware;
use Illuminate\Contracts\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\Project\ProjectManagement\Models\ProjectEmployee;
use Modules\SubEntity\Models\SubEntity;
use Modules\User\Models\User;

/**
 * Decides if a request fits an access rule. The words of a rule are explained in config/api_access.php.
 */
class ApiAccess
{
    /** Whoever is signed in gets through; what they get is limited by the route itself. */
    public const OPEN = ['self', 'names', 'checked', 'public'];

    /** Where the projects that an answer has to stay in are kept: see projectsOfAnswer() */
    private const ANSWER = 'api_access.projects';

    public function __construct(
        private readonly HeldPermissions $held,
        private readonly ProjectRoleAccess $projects,
        private readonly AccessRecords $records,
        private readonly SectionAccess $sections,
    ) {}

    /** @param  list<string>  $rule */
    public function allows(Request $request, array $rule): bool
    {
        if (in_array('public', $rule, true)) {
            return true;
        }

        $user = auth('api')->user();
        if (! $user instanceof User) {
            return false;
        }

        setPermissionsTeamId($user->company_id);

        if (array_intersect(self::OPEN, $rule) !== [] || PermissionMiddleware::isSuperAdmin($user)) {
            return true;
        }

        // Permissions of the company first: whoever holds one is not limited to the project
        usort($rule, fn (string $a, string $b) => str_starts_with($a, 'project:') <=> str_starts_with($b, 'project:'));

        foreach ($rule as $part) {
            if ($this->fits($part, $request, $user)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The projects that let this request in, when nothing else did. A list has to be limited to them, as the caller may not
     * see the rest of the company. Null: not limited.
     *
     * @return list<string>|null
     */
    public static function projectsOfAnswer(): ?array
    {
        return request()->attributes->get(self::ANSWER);
    }

    /** Limits a query about people to the teams of those projects. */
    public static function limitPeople(Builder $query, string $column = 'user_id'): Builder
    {
        $projectIds = self::projectsOfAnswer();

        return $projectIds === null ? $query : $query->whereIn(
            $query->qualifyColumn($column),
            ProjectEmployee::query()->withoutGlobalScopes()->select('user_id')->whereIn('project_id', $projectIds),
        );
    }

    /** Limits a query to those projects. */
    public static function limit(QueryBuilder $query, string $column = 'project_id'): QueryBuilder
    {
        $projectIds = self::projectsOfAnswer();

        return $projectIds === null ? $query : $query->whereIn($column, $projectIds);
    }

    private function fits(string $part, Request $request, User $user): bool
    {
        if ($part === 'closed') {
            return false;
        }

        if ($part === 'files') {
            $keys = $this->records->permissionsOfFile($request);

            return $keys !== [] && $this->held->any($user, $keys);
        }

        [$kind, $value] = array_pad(explode(':', $part, 2), 2, null);

        return match (true) {
            str_starts_with($part, 'people@') => $this->records->takesPart(substr($part, 7), $request, $user),
            str_starts_with($part, 'approver@') => $this->records->isApprover(substr($part, 9), $request, $user),
            $value === null => $this->held->any($user, [$part]),
            $kind === 'exactly' => $this->held->exactly($user, [$value]),
            $kind === 'own' => $this->isOwn($value, $request, $user),
            $kind === 'group' => $this->held->any($user, self::group($value)),
            $kind === 'section' => $this->sections->allows($user, ...[...explode('.', $value, 2), $request]),
            $kind === 'project' => $this->fitsProject($value, $request, $user),
            $kind === 'contract' => $this->fitsContract($value, $request, $user),
            $kind === 'client-company' => $this->addsClientCompany($value, $request, $user),
            default => throw new InvalidArgumentException("Unknown access rule [{$part}]."),
        };
    }

    /** Is this a word that `fits()` understands, naming things that exist? For the audit and the tests. */
    public static function isKnown(string $part): bool
    {
        if (in_array($part, [...self::OPEN, 'closed', 'files'], true)) {
            return true;
        }

        $keys = (array) config('permissions.permissions');
        if (preg_match('/^(people|approver)@(.+)$/', $part, $found)) {
            return in_array($found[2], [...AccessRecords::KINDS, 'any-project'], true);
        }

        [$kind, $value] = array_pad(explode(':', $part, 2), 2, '');

        return match ($kind) {
            'own' => $value !== '',
            'group' => array_filter(
                (array) config("api_access.groups.{$value}", ['?']),
                fn (string $one) => ! HeldPermissions::isProgram($one) && ! isset($keys[$one]),
            ) === [],
            'section' => preg_match('/^('.implode('|', SectionAccess::words()).')\.('.implode('|', SubEntity::PERMISSION_ACTIONS).')$/', $value) === 1,
            'project' => preg_match('/^(\*|[A-Z_]+)\.([A-Z]+)(?:@(.+))?$/', $value, $found) === 1
                && ($found[1] === ProjectRoleAccess::ANY_SECTION || config("projectmanagement.permissions.{$found[1]}_{$found[2]}") !== null)
                && in_array($found[3] ?? 'project', [...AccessRecords::KINDS, 'project', 'any'], true),
            'contract' => in_array($value, ['VIEW', 'LIST', 'EXPORT'], true),
            'client-company' => in_array($value, ['client', 'broker'], true),
            default => $value === '' && isset($keys[$part]),
        };
    }

    /** @return list<string> */
    public static function group(string $name): array
    {
        return config("api_access.groups.{$name}")
            ?? throw new InvalidArgumentException("Unknown group [{$name}] in config/api_access.php.");
    }

    /** `/profile/{id?}` without an id is the caller's own. A field that is left out means everyone's. */
    private function isOwn(string $name, Request $request, User $user): bool
    {
        $route = $request->route();
        $isParameter = in_array($name, $route->parameterNames(), true);
        if ($isParameter && in_array($route->parameter($name), [null, ''], true)) {
            return true;
        }

        $ids = $isParameter ? AccessRecords::ids($route->parameter($name)) : AccessRecords::valuesOf($request, [$name]);

        return $ids !== [] && array_diff($ids, [(string) $user->id, (string) $user->global_company_user_id]) === [];
    }

    private function fitsProject(string $value, Request $request, User $user): bool
    {
        [$needed, $record] = array_pad(explode('@', $value, 2), 2, null);
        [$section, $action] = array_pad(explode('.', $needed, 2), 2, 'VIEW');

        if ($record === 'any') {
            return $this->projects->allowsInAny($user, $section, $action);
        }

        $projectIds = $record === null ? AccessRecords::projectOfRequest($request) : $this->records->projectIds($record, $request);
        $fits = $this->projects->allows($user, $section, $action, $projectIds, ofRecord: ! in_array($record, [null, 'project', 'archive'], true));
        if ($fits) {
            $request->attributes->set(self::ANSWER, $projectIds);
        }

        return $fits;
    }

    /** The same projects that the screens of a contract show, so the route has to read the key too. */
    private function fitsContract(string $action, Request $request, User $user): bool
    {
        $contracts = AccessRecords::valuesOf($request, ['contractual_engagement_key']);

        return count($contracts) === 1 && $this->projects->allowsInContract($user, $action, $contracts[0]);
    }

    /** The forms of the clients and brokers tables make the company of a new client, and say so in `is_client`. */
    private function addsClientCompany(string $section, Request $request, User $user): bool
    {
        return AccessRecords::valuesOf($request, ["is_{$section}"]) === ['1']
            && ($this->sections->allows($user, $section, 'CREATE', $request)
                || $this->held->any($user, ['CLIENT_REQUEST_CREATE', 'CLIENT_REQUEST_UPDATE']));
    }
}

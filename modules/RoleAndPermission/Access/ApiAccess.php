<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Access;

use App\Http\Middleware\PermissionMiddleware;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\SubEntity\Models\SubEntity;
use Modules\User\Models\User;

/**
 * Decides if a request fits an access rule. The words of a rule are explained in config/api_access.php.
 */
class ApiAccess
{
    /** Whoever is signed in gets through; what they get is limited by the route itself. */
    public const OPEN = ['self', 'names', 'checked', 'public'];

    /** Deleting a file takes a permission on the screen that its record is edited in. */
    private const FILES = [
        'UserInfo' => 'profiles-update',
        'CompanyUser' => 'profiles-update',
        'User' => 'profiles-update',
        'Company' => 'company-profile-update',
    ];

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

        foreach ($rule as $part) {
            if ($this->fits($part, $request, $user)) {
                return true;
            }
        }

        return false;
    }

    private function fits(string $part, Request $request, User $user): bool
    {
        if ($part === 'closed') {
            return false;
        }

        if ($part === 'files') {
            $module = $this->records->moduleOfFile($request, $user);

            return isset(self::FILES[$module]) && $this->held->any($user, self::group(self::FILES[$module]));
        }

        [$kind, $value] = array_pad(explode(':', $part, 2), 2, null);

        return match (true) {
            str_starts_with($part, 'people@') => $this->records->takesPart(substr($part, 7), $request, $user),
            str_starts_with($part, 'approver@') => $this->records->isApprover(substr($part, 9), $request, $user),
            $value === null => $this->held->any($user, [$part]),
            $kind === 'own' => $this->isOwn($value, $request, $user),
            $kind === 'group' => $this->held->any($user, self::group($value)),
            $kind === 'section' => $this->sections->allows($user, ...[...explode('.', $value, 2), $request]),
            $kind === 'project' => $this->fitsProject($value, $request, $user),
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
                && in_array($found[3] ?? 'project', [...AccessRecords::KINDS, 'project'], true),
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
        $id = $isParameter ? $route->parameter($name) : $request->input($name);

        if ($id === null || $id === '') {
            return $isParameter;
        }

        return is_scalar($id) && in_array((string) $id, [(string) $user->id, (string) $user->global_company_user_id], true);
    }

    private function fitsProject(string $value, Request $request, User $user): bool
    {
        [$needed, $record] = array_pad(explode('@', $value, 2), 2, null);
        [$section, $action] = array_pad(explode('.', $needed, 2), 2, 'VIEW');

        if ($record === null) {
            return $this->projects->allows($user, $section, $action, AccessRecords::projectOfRequest($request));
        }

        $projectIds = $this->records->projectIds($record, $request);

        return $projectIds !== [] && $this->projects->allows($user, $section, $action, $projectIds, ofRecord: $record !== 'project');
    }
}

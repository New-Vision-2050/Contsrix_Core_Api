<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Modules\Assistant\Services\ScreenRequest;
use Modules\RoleAndPermission\Access\ApiAccessRules;
use Modules\User\Models\User;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

/**
 * Before each save, tries the same save as someone who holds one permission only: once with each permission that the
 * route lists, which must work, and once with none, which must be refused. Nothing of these tries stays.
 */
class SendsWithOnePermission extends ScreenRequest
{
    use CreatesCompanies;

    /** @var array<string, string> endpoint and permission => what went wrong */
    public static array $failures = [];

    /** @var array<string, true> what was tried */
    public static array $tried = [];

    public function send(string $endpoint, array $params): void
    {
        $tries = [];
        foreach ([null, ...$this->enoughAlone($endpoint)] as $permission) {
            $name = $endpoint.' with '.($permission ?? 'nothing');
            $shape = preg_replace('/[0-9a-f-]{36}|\d+/', '{id}', $name);
            if (! isset(self::$tried[$shape])) {
                $tries[$shape] = [$permission, $this->try($endpoint, $params, $permission)];
            }
        }

        parent::send($endpoint, $params);

        // The save itself works, so whatever stopped a try was its permission.
        foreach ($tries as $shape => [$permission, $error]) {
            self::$tried[$shape] = true;
            if ($permission === null ? $error === null && ! $this->needsNoPermission($endpoint) : $error !== null) {
                self::$failures[$shape] = $error ?? 'went through';
            }
        }
    }

    private function try(string $endpoint, array $params, ?string $permission): ?string
    {
        /** @var User $user */
        $user = auth('api')->user();
        DB::beginTransaction();
        try {
            DB::table('model_has_roles')->where('model_uuid', $user->id)->delete();
            DB::table('model_has_permissions')->where('model_uuid', $user->id)->delete();
            $permission === null || $this->grant($user, $permission);
            $this->readAgain($user);
            parent::send($endpoint, $params);

            return null;
        } catch (Throwable $error) {
            return mb_substr($error->getMessage(), 0, 200);
        } finally {
            DB::rollBack();
            $this->readAgain($user);
        }
    }

    private function readAgain(User $user): void
    {
        $user->unsetRelation('roles')->unsetRelation('permissions');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** @return list<string> full names of the permissions that open the route, each by itself */
    private function enoughAlone(string $endpoint): array
    {
        $own = $this->permissions($this->pattern($endpoint));
        if ($own !== []) {
            return $own;
        }

        $config = (array) config('permissions.permissions');

        return array_values(array_filter(array_map(fn (string $part) => $config[$part] ?? null, $this->rule($endpoint))));
    }

    /** Open to whoever is signed in, or to this person for what they are to the record: ApiAccessWordsTest has those. */
    private function needsNoPermission(string $endpoint): bool
    {
        return $this->permissions($this->pattern($endpoint)) === []
            && preg_grep('/^(self|checked|names|public|own:.+|project:.+|people@.+|approver@.+)$/', $this->rule($endpoint)) !== [];
    }

    /** @return list<string> */
    private function rule(string $endpoint): array
    {
        return app(ApiAccessRules::class)->for($this->route($endpoint)) ?? [];
    }

    private function pattern(string $endpoint): string
    {
        return explode(' ', $endpoint)[0].' '.substr($this->route($endpoint)->uri(), strlen(ApiAccessRules::PREFIX));
    }

    private function route(string $endpoint): \Illuminate\Routing\Route
    {
        [$method, $path] = explode(' ', $endpoint);

        return Route::getRoutes()->match(Request::create('/'.ApiAccessRules::PREFIX.$path, $method));
    }
}

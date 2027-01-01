<?php

declare(strict_types=1);

namespace Modules\User\Middleware;

use App\Http\Middleware\PermissionMiddleware;
use Closure;
use Illuminate\Http\Request;
use Modules\CompanyUser\Enum\CompanyUserRole;
use Modules\RoleAndPermission\Enums\Permission;
use Modules\RoleAndPermission\Models\Permission as PermissionModel;
use Modules\SubEntity\Models\SubEntity;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The forms that add a company, a client or a broker pick its support manager from this list.
 * Whoever may add one gets the names. The whole record stays with the users screen.
 */
class SupportManagersAccess
{
    public const NAMES_ONLY = 'support_managers_names_only';

    public function __construct(private readonly PermissionMiddleware $permissions) {}

    public function handle(Request $request, Closure $next): Response
    {
        $allowed = static fn (): Response => new Response;

        try {
            $this->permissions->handle($request, $allowed, Permission::USER_LIST());
        } catch (UnauthorizedException) {
            $this->permissions->handle($request, $allowed, implode('|', $this->formPermissions()));
            $request->attributes->set(self::NAMES_ONLY, true);
        }

        return $next($request);
    }

    /** @return list<string> */
    private function formPermissions(): array
    {
        // Clients and brokers are tables made from the program settings, with permissions of their own.
        $keys = SubEntity::query()
            ->whereHas('registrationForm', fn ($form) => $form->whereIn('company_user_role_map', [
                CompanyUserRole::CLIENT->value, CompanyUserRole::BROKER->value,
            ]))
            ->pluck('slug')
            ->filter()
            ->map(fn (string $slug) => "DYNAMIC.{$slug}_CREATE");

        return [
            Permission::COMPANY_CREATE(),
            Permission::COMPANY_UPDATE(),
            Permission::CLIENT_REQUEST_CREATE(),
            ...PermissionModel::query()->whereIn('key', $keys)->pluck('name')->all(),
        ];
    }
}

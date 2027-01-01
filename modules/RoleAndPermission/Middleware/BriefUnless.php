<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Middleware;

use App\Http\Middleware\PermissionMiddleware;
use Closure;
use Illuminate\Http\Request;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Symfony\Component\HttpFoundation\Response;

/**
 * `->permission(A, B)->middleware(BriefUnless::holds(A))`: a form of another screen (B) may call the route,
 * but only the route's own screen (A) gets the whole record. The controller asks `BriefUnless::isBrief()`.
 */
class BriefUnless
{
    private const ATTRIBUTE = 'permission_brief_answer';

    public function __construct(private readonly PermissionMiddleware $permissions) {}

    public static function holds(string ...$permissions): string
    {
        return self::class.':'.implode('|', $permissions);
    }

    public static function isBrief(Request $request): bool
    {
        return (bool) $request->attributes->get(self::ATTRIBUTE, false);
    }

    public function handle(Request $request, Closure $next, string $permissions): Response
    {
        try {
            $this->permissions->handle($request, static fn (): Response => new Response, $permissions);
        } catch (UnauthorizedException) {
            $request->attributes->set(self::ATTRIBUTE, true);
        }

        return $next($request);
    }
}

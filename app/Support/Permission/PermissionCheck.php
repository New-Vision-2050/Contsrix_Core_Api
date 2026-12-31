<?php

declare(strict_types=1);

namespace App\Support\Permission;

use App\Http\Middleware\PermissionMiddleware;
use Illuminate\Http\Request;
use Spatie\Permission\Exceptions\UnauthorizedException;

/**
 * Asks the route middleware if the signed-in user holds one of the permissions, so the rules for
 * super admins and disabled permissions stay in one place.
 */
class PermissionCheck
{
    /** @param list<string> $names */
    public function allowsAny(array $names): bool
    {
        if ($names === [] || auth()->guest()) {
            return false;
        }

        try {
            return (bool) app(PermissionMiddleware::class)->handle(
                Request::create('/'),
                static fn (): bool => true,
                implode('|', $names),
            );
        } catch (UnauthorizedException) {
            return false;
        }
    }
}

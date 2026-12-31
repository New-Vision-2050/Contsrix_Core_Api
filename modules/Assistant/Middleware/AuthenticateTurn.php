<?php

declare(strict_types=1);

namespace Modules\Assistant\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Assistant\Enums\TurnStatus;
use Modules\Assistant\Models\Turn;
use Modules\Assistant\Services\AssistantAccess;
use Modules\User\Models\User;
use Symfony\Component\HttpFoundation\Response;

/**
 * Turns the turn token into the user who asked. The token is not a login: no other route knows it.
 */
class AuthenticateTurn
{
    public function __construct(private readonly AssistantAccess $access) {}

    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('assistant.service_secret');
        abort_unless($secret !== '' && hash_equals($secret, (string) $request->header('X-Assistant-Secret')), 401);

        $turn = Turn::query()->withoutTenancy()
            ->where('token_hash', hash('sha256', (string) $request->header('X-Assistant-Turn')))
            ->where('status', TurnStatus::RUNNING)
            ->where('expires_at', '>', now())
            ->first();
        abort_if($turn === null, 401);

        $user = User::query()->withoutTenancy()->find($turn->user_id);
        abort_unless($user && (string) $user->company_id === (string) $turn->company_id, 401);

        tenancy()->initialize($turn->company_id);
        auth('api')->setUser($user);
        setPermissionsTeamId($user->company_id);
        abort_unless($this->access->isOpenFor($user), 403);

        $request->attributes->set('assistant_turn', $turn);

        return $next($request);
    }
}

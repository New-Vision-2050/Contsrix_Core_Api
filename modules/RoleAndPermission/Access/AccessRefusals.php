<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Access;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\User\Models\User;
use Throwable;

/**
 * Writes down who was refused what. While a check is switched off it still runs, on a copy of the request, and what it would
 * have refused is written down too: that says who loses something before the check is switched on.
 *
 * One line a day for a person, an address and a program, with how many times. No ids of records and no content.
 */
class AccessRefusals
{
    public const RULE = 'rule';

    public const COMPANY = 'company';

    /** Let in, with a shorter answer */
    public const SHORT = 'short';

    private const TABLE = 'api_access_refusals';

    private const WAITING = 'api_access.refusals';

    public function __construct(private readonly ApiAccessRules $rules) {}

    /**
     * Runs a check that is switched off. It can't change the request, and an error in it stops nobody.
     *
     * @param  Closure(Request): bool  $allows
     */
    public function watch(Request $request, string $kind, Closure $allows): void
    {
        if (! config('api_access.watch', true)) {
            return;
        }

        $user = auth('api')->user();
        $team = getPermissionsTeamId();
        $loaded = $user instanceof User ? array_keys($user->getRelations()) : [];

        try {
            $copy = clone $request;
            if ($request->isJson()) {
                $copy->setJson(clone $request->json());
            }
            if (! AccessSwitches::asIfOn(fn () => $allows($copy))) {
                $this->add($request, $kind, blocked: false);
            }
        } catch (Throwable $error) {
            Log::warning('An access check that is switched off failed', [
                'route' => $this->rules->label($request->route()), 'check' => $kind, 'message' => $error->getMessage(),
            ]);
        } finally {
            setPermissionsTeamId($team);
            foreach (['roles', 'permissions'] as $relation) {
                if ($user instanceof User && ! in_array($relation, $loaded, true)) {
                    $user->unsetRelation($relation);
                }
            }
        }
    }

    public function add(Request $request, string $kind, bool $blocked): void
    {
        $user = auth('api')->user();
        $request->attributes->set(self::WAITING, [...$request->attributes->get(self::WAITING, []), [
            'day' => now()->toDateString(),
            'route' => Str::limit($this->rules->label($request->route()), 190, ''),
            'kind' => $kind,
            'blocked' => $blocked,
            'user_id' => $user instanceof User ? (string) $user->id : '',
            'company_id' => $user instanceof User ? (string) $user->company_id : '',
            'program' => self::program((string) $request->userAgent()),
        ]]);
    }

    /** After the answer went out, so nobody waits for it. */
    public function write(Request $request): void
    {
        $lines = $request->attributes->get(self::WAITING, []);
        if ($lines === []) {
            return;
        }

        try {
            $now = now();
            DB::table(self::TABLE)->upsert(
                array_map(fn (array $line) => [...$line, 'hits' => 1, 'created_at' => $now, 'updated_at' => $now], $lines),
                ['day', 'route', 'kind', 'blocked', 'user_id', 'program'],
                ['hits' => DB::raw('hits + 1'), 'updated_at' => $now],
            );
        } catch (Throwable $error) {
            Log::warning('Could not write down a refusal', ['message' => $error->getMessage()]);
        }
    }

    /** "Mozilla" for a browser, "Dart" or "okhttp" for an app */
    private static function program(string $userAgent): string
    {
        return Str::limit(preg_replace('/[^A-Za-z0-9._-].*$/s', '', $userAgent) ?: 'unknown', 40, '');
    }
}

<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\RoleAndPermission\Access\AccessRefusals;
use Modules\RoleAndPermission\Access\ApiAccess;
use Modules\RoleAndPermission\Access\ApiAccessRules;
use Symfony\Component\HttpFoundation\Response;

/**
 * `->middleware(BriefUnless::holds(A))` on a route that forms of other screens (B) may call too: only the route's own
 * screen (A) gets the whole record. The controller asks `isBrief()`, or answers with `of()`.
 */
class BriefUnless
{
    private const ATTRIBUTE = 'permission_brief_answer';

    public function __construct(
        private readonly ApiAccess $access,
        private readonly ApiAccessRules $rules,
        private readonly AccessRefusals $refusals,
    ) {}

    /** @param  string  ...$rule  permissions, or any word of config/api_access.php */
    public static function holds(string ...$rule): string
    {
        return self::class.':'.implode('|', $rule);
    }

    public static function isBrief(Request $request): bool
    {
        return (bool) $request->attributes->get(self::ATTRIBUTE, false);
    }

    /**
     * The record as it is, or with only these fields filled. The others stay, empty, so that a form doesn't miss them.
     *
     * @param  array<string, mixed>  $record
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    public static function of(Request $request, array $record, array $fields): array
    {
        if (! self::isBrief($request)) {
            return $record;
        }

        foreach (array_diff(array_keys($record), $fields) as $field) {
            $record[$field] = is_iterable($record[$field]) ? [] : null;
        }

        return $record;
    }

    public function handle(Request $request, Closure $next, string $rule): Response
    {
        $holds = fn (Request $asked) => $this->access->allows($asked, explode('|', $rule));

        if ($this->rules->now($request->route()) === null) {
            $this->refusals->watch($request, AccessRefusals::SHORT, $holds);
        } elseif (! $holds($request)) {
            $request->attributes->set(self::ATTRIBUTE, true);
        }

        return $next($request);
    }
}

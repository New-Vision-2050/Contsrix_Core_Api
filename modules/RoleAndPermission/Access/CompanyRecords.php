<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Access;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Company\CompanyCore\Models\Company;
use Modules\Project\ProjectManagement\Models\ProjectEmployee;
use Modules\Shared\ResourceShare\Models\ResourceShare;
use Modules\User\Models\User;

/**
 * A permission counts inside the company of whoever holds it. This looks at every record that a request names, in its
 * address or its fields, and says if one of them belongs to another company. The map of the tables and the exceptions
 * are in config/company_records.php.
 *
 * A project that another company shares with the caller's, and what is in it, count as the caller's: what they may do there
 * is up to the project rules.
 */
class CompanyRecords
{
    private const UUID = '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/';

    /** Tables that are not in the map: a company, a person, and a project decide for the rest */
    private const ROOTS = ['companies', 'company_users', 'projects'];

    private const DEPTH = 6;

    /** The table of a UUID never changes, so it is remembered */
    private const REMEMBER = 86400;

    private User $user;

    private bool $inSharedProject = false;

    private bool $reads = false;

    /** @var array<string, bool> */
    private array $known = [];

    /** True when everything that the request names is the caller's company's, or nobody's. */
    public function allOfCaller(Request $request, User $user): bool
    {
        // A fresh one: what it remembers is of one request
        return (new self)->check($request, $user);
    }

    /**
     * What the caller's company owns, and what is in the projects that others share with it. For lists that have to cross
     * companies, in place of `withoutTenancy()`, which is everybody's.
     */
    public static function ofCaller(Builder $query): Builder
    {
        $query->withoutTenancy();
        $user = auth('api')->user();
        if (! AccessSwitches::companies() || ! $user instanceof User || self::isOfCentralCompany($user)) {
            return $query;
        }

        return $query->where(fn (Builder $one) => $one
            ->where($one->qualifyColumn('company_id'), (string) $user->company_id)
            ->orWhereIn($one->qualifyColumn('project_id'), ResourceShare::query()->select('shareable_id')
                ->where('shared_with_company_id', (string) $user->company_id)->where('status', 'accepted'))
            ->orWhereIn($one->qualifyColumn('project_id'), ProjectEmployee::query()->withoutGlobalScopes()->select('project_id')
                ->where('user_id', (string) $user->id)));
    }

    /** Limits a list shared by all companies to its common rows and the caller's own, whose column is `$column`. */
    public static function commonOrOwn(Builder $query, string $column, Builder|string|null $own = null): Builder
    {
        $user = auth('api')->user();
        if (! AccessSwitches::companies() || ! $user instanceof User || self::isOfCentralCompany($user)) {
            return $query;
        }

        return $query->where(fn (Builder $one) => $one
            ->whereNull($one->qualifyColumn($column))
            ->orWhereIn($one->qualifyColumn($column), $own ?? [(string) $user->company_id]));
    }

    private function check(Request $request, User $user): bool
    {
        if (self::isOfCentralCompany($user)) {
            return true;
        }

        if (tenancy()->initialized && (string) tenant()->getTenantKey() !== (string) $user->company_id) {
            return false;
        }

        $route = $request->route();
        $uri = self::uri($route);
        $this->user = $user;
        $this->reads = $request->isMethodSafe();
        $this->inSharedProject = Str::is(config('company_records.shared_projects'), $uri);

        $this->useOwnCompanyOfDomain($request, $user);

        $parameters = array_diff_key($route->parameters(), array_flip(config("company_records.from_outside.{$uri}", [])));
        $ids = [];
        $numbers = [];
        foreach ([$parameters, $request->query->all(), $request->request->all(), $request->isJson() ? $request->json()->all() : []] as $values) {
            if (! $this->collect($values, $uri, $ids, $numbers)) {
                return false;
            }
        }

        return $this->companiesFit($ids, $uri) && $this->recordsFit(array_keys($ids)) && $this->numbersFit($numbers);
    }

    public static function isOfCentralCompany(User $user): bool
    {
        return (bool) DB::table('companies')->where('id', (string) $user->company_id)->value('is_central_company');
    }

    /** `company-users/{id}`, without the prefix that all the routes have */
    private static function uri(Route $route): string
    {
        return preg_replace('#^api/v\d+/#', '', $route->uri());
    }

    /** The site's domain puts its company in the fields of a request. Somebody of another company keeps their own. */
    private function useOwnCompanyOfDomain(Request $request, User $user): void
    {
        $companyId = $request->input('company_id');
        if ($request->hasHeader('X-Domain') && ! $request->query->has('company_id') && is_string($companyId)
            && $companyId !== (string) $user->company_id && $companyId === $this->companyOfDomain((string) $request->header('X-Domain'))) {
            $request->merge(['company_id' => (string) $user->company_id]);
        }
    }

    private function companyOfDomain(string $domain): ?string
    {
        return DB::table('domains')->where('domain', $domain)->value('company_id')
            ?? DB::table('website_themes')->where('url', $domain)->value('company_id');
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  array<string, array<string, true>>  $ids  the names of the fields that hold each UUID
     * @param  array<string, array<int, true>>  $numbers  by table
     */
    private function collect(array $values, string $uri, array &$ids, array &$numbers, ?string $field = null): bool
    {
        foreach ($values as $name => $value) {
            $name = is_string($name) ? $name : $field;

            if ($value instanceof Model) {
                $value = $value->getKey();
            }
            if (is_array($value)) {
                if (! $this->collect($value, $uri, $ids, $numbers, $name)) {
                    return false;
                }

                continue;
            }
            if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
                continue;
            }

            $value = (string) $value;
            if (self::isDisguised($value)) {
                return false;
            }
            preg_match_all(self::UUID, strtolower($value), $found);
            foreach ($found[0] as $id) {
                $ids[$id][(string) $name] = true;
            }
            // The database reads "7abc" as 7
            if ($found[0] === [] && preg_match('/^\s*\+?(\d+)/', $value, $number) && ($table = self::numberedTable((string) $name, $uri))) {
                $numbers[$table][(int) $number[1]] = true;
            }
        }

        return true;
    }

    /** The database takes "é" for "e" and skips invisible characters, so such an id would name a record that this check misses. */
    private static function isDisguised(string $value): bool
    {
        if (strlen($value) > 200 || preg_match('/^[\x20-\x7E]*$/', $value)) {
            return false;
        }

        $plain = preg_replace('/[^0-9a-z-]/', '', strtolower(Str::ascii($value)));

        return preg_match(self::UUID, $plain) === 1 && preg_match(self::UUID, strtolower($value)) !== 1;
    }

    private static function numberedTable(string $field, string $uri): ?string
    {
        foreach (config('company_records.fields') as $table => $fields) {
            if (in_array($field, $fields, true)) {
                return $table;
            }
        }

        if (in_array($field, ['id', 'parent_id'], true)) {
            foreach (config('company_records.routes') as $pattern => $table) {
                if (Str::is($pattern, $uri)) {
                    return $table;
                }
            }
        }

        return null;
    }

    /**
     * Naming a company is fine where the work is to pick one (sharing a project); asking for the records of one is not.
     *
     * @param  array<string, array<string, true>>  $ids
     */
    private function companiesFit(array $ids, string $uri): bool
    {
        foreach ($ids as $id => $fields) {
            $named = isset($fields['company_id']) || isset($fields['companyId'])
                || (Str::startsWith($uri, 'companies/{') && isset($fields['id']));

            if ($named && $id !== (string) $this->user->company_id && ! $this->isPartner($id)
                && ! Str::is(config('company_records.other_companies'), $uri) && ! $this->isMadeByUs($id)
                && DB::table('companies')->where('id', $id)->exists()) {
                return false;
            }
        }

        return true;
    }

    /** Both companies are in one project. */
    private function isPartner(string $companyId): bool
    {
        return $this->inSharedProject && DB::table('resource_shares')->where('status', 'accepted')->where(fn ($query) => $query
            ->where(fn ($one) => $one->where('owner_company_id', $companyId)->where('shared_with_company_id', (string) $this->user->company_id))
            ->orWhere(fn ($one) => $one->where('shared_with_company_id', $companyId)->where('owner_company_id', (string) $this->user->company_id))
            ->orWhereIn('shareable_id', DB::table('resource_shares')->select('shareable_id')->where('status', 'accepted')
                ->where('shared_with_company_id', (string) $this->user->company_id))
            ->where('shared_with_company_id', $companyId))
            ->exists();
    }

    /**
     * Adding a company as a client or a broker makes the company first, and then names it while adding its person. Nothing
     * in the company says who made it, so the log of changes does.
     */
    private function isMadeByUs(string $companyId): bool
    {
        return DB::table('companies')->where('id', $companyId)
            ->where(fn ($query) => $query->where('is_client', 1)->orWhere('is_broker', 1))->exists()
            && DB::table('audits')->where('auditable_type', (new Company)->getMorphClass())->where('auditable_id', $companyId)
                ->where('event', 'created')
                ->whereIn('user_id', DB::table('users')->select('id')->where('company_id', (string) $this->user->company_id))
                ->exists();
    }

    /** @param  list<string>  $ids */
    private function recordsFit(array $ids): bool
    {
        $own = [(string) $this->user->id, (string) $this->user->global_company_user_id, (string) $this->user->company_id];

        foreach ($this->tablesOf(array_values(array_diff($ids, $own))) as $id => $table) {
            if (! $this->isOurs($table, $id)) {
                return false;
            }
        }

        return true;
    }

    /** @param  array<string, array<int, true>>  $numbers */
    private function numbersFit(array $numbers): bool
    {
        foreach ($numbers as $table => $ids) {
            foreach (array_keys($ids) as $id) {
                if (! $this->isOurs($table, $id) && ! ($table === 'project_types' && $this->isOfSharedProject($id))) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string> id => table, without the ids that are nobody's (a country) or of nothing
     */
    private function tablesOf(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $keys = array_map(fn (string $id) => "record_table:{$id}", $ids);
        $tables = array_filter(array_combine($ids, array_values(Cache::many($keys))));

        foreach (array_chunk(array_values(array_diff($ids, array_keys($tables))), 50) as $missing) {
            foreach ($this->look($missing) as $id => $table) {
                $tables[$id] = $table;
                Cache::put("record_table:{$id}", $table, self::REMEMBER);
            }
        }

        return $tables;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    private function look(array $ids): array
    {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $queries = ["select 'company_users' as `table`, global_id as id from company_users where global_id in ({$marks})"];
        foreach ([...self::ROOTS, ...array_keys(config('company_records.tables'))] as $table) {
            if ($table !== 'companies') {
                $queries[] = "select '{$table}', id from `{$table}` where id in ({$marks})";
            }
        }

        $found = [];
        foreach (DB::select(implode(' union all ', $queries), array_merge(...array_fill(0, count($queries), $ids))) as $row) {
            $found[strtolower((string) $row->id)] ??= $row->table;
        }

        return $found;
    }

    private function isOurs(string $table, string|int $id, int $depth = 0): bool
    {
        return $this->known["{$table}:{$id}:".($depth === 0 ? 'named' : 'linked')] ??= match ($table) {
            'companies' => (string) $id === (string) $this->user->company_id || ($depth === 0 && $this->isMadeByUs((string) $id)),
            'company_users' => $this->isOurPerson((string) $id),
            'users' => $this->isOurUser((string) $id, $depth),
            'projects' => $this->isOurProject((string) $id, $depth),
            default => $this->leadsToUs($table, $id, $depth),
        };
    }

    private function leadsToUs(string $table, string|int $id, int $depth): bool
    {
        $columns = config("company_records.tables.{$table}") ?? config("company_records.numbered.{$table}") ?? [];
        $record = $columns === [] ? null : DB::table($table)->where('id', $id)->first($columns);
        if ($record === null || $depth > self::DEPTH) {
            // What the request names is not there, and its route says so. A record that hangs on a missing one is not ours for that.
            return $depth === 0;
        }

        $leads = array_filter((array) $record, fn (mixed $value) => $value !== null && $value !== '');

        if ($table === 'procedure_settings' && $leads !== []
            && ($projectId = DB::table('project_procedure_settings')->where('procedure_setting_id', $id)->value('project_id'))) {
            $leads['project_id'] = $projectId;
        }

        // Shared by every company
        if ($leads === []) {
            return true;
        }

        foreach ($leads as $column => $value) {
            $to = config("company_records.links.{$column}");
            if ($to === '*') {
                $to = $this->tablesOf([strtolower((string) $value)])[strtolower((string) $value)] ?? null;
            }
            if ($to !== null && $this->isOurs($to, $value, $depth + 1)) {
                return true;
            }
        }

        return false;
    }

    /** In the company now, or somebody who was added to it with another account. */
    private function isOurPerson(string $id): bool
    {
        $globalIds = array_unique([$id, ...DB::table('company_users')->where('id', $id)->pluck('global_id')->all()]);

        return in_array((string) $this->user->global_company_user_id, $globalIds, true)
            || DB::table('users')->whereIn('global_company_user_id', $globalIds)->where('company_id', (string) $this->user->company_id)->exists()
            || DB::table('company_users_companies')->whereIn('global_company_user_id', $globalIds)->where('company_id', (string) $this->user->company_id)->exists();
    }

    private function isOurUser(string $id, int $depth): bool
    {
        $found = DB::table('users')->where('id', $id)->first(['company_id']);
        if ($found === null) {
            return $depth === 0;
        }
        if ((string) $found->company_id === (string) $this->user->company_id || $id === (string) $this->user->id) {
            return true;
        }

        // Named by the request itself, in the work of a project that both companies are in
        return $depth === 0 && $this->inSharedProject
            && DB::table('project_employees')->where('user_id', $id)->pluck('project_id')->contains(fn ($projectId) => $this->isOurs('projects', (string) $projectId));
    }

    private function isOurProject(string $id, int $depth): bool
    {
        $found = DB::table('projects')->where('id', $id)->first(['company_id']);
        if ($found === null) {
            return $depth === 0;
        }

        return (string) $found->company_id === (string) $this->user->company_id
            || DB::table('resource_shares')->where('shareable_id', $id)->where('shared_with_company_id', (string) $this->user->company_id)
                ->where('status', 'accepted')->exists()
            || DB::table('project_employees')->where('project_id', $id)->where('user_id', (string) $this->user->id)->exists();
    }

    /** The screens of a shared project read the settings of its type, which are its owner's. */
    private function isOfSharedProject(int $typeId): bool
    {
        return $this->reads && DB::table('projects')
            ->where(fn ($query) => $query->where('project_type_id', $typeId)->orWhere('sub_project_type_id', $typeId)->orWhere('sub_sub_project_type_id', $typeId))
            ->whereIn('id', DB::table('resource_shares')->select('shareable_id')->where('shared_with_company_id', (string) $this->user->company_id)->where('status', 'accepted'))
            ->exists();
    }
}

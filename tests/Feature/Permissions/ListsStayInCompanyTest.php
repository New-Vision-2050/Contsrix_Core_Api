<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Company\CompanyCore\Models\Company;
use Modules\RoleAndPermission\Access\ApiAccessRules;
use Modules\RoleAndPermission\Models\Permission;
use Modules\User\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\CreatesCompanies;
use Tests\Support\CreatesRecords;
use Tests\TestCase;
use Throwable;
use ZipArchive;

/**
 * A list names no record, so CompanyRecords has nothing to check and the query has to stay in the company by itself. Here
 * another company has a row in every table, and somebody with every permission asks for every list.
 */
class ListsStayInCompanyTest extends TestCase
{
    use CreatesCompanies;
    use CreatesRecords;
    use DatabaseTransactions;

    private const REFUSAL = 'User does not have the right permissions.';

    private const MARK = 'theirs-';

    private Company $company;

    private Company $other;

    private User $user;

    private User $stranger;

    private string $theirs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany();
        $this->other = $this->createCompany();
        $this->user = $this->createEmployee($this->company);
        $this->stranger = $this->createEmployee($this->other);
        $this->theirs = $this->project($this->other);
        tenancy()->initialize($this->company);
    }

    public function test_no_list_shows_a_row_of_another_company(): void
    {
        setPermissionsTeamId($this->company->id);
        $this->user->givePermissionTo(Permission::query()->where('guard_name', 'api')->get());
        $marks = $this->fillEveryTable();
        DB::table('management_hierarchies')->whereIn('id', [$this->user->management_hierarchy_id, $this->stranger->management_hierarchy_id])->update(['is_first_branch' => 1, 'path' => DB::raw('id')]);
        DB::table('programs')->update(['name' => '{"ar":"x","en":"x"}']);
        $project = $this->project();
        $this->member($project, array_keys(config('projectmanagement.permissions')));

        // What a list needs without saying so
        $needs = [
            'POST sub_entities/records/list/export' => [
                'sub_entity_id' => DB::table('sub_entities')->where('slug', 'employees')->value('id'), 'registration_form_id' => DB::table('registration_forms')->value('id'),
            ],
            'GET company-users/show-by-email' => ['email' => $this->user->email],
            'GET projects/inquiry/search' => ['q' => self::MARK],
            'GET ecommerce/dashboard/store-branches/search' => ['name' => self::MARK, 'search' => self::MARK],
            'GET ecommerce/dashboard/store-branches/by-type' => ['type' => 'main'],
            'GET ecommerce/dashboard/setting-pages/by-type' => ['type' => 'main'],
            'GET ecommerce/dashboard/store-branches/by-country' => ['country_id' => (string) Str::uuid()],
        ];

        $found = [];
        $unseen = [];
        foreach ($this->lists() as $list) {
            [$method, $uri] = explode(' ', $list);
            $names = $needs[$list] ?? (str_starts_with($uri, 'projects/attachment-requests') ? ['project_id' => $project] : []);
            try {
                $response = $this->send($method, $uri.'?'.http_build_query($names));
                if ($response->getStatusCode() === 422) {
                    $response = $this->send($method, $uri.'?'.http_build_query(['project_id' => $project] + $this->missing($response)));
                }
                $answer = $response->getStatusCode() === 200 ? $this->text($response) : null;
            } catch (Throwable) {
                $answer = null;
            }
            if ($answer === null) {
                $unseen[] = $list;

                continue;
            }
            foreach ($marks as $mark => $table) {
                if (str_contains($answer, (string) $mark)) {
                    $found[] = "{$list}: {$table}";
                }
            }
        }

        $this->assertSame([], array_values(array_unique($found)));
        $this->assertSame(
            [],
            array_values(array_diff($unseen, require __DIR__.'/unseen-lists.php')),
            'These gave no answer to read. Make them answer here, or look at them by hand and add them to unseen-lists.php.',
        );
    }

    public function test_a_person_gets_their_own_companies(): void
    {
        $second = $this->createCompany();
        $account = $this->createEmployee($second);
        DB::table('users')->where('id', $account->id)->update([
            'global_company_user_id' => $this->user->global_company_user_id, 'email' => $this->user->email,
        ]);
        $mine = [(string) $this->company->id, (string) $second->id];

        $signedIn = $this->send('GET', 'users/available-tenants-for-auth-user')->assertOk()->json('payload');
        $this->assertEqualsCanonicalizing($mine, array_column($signedIn, 'id'));
        $this->assertArrayHasKey('general_manager', $signedIn[0]);

        auth('api')->logout();
        $byEmail = $this->postJson('/api/v1/users/available-tenants-for-user', ['email' => $this->user->email])->assertOk()->json('payload');
        $this->assertEqualsCanonicalizing($mine, array_column($byEmail, 'id'));
        $this->assertSame(['id', 'name', 'logo', 'constrix_id'], array_keys($byEmail[0]));
    }

    /** @return array<string, array{string, string}> */
    public static function partsOfAProject(): array
    {
        return [
            'districts' => ['projects-districts', 'projects_districts'],
            'managements' => ['project-managements', 'project_managements'],
        ];
    }

    #[DataProvider('partsOfAProject')]
    public function test_parts_of_a_project_show_to_its_team_and_to_who_manages_projects(string $uri, string $table): void
    {
        [$mine, $next] = [$this->project(), $this->project()];
        foreach ([$mine => 'mine', $next => 'next', $this->theirs => 'theirs'] as $project => $name) {
            $this->row($table, ['project_id' => $project, 'name' => $name]);
        }
        $seen = fn (): array => collect($this->send('GET', $uri)->assertOk()->json('payload'))->pluck('name')->sort()->values()->all();

        $this->member($mine, ['PROJECT_SAFETY_VIEW']);
        $this->assertSame(['mine'], $seen());

        $this->user = $this->createEmployee($this->company);
        $this->hold('PROJECT_MANAGEMENT_LIST');
        $this->assertSame(['mine', 'next'], $seen());

        $this->insert('resource_shares', [
            'shareable_id' => $this->theirs, 'shareable_type' => 'project', 'owner_company_id' => $this->other->id,
            'shared_with_company_id' => $this->company->id, 'status' => 'accepted',
        ]);
        $this->assertSame(['mine', 'next', 'theirs'], $seen());
    }

    public function test_lists_for_all_companies_keep_their_common_rows(): void
    {
        $this->hold('PUBLIC_HOLIDAY_LIST');
        foreach (['common' => null, 'mine' => $this->placeOf('management_hierarchies', $this->company), 'theirs' => $this->placeOf('management_hierarchies', $this->other)] as $name => $id) {
            $this->row('public_holidays', ['branch_id' => $id, 'name' => $name]);
        }
        $theirType = $this->placeOf('project_types', $this->other);
        foreach (['common' => null, 'mine' => $this->placeOf('project_types', $this->company), 'theirs' => $theirType] as $name => $id) {
            $this->row('project_notification_site_status_types', ['project_type_id' => $id, 'name_ar' => $name, 'name_en' => $name, 'is_active' => 1]);
        }
        foreach (['common' => null, 'mine' => $this->company->id, 'theirs' => $this->other->id] as $name => $id) {
            $this->row('stakeholders', ['company_id' => $id, 'name' => $name]);
        }
        $seen = fn (string $uri): array => collect($this->send('GET', $uri)->assertOk()->json('payload'))
            ->map(fn (array $row) => $row['name_ar'] ?? $row['name'])->intersect(['common', 'mine', 'theirs'])->sort()->values()->all();

        $this->assertSame(['common', 'mine'], $seen('public-holidays?per_page=100'));
        $this->assertSame(['common', 'mine'], $seen('stakeholders?per_page=100'));

        $types = 'projects/notifications/site-status-types';
        $project = $this->project();
        $this->member($project, ['PROJECT_NOTIFICATION_CREATE']);
        $this->hold('PROJECT_TYPE_LIST');
        $this->assertSame(['common', 'mine'], $seen("{$types}/with-keys"));
        DB::table('projects')->where('id', $project)->update(['project_type_id' => $theirType]);
        $this->assertSame(['common', 'mine', 'theirs'], $seen("{$types}/with-keys"), 'A project of the company uses it.');
    }

    public function test_who_adds_a_notification_by_their_role_gets_the_site_status_types_of_the_project(): void
    {
        $types = ['mine' => $this->placeOf('project_types', $this->company), 'next' => $this->placeOf('project_types', $this->company)];
        foreach ($types as $name => $id) {
            $this->row('project_notification_site_status_types', ['project_type_id' => $id, 'name_ar' => $name, 'name_en' => $name, 'is_active' => 1]);
        }
        [$project, $other] = [$this->project(), $this->project()];
        DB::table('projects')->where('id', $project)->update(['project_type_id' => $types['mine']]);
        $this->member($project, ['PROJECT_NOTIFICATION_CREATE']);
        $address = 'projects/notifications/site-status-types/with-keys';

        $this->assertSame(['mine'], collect($this->send('GET', "{$address}?project_id={$project}")->assertOk()->json('payload'))->pluck('name_ar')->all());
        $this->send('GET', "{$address}?project_id={$other}")->assertNotFound();
    }

    public function test_the_search_by_number_stays_in_the_projects_of_the_caller(): void
    {
        [$mine, $next] = [$this->project(), $this->project()];
        foreach ([$mine => 'mine', $next => 'next', $this->theirs => 'theirs'] as $project => $name) {
            $this->row('project_order_permit', ['project_id' => $project, 'name' => "order-{$name}"]);
            DB::table('project_notifications')->where('id', $this->notification($project))->update(['notification_number' => "notice-{$name}"]);
        }
        $finds = fn (string $number): bool => $this->send('GET', "projects/inquiry/search?q={$number}")->status() === 200;
        $found = fn (): array => array_values(array_filter(
            ['order-mine', 'order-next', 'order-theirs', 'notice-mine', 'notice-next', 'notice-theirs'],
            $finds,
        ));

        $this->member($mine, ['PROJECT_SAFETY_VIEW']);
        $this->assertSame(['order-mine', 'notice-mine'], $found());

        $this->user = $this->createEmployee($this->company);
        $this->member($mine, ['PROJECT_WORK_ORDER_LIST']);
        $this->assertSame(['order-mine'], $found());

        // What they were given to do, whatever their role
        DB::table('project_notifications')->where('notification_number', 'notice-next')->update(['assigned_user_ids' => json_encode([(string) $this->user->id])]);
        DB::table('project_order_permit')->where('name', 'order-next')->update(['employee_id' => $this->user->id]);
        $this->assertSame(['order-mine', 'order-next', 'notice-next'], $found());

        $this->user = $this->createEmployee($this->company);
        $this->hold('PROJECT_MANAGEMENT_VIEW');
        $this->assertSame(['order-mine', 'order-next', 'notice-mine', 'notice-next'], $found());

        $this->user = $this->createEmployee($this->company);
        $this->hold('PROJECT_NOTIFICATION_LIST');
        $this->assertSame(['notice-mine', 'notice-next'], $found());
    }

    public function test_the_company_check_has_its_own_switch(): void
    {
        config(['api_access.enforced' => false]);
        $address = "projects/{$this->theirs}/order-permits";
        $this->assertSame(self::REFUSAL, $this->send('GET', $address)->json('error'));

        config(['company_records.enforced' => false]);
        $this->assertNotSame(self::REFUSAL, $this->send('GET', $address)->json('error'));
    }

    /**
     * One row of the other company in every table that has an owner.
     *
     * @return array<string, string> what an answer may not hold => its table
     */
    private function fillEveryTable(): array
    {
        $marks = [
            (string) $this->other->id => 'companies', (string) $this->stranger->id => 'users',
            (string) $this->stranger->global_company_user_id => 'company_users', $this->theirs => 'projects',
            self::MARK => 'the text of a row',
        ];
        $owner = [
            'company_id' => (string) $this->other->id, 'owner_company_id' => (string) $this->other->id, 'project_id' => $this->theirs,
            'user_id' => (string) $this->stranger->id, 'global_company_user_id' => (string) $this->stranger->global_company_user_id,
            'global_id' => (string) $this->stranger->global_company_user_id,
            'branch_id' => $this->placeOf('management_hierarchies', $this->other), 'project_type_id' => $this->placeOf('project_types', $this->other),
        ];

        $tables = array_keys(config('company_records.tables') + config('company_records.numbered'));
        foreach ([...$tables, 'users_can_access_management_hierarchies'] as $table) {
            if (in_array($table, ['users', 'companies', 'company_users', 'projects'], true) || ! Schema::hasTable($table)) {
                continue;
            }
            $values = [];
            foreach (Schema::getColumns($table) as $column) {
                if (isset($owner[$column['name']])) {
                    $values[$column['name']] = $owner[$column['name']];
                } elseif (in_array($column['name'], ['name', 'title', 'description', 'notes', 'subject', 'serial_number'], true)) {
                    $text = self::MARK.Str::random(6);
                    $values[$column['name']] = in_array($column['type_name'], ['json', 'longtext'], true) ? json_encode(['ar' => $text, 'en' => $text]) : $text;
                }
            }
            $id = $this->row($table, $values);
            if (Str::isUuid($id)) {
                $marks[$id] = $table;
            }
        }

        return $marks;
    }

    /** A branch or a project type of that company */
    private function placeOf(string $table, Company $company): string
    {
        return $this->row($table, ['company_id' => $company->id, 'name' => 'x', 'path' => null, 'parent_id' => null]);
    }

    /** @return list<string> every GET and every export that names nothing, apart from the public ones and what only a super admin opens */
    private function lists(): array
    {
        $rules = app(ApiAccessRules::class);
        $lists = [];
        foreach (Route::getRoutes() as $route) {
            $method = $route->methods()[0];
            $asks = $method === 'GET' || ($method === 'POST' && str_ends_with($route->uri(), '/export'));
            if ($asks && Str::startsWith($route->uri(), 'api/v1/') && ! str_contains($route->uri(), '{')
                && array_intersect(['public', 'closed'], $rules->for($route) ?? []) === []) {
                $lists[] = $rules->label($route);
            }
        }

        return array_values(array_unique($lists));
    }

    /** What an answer says, also when it is an Excel file. Null for a file that can't be read here. */
    private function text(TestResponse $response): ?string
    {
        $answer = match (true) {
            $response->baseResponse instanceof BinaryFileResponse => (string) file_get_contents($response->baseResponse->getFile()->getPathname()),
            $response->baseResponse instanceof StreamedResponse => $response->streamedContent(),
            default => (string) $response->getContent(),
        };
        if (str_starts_with($answer, '%PDF')) {
            return null;
        }
        if (! str_starts_with($answer, 'PK')) {
            return $answer;
        }

        $path = (string) tempnam(sys_get_temp_dir(), 'list');
        file_put_contents($path, $answer);
        $zip = new ZipArchive;
        $zip->open($path);
        $parts = array_map(fn (int $index) => (string) $zip->getFromIndex($index), range(0, $zip->numFiles - 1));
        $zip->close();
        unlink($path);

        return implode("\n", $parts);
    }

    /**
     * The fields that the list said it needs.
     *
     * @return array<string, string>
     */
    private function missing(TestResponse $response): array
    {
        $known = [
            'type' => 'branch', 'year' => '2027', 'month' => '1', 'date' => '2027-01-01', 'email' => 'x@example.test',
            'user_id' => (string) $this->user->id, 'global_id' => (string) $this->user->global_company_user_id, 'entity_type' => 'leave_request',
            'super_entity_id' => 'users', 'sub_entity_id' => (string) DB::table('sub_entities')->where('slug', 'employees')->value('id'),
            'registration_form_id' => (string) DB::table('registration_forms')->value('id'),
        ];

        return collect((array) $response->json('errors'))->map(fn ($error, $field) => $known[$field]
            ?? (str_contains((string) $field, 'date') ? '2027-01-05' : '1'))->all();
    }

    private function send(string $method, string $path): TestResponse
    {
        return $this->json($method, '/api/v1/'.$path, [], [
            'Authorization' => 'Bearer '.auth('api')->login($this->user->fresh()),
            'X-Tenant' => (string) $this->company->id,
            'Lang' => 'en',
        ]);
    }
}

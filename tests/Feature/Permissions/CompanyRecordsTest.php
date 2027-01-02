<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Company\CompanyCore\Models\Company;
use Modules\CompanyUser\Enum\CompanyUserRole;
use Modules\RoleAndPermission\Access\CompanyRecords;
use Modules\User\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesCompanies;
use Tests\Support\CreatesRecords;
use Tests\TestCase;

/**
 * A permission counts inside the company of whoever holds it, for every kind of record in config/company_records.php.
 */
class CompanyRecordsTest extends TestCase
{
    use CreatesCompanies;
    use CreatesRecords;
    use DatabaseTransactions;

    private const REFUSAL = 'User does not have the right permissions.';

    /** Tables with an owner that no request names by an id of theirs. */
    private const NOT_NAMED = [
        // Logs, and what the system keeps for itself
        'api_access_refusals', 'api_request_logs', 'audits', 'domains', 'permissions', 'sessions', 'settings', 'slow_queries', 'slow_requests',
        'verfication_data', 'verification_questions',
        // Reached through the record they hang on, which is in the map
        'applied_attendance_constraints', 'client_request_receiver_employees', 'client_request_service_term',
        'procedure_setting_step_action_takers', 'procedure_setting_step_concerned_management_hierarchies', 'project_order_permit_note_logs',
        // The assistant asks for the caller's own conversations only
        'assistant_actions', 'assistant_conversations', 'assistant_events', 'assistant_imports', 'assistant_turns',
        // Nothing uses them since management_hierarchies
        'branches', 'managements',
    ];

    /** Their id is a number that comes after the id of the record they are in, and the code looks for both together. */
    private const INSIDE_ANOTHER = ['procedure_setting_steps'];

    private Company $company;

    private User $user;

    private User $stranger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany();
        $this->user = $this->createEmployee($this->company);
        $this->stranger = $this->createEmployee($this->createCompany());
        tenancy()->initialize($this->company);
    }

    public function test_every_table_with_an_owner_is_in_the_map(): void
    {
        $known = [
            ...array_keys(config('company_records.tables')), ...array_keys(config('company_records.numbered')),
            'companies', 'company_users', 'projects', ...self::NOT_NAMED,
        ];
        $owners = ['company_id', 'owner_company_id', 'global_company_user_id', 'project_id', 'user_id'];
        $missing = [];
        foreach (Schema::getTables() as $table) {
            // The copies that a migration keeps of who held what
            if (str_starts_with($table['name'], 'before_')) {
                continue;
            }
            $columns = Schema::getColumnListing($table['name']);
            if (in_array('id', $columns, true) && array_intersect($owners, $columns) !== [] && ! in_array($table['name'], $known, true)) {
                $missing[] = $table['name'];
            }
        }

        $this->assertSame([], $missing, 'Add these to config/company_records.php, or to NOT_NAMED here with a reason.');
    }

    public function test_a_record_of_another_company_is_told_apart_in_every_table(): void
    {
        $wrong = [];
        foreach (['tables', 'numbered'] as $map) {
            foreach (array_diff(array_keys(config("company_records.{$map}")), self::INSIDE_ANOTHER) as $table) {
                foreach ([[$this->user, true], [$this->stranger, false]] as [$owner, $ours]) {
                    $id = $table === 'users' ? (string) $owner->id : $this->ownedRow($table, $owner);
                    if ($this->fits($this->naming($table, $id)) !== $ours) {
                        $wrong[] = $table.($ours ? ': our own is refused' : ': theirs gets through');
                    }
                }
            }
        }

        $this->assertSame([], $wrong);
    }

    /** A row whose owner is only in one of its columns, whichever that is. */
    public function test_one_owner_is_enough_to_be_refused(): void
    {
        $theirs = $this->row('bank_accounts', ['company_id' => '', 'global_id' => $this->stranger->global_company_user_id]);

        $this->assertFalse($this->fits(['GET', 'x/{thing}', ['thing' => $theirs]]));
    }

    public function test_it_looks_at_every_place_of_a_request(): void
    {
        $theirs = $this->row('bank_accounts', ['company_id' => $this->stranger->company_id, 'global_id' => $this->stranger->global_company_user_id]);

        $this->assertFalse($this->fits(['GET', 'x/{id}', ['id' => $theirs]]));
        $this->assertFalse($this->fits(['GET', 'x', [], ['any' => $theirs]]), 'The address');
        $this->assertFalse($this->fits(['POST', 'x', [], [], ['any' => $theirs]]), 'The body');
        $this->assertFalse($this->fits(['POST', 'x', [], [], ['rows' => [['thing' => $theirs]]]]), 'Deep in the body');
        $this->assertFalse($this->fits(['GET', 'x', [], ['any' => 'a,'.$theirs]]), 'Inside a list');
        $this->assertFalse($this->fits(['GET', 'x', [], ['any' => Str::upper($theirs)]]), 'Capital letters');
        $this->assertFalse($this->fits(['POST', 'x', [], ['any' => (string) Str::uuid()], ['any' => $theirs]]), 'Two values under one name');
        $this->assertTrue($this->fits(['GET', 'x/{id}', ['id' => (string) Str::uuid()]]), 'What is not there is not found, by the route');
    }

    public function test_a_company_may_not_be_asked_for_by_its_id(): void
    {
        $this->assertFalse($this->fits(['GET', 'x', [], ['company_id' => $this->stranger->company_id]]));
        $this->assertTrue($this->fits(['GET', 'x', [], ['company_id' => $this->company->id]]));
    }

    public function test_the_central_company_works_with_all_of_them(): void
    {
        $theirs = ['GET', 'x/{id}', ['id' => (string) $this->stranger->id]];
        $this->assertFalse($this->fits($theirs));

        DB::table('companies')->where('id', $this->company->id)->update(['is_central_company' => 1]);

        $this->assertTrue($this->fits($theirs));
    }

    /** @return array<string, array{string, string, string, 3?: array<string, mixed>}> method, address, permission key, body */
    public static function requestsAboutAStranger(): array
    {
        return [
            'switch off an employee' => ['PATCH', 'company-users/employees/{user}/status', 'employee.ACTIVATE', ['status' => 0]],
            'edit an employee' => ['POST', 'company-users/employees/{user}', 'employee.UPDATE', ['status' => 1]],
            'bank accounts of a person' => ['GET', 'bank_accounts/user/{user}', 'PROFILE_BANK_INFO_VIEW'],
            'salary of a person' => ['GET', 'user_salaries/user/{user}', 'PROFILE_SALARY_INFO_VIEW'],
            'contract of a person' => ['GET', 'employment_contracts/user/{user}', 'PROFILE_CONTRACT_WORK_VIEW'],
            'relatives of a person' => ['GET', 'user_relatives/user/{user}', 'PROFILE_MARITAL_STATUS_VIEW'],
            'a user' => ['GET', 'users/{user}', 'USER_VIEW'],
            'widget of a person' => ['GET', 'company-users/widget/user/{user}', 'USER_PROFILE_CONTACT_VIEW'],
            'profile of a person' => ['GET', 'company-users/profile/{user}', 'PROJECT_TYPE_LIST'],
            'delete a bank account' => ['DELETE', 'bank_accounts/{bank_accounts}', 'PROFILE_BANK_INFO_DELETE'],
            'delete a qualification' => ['DELETE', 'qualifications/{qualifications}', 'PROFILE_QUALIFICATION_DELETE'],
            'delete an experience' => ['DELETE', 'user_experiences/{user_experiences}', 'PROFILE_EXPERIENCE_DELETE'],
            'delete a course' => ['DELETE', 'user_educational_courses/{user_educational_courses}', 'PROFILE_COURSES_DELETE'],
            'delete a privilege' => ['DELETE', 'user_privileges/{user_privileges}', 'PROFILE_PRIVILEGES_DELETE'],
            'delete a certificate' => ['DELETE', 'professional_certificates/{professional_certificates}', 'PROFILE_CERTIFICATES_DELETE'],
            'delete a relative' => ['DELETE', 'user_relatives/{user_relatives}', 'PROFILE_MARITAL_STATUS_DELETE'],
            'delete an official document' => ['DELETE', 'companies/company-profile/official-document/{company_official_documents}', 'COMPANY_PROFILE_OFFICIAL_DOCUMENT_DELETE'],
            'edit a company' => ['PUT', 'companies/{company}', 'COMPANY_UPDATE', ['name' => 'X']],
            'switch on a company' => ['PUT', 'companies/{company}/activate', 'COMPANY_UPDATE', ['is_active' => 0]],
            'sign in as the admin of a company' => ['GET', 'auths/get-data-for-login-as-admin?company_id={company}', 'COMPANY_UPDATE'],
        ];
    }

    /** @param  array<string, mixed>  $body */
    #[DataProvider('requestsAboutAStranger')]
    public function test_a_permission_does_not_reach_another_company(string $method, string $path, string $key, array $body = []): void
    {
        $this->holdAny($key);
        $table = null;
        $id = '';
        $path = preg_replace_callback('/\{(\w+)\}/', function (array $found) use (&$table, &$id) {
            if ($found[1] === 'user' || $found[1] === 'company') {
                return (string) ($found[1] === 'user' ? $this->stranger->id : $this->stranger->company_id);
            }

            return $id = $this->ownedRow($table = $found[1], $this->stranger);
        }, $path);
        $before = $this->stateOf($table, $id);

        $this->assertRefused($this->send($method, $path, $body));
        $this->assertSame($before, $this->stateOf($table, $id), 'The record changed');
    }

    public function test_another_tenant_opens_nothing(): void
    {
        $this->holdAny('employee.LIST');

        $this->send('GET', 'company-users/employees')->assertSuccessful();
        $names = $this->send('GET', 'company-users/employees?per_page=100', [], (string) $this->stranger->company_id)->json('payload.*.name');
        $this->assertNotContains($this->stranger->name, $names);
        $this->assertRefused($this->send('GET', 'company-users/employees?tenant='.$this->stranger->company_id, [], ''));
    }

    public function test_permissions_on_all_the_companies_count_in_the_central_one_only(): void
    {
        $this->hold('COMPANY_LIST');
        $this->hold('PACKAGE_LIST');

        foreach (['companies', 'companies/widget', 'packages', 'company_access_programs/list'] as $path) {
            $this->assertRefused($this->send('GET', $path));
        }

        DB::table('companies')->where('id', $this->company->id)->update(['is_central_company' => 1]);

        foreach (['companies', 'companies/widget', 'packages'] as $path) {
            $this->assertNotSame(self::REFUSAL, $this->send('GET', $path)->json('error'), $path);
        }
    }

    public function test_the_form_of_a_user_lists_their_own_company_only(): void
    {
        $this->hold('USER_CREATE');

        $companies = $this->send('GET', 'companies?per_page=100')->assertSuccessful()->json('payload');

        $this->assertSame([(string) $this->company->id], array_column($companies, 'id'));
    }

    /** Adding a client adds its company first. The next step names that company, and no other one. */
    public function test_the_company_of_a_new_client_may_be_named_by_who_made_it(): void
    {
        $client = fn () => tap($this->createCompany(), fn (Company $one) => DB::table('companies')->where('id', $one->id)->update(['is_client' => 1]));
        [$made, $other] = [$client(), $client()];
        $this->row('audits', [
            'auditable_type' => $made->getMorphClass(), 'auditable_id' => $made->id, 'event' => 'created',
            'user_type' => User::class, 'user_id' => $this->user->id,
        ]);
        $naming = fn (Company $one) => ['POST', 'company-users/clients', [], [], ['company_id' => $one->id]];

        $this->assertTrue($this->fits($naming($made)));
        $this->assertFalse($this->fits($naming($other)));
    }

    public function test_who_adds_clients_adds_a_client_company_and_no_other(): void
    {
        $this->holdAny('client.CREATE');

        $this->assertRefused($this->send('POST', 'companies', ['name' => 'X']));
        $this->assertRefused($this->send('POST', 'companies', ['name' => 'X', 'is_broker' => 1]));
        $this->assertNotSame(self::REFUSAL, $this->send('POST', 'companies', ['is_client' => 1])->json('error'));
    }

    /** "USER_VIEW" is a permission, and "employee.UPDATE" the one of that table. */
    private function holdAny(string $key): void
    {
        if (! str_contains($key, '.')) {
            $this->hold($key);

            return;
        }

        [$role, $action] = explode('.', $key);
        $slug = $this->table(constant(CompanyUserRole::class.'::'.strtoupper($role)));
        $this->grant($this->user, "client-relations.{$slug}.".strtolower($action), "DYNAMIC.{$slug}_{$action}");
    }

    /** A record that leads to this person or to their company, directly or through others. */
    private function ownedRow(string $table, User $owner, int $depth = 0): string
    {
        $columns = config("company_records.tables.{$table}") ?? config("company_records.numbered.{$table}");
        $values = [];
        foreach ($columns as $column) {
            $to = config("company_records.links.{$column}");
            $values[$column] = match ($to) {
                'companies' => (string) $owner->company_id,
                'users' => (string) $owner->id,
                'company_users' => (string) $owner->global_company_user_id,
                'projects' => $this->project(Company::query()->findOrFail($owner->company_id)),
                '*' => (string) $owner->id,
                default => $depth < 6 ? $this->ownedRow($to, $owner, $depth + 1) : null,
            };
        }

        return $this->row($table, $values);
    }

    /** @return array{string, string, array<string, string>, 3?: array<string, string>} */
    private function naming(string $table, string $id): array
    {
        if (isset(config('company_records.tables')[$table])) {
            return ['GET', 'x/{thing}', ['thing' => $id]];
        }

        $field = config("company_records.fields.{$table}")[0] ?? null;
        if ($field !== null) {
            return ['GET', 'x', [], [$field => $id]];
        }

        $pattern = array_search($table, config('company_records.routes'), true);

        return ['GET', preg_replace('#\*$#', '{id}', str_replace(['*-with-relations', '/*/'], ['a-with-relations', '/a/'], $pattern)), ['id' => $id]];
    }

    /** @param  array{0: string, 1: string, 2: array<string, string>, 3?: array<string, mixed>, 4?: array<string, mixed>}  $request */
    private function fits(array $request): bool
    {
        [$method, $uri, $parameters, $query, $body] = $request + [3 => [], 4 => []];
        $sent = Request::create('/api/v1/x?'.http_build_query($query), $method, $body);
        $route = new Route($method, 'api/v1/'.$uri, fn () => null);
        $route->bind($sent);
        foreach ($parameters as $name => $value) {
            $route->setParameter($name, $value);
        }
        $sent->setRouteResolver(fn () => $route);

        return app(CompanyRecords::class)->allOfCaller($sent, $this->user);
    }

    private function stateOf(?string $table, string $id): string
    {
        $people = DB::table('users')->where('id', $this->stranger->id)->first(['status', 'management_hierarchy_id', 'deleted_at']);

        return json_encode([$people, $table === null ? null : DB::table($table)->where('id', $id)->first()]);
    }

    /** @param  array<string, mixed>  $body */
    private function send(string $method, string $path, array $body = [], ?string $tenant = null): TestResponse
    {
        return $this->json($method, '/api/v1/'.$path, $body, array_filter([
            'Authorization' => 'Bearer '.auth('api')->login($this->user->fresh()),
            'X-Tenant' => $tenant ?? (string) $this->company->id,
            'Lang' => 'en',
        ]));
    }

    private function assertRefused(TestResponse $response): void
    {
        $this->assertSame([404, self::REFUSAL], [$response->status(), $response->json('error')]);
    }
}

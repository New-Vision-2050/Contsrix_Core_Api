<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Company\CompanyCore\Models\Company;
use Modules\CompanyUser\Enum\CompanyUserRole;
use Modules\EmployeeTask\Models\EmployeeTaskRequest;
use Modules\RoleAndPermission\Access\ApiAccess;
use Modules\User\Models\User;
use Tests\Support\CreatesCompanies;
use Tests\TestCase;

/**
 * Every kind of word in an access rule (config/api_access.php): who it lets in, and who it does not.
 */
class ApiAccessWordsTest extends TestCase
{
    use CreatesCompanies;
    use DatabaseTransactions;

    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany();
        $this->user = $this->createEmployee($this->company);
    }

    public function test_a_permission_opens_its_own_rules_only(): void
    {
        $this->assertFalse($this->allows(['LOG_LIST']));
        $this->hold('LOG_LIST');

        $this->assertTrue($this->allows(['LOG_LIST']));
        $this->assertTrue($this->allows(['closed', 'LOG_LIST']));
        $this->assertFalse($this->allows(['LEAVE_POLICY_LIST']));
        $this->assertFalse($this->allows(['closed']));
    }

    public function test_a_group_takes_any_permission_of_its_programs(): void
    {
        $this->hold('WEBSITE_ICON_LIST');
        $this->assertFalse($this->allows(['group:employees']));

        $this->hold('LEAVE_POLICY_ASSIGN');
        $this->assertTrue($this->allows(['group:employees']));
        $this->assertTrue($this->allows(['group:structure']));
    }

    public function test_the_tables_of_the_program_settings_have_their_own_permissions(): void
    {
        $clients = $this->table(CompanyUserRole::CLIENT);
        $this->table(CompanyUserRole::BROKER);
        $this->grant($this->user, 'client-relations.'.$clients.'.create', 'DYNAMIC.'.$clients.'_CREATE');

        $this->assertTrue($this->allows(['section:any.CREATE']));
        $this->assertFalse($this->allows(['section:any.DELETE']));
        $this->assertSame(
            [true, false],
            [$this->allows(['section:client.CREATE']), $this->allows(['section:broker.CREATE'])],
        );
    }

    public function test_a_permission_on_one_table_does_not_open_another_through_a_shared_api(): void
    {
        $clients = $this->table(CompanyUserRole::CLIENT);
        $employees = $this->table(CompanyUserRole::EMPLOYEE);
        $form = fn (string $table) => (string) DB::table('sub_entities')->where('slug', $table)->value('registration_form_id');
        foreach (['LIST', 'DELETE', 'CREATE'] as $action) {
            $this->grant($this->user, "client-relations.{$clients}.{$action}", "DYNAMIC.{$clients}_{$action}");
        }

        $this->assertTrue($this->allows(['section:form.LIST'], input: ['registration_form_id' => $form($clients)]));
        $this->assertFalse($this->allows(['section:form.LIST'], input: ['registration_form_id' => $form($employees)]));
        $this->assertFalse($this->allows(['section:form.LIST'], input: ['registration_form_id' => [$form($clients)]]));
        $this->assertFalse($this->allows(['section:form.LIST']));

        $client = (string) CompanyUserRole::CLIENT->value;
        $employee = (string) CompanyUserRole::EMPLOYEE->value;
        $this->assertTrue($this->allows(['section:role.DELETE'], input: ['role_id' => $client]));
        $this->assertFalse($this->allows(['section:role.DELETE'], input: ['role_id' => $employee]));
        $this->assertFalse($this->allows(['section:role.DELETE'], input: ['role_id' => $client, 'role' => $employee]));
        $this->assertFalse($this->allows(['section:role.CREATE']), 'Without a role it is an employee');
        $this->assertFalse($this->allows(['section:role.CREATE'], input: ['role' => $client, 'company_id' => (string) Str::uuid()]));
    }

    public function test_a_request_that_names_two_tables_is_refused(): void
    {
        $clients = $this->table(CompanyUserRole::CLIENT);
        $this->grant($this->user, "client-relations.{$clients}.activate", "DYNAMIC.{$clients}_ACTIVATE");
        auth('api')->setUser($this->user);

        $ask = fn (array $query, array $body) => app(ApiAccess::class)->allows(
            Request::create('/x?'.http_build_query($query), 'POST', $body),
            ['section:role.ACTIVATE'],
        );

        $this->assertTrue($ask(['role_id' => 2], ['role_id' => '2']));
        $this->assertFalse($ask(['role_id' => 2], ['role_id' => 1]));
        $this->assertFalse($ask(['role_id' => 1], ['role_id' => 2]));
    }

    public function test_a_permission_on_a_table_opens_the_people_in_it(): void
    {
        $clients = $this->table(CompanyUserRole::CLIENT);
        $this->grant($this->user, "client-relations.{$clients}.view", "DYNAMIC.{$clients}_VIEW");
        $employee = $this->createEmployee($this->company);
        $client = $this->createEmployee($this->company);
        DB::table('company_users_companies')->where('global_company_user_id', $client->global_company_user_id)
            ->update(['role' => (string) CompanyUserRole::CLIENT->value]);

        $this->assertTrue($this->allows(['section:user.VIEW'], ['id' => $client->id]));
        $this->assertTrue($this->allows(['section:user.VIEW'], ['id' => $client->global_company_user_id]));
        $this->assertFalse($this->allows(['section:user.VIEW'], ['id' => $employee->id]));
        $this->assertFalse($this->allows(['section:user.VIEW'], ['id' => (string) Str::uuid()]));
    }

    public function test_own_is_the_one_who_is_signed_in(): void
    {
        $other = $this->createEmployee($this->company);

        $this->assertTrue($this->allows(['own:id'], ['id' => $this->user->id]));
        $this->assertTrue($this->allows(['own:id'], ['id' => $this->user->global_company_user_id]));
        $this->assertTrue($this->allows(['own:id'], uri: 'x/{id?}'));
        $this->assertFalse($this->allows(['own:id'], ['id' => $other->id]));
        $this->assertTrue($this->allows(['own:user_id'], input: ['user_id' => (string) $this->user->id]));
        $this->assertFalse($this->allows(['own:user_id']));
        $this->assertFalse($this->allows(['own:user_id'], input: ['user_id' => [$other->id]]));
    }

    public function test_a_member_of_a_project_goes_by_their_role_in_it(): void
    {
        $project = $this->project();
        $this->member($project, ['PROJECT_SAFETY_VIEW', 'PROJECT_ARCHIVE_UPDATE']);
        $this->hold('PROJECT_MANAGEMENT_UPDATE');

        $in = ['project' => $project];
        $this->assertTrue($this->allows(['project:PROJECT_SAFETY.VIEW'], $in));
        $this->assertFalse($this->allows(['project:PROJECT_SAFETY.UPDATE'], $in));
        $this->assertTrue($this->allows(['project:PROJECT_ARCHIVE.VIEW'], $in), 'Any permission on a tab opens it');
        $this->assertFalse($this->allows(['project:PROJECT_EMPLOYEE.VIEW'], $in));
        $this->assertTrue($this->allows(['project:*.VIEW'], $in));
    }

    public function test_who_is_not_in_the_project_goes_by_the_companys_permission(): void
    {
        $project = $this->project();
        $in = ['project' => $project];
        $this->assertFalse($this->allows(['project:PROJECT_SAFETY.VIEW'], $in));

        $this->hold('PROJECT_MANAGEMENT_VIEW');

        $this->assertTrue($this->allows(['project:PROJECT_SAFETY.VIEW'], $in));
        $this->assertFalse($this->allows(['project:PROJECT_SAFETY.UPDATE'], $in));
        $this->assertFalse($this->allows(['project:PROJECT_EMPLOYEE.VIEW'], $in), 'This tab is for the team');
        $this->assertTrue($this->allows(['project:PROJECT_EMPLOYEE.VIEW']), 'The contract screens send no project');
        $this->assertFalse($this->allows(['project:PROJECT_EMPLOYEE.VIEW@project']));
    }

    public function test_a_project_of_another_company_stays_closed_until_it_is_shared(): void
    {
        $project = $this->project($this->createCompany());
        $this->hold('PROJECT_MANAGEMENT_UPDATE');
        $in = ['project' => $project];
        $this->assertFalse($this->allows(['project:PROJECT_SAFETY.UPDATE'], $in));

        $this->insert('resource_shares', [
            'shareable_type' => 'project', 'shareable_id' => $project, 'owner_company_id' => (string) Str::uuid(),
            'shared_with_company_id' => $this->company->id, 'status' => 'accepted',
        ]);

        $this->assertTrue($this->allows(['project:PROJECT_SAFETY.UPDATE'], $in));
    }

    public function test_a_record_belongs_to_its_project(): void
    {
        $mine = $this->notification($this->project());
        $theirs = $this->notification($this->project($this->createCompany()));
        $rule = ['project:PROJECT_NOTIFICATION.VIEW@notification'];
        $this->assertFalse($this->allows($rule, ['id' => $mine]));

        $this->hold('PROJECT_MANAGEMENT_VIEW');

        $this->assertTrue($this->allows($rule, ['id' => $mine]));
        $this->assertFalse($this->allows($rule, ['id' => $theirs]));
        $this->assertFalse($this->allows($rule, ['id' => (string) Str::uuid()]));
    }

    public function test_the_employee_and_the_approver_of_a_task_open_it(): void
    {
        $task = $this->task($this->user);
        $other = $this->createEmployee($this->company);
        $this->assertTrue($this->allows(['people@task'], ['id' => $task]));
        $this->assertFalse($this->allows(['approver@task'], ['id' => $task]), 'Nobody approves their own request by having made it');

        $this->user = $other;
        $this->assertFalse($this->allows(['people@task'], ['id' => $task]));

        $process = $this->insert('processes', ['processable_type' => EmployeeTaskRequest::class, 'processable_id' => $task, 'execute_type' => 'x', 'status' => 'pending']);
        $this->insert('process_steps', ['process_id' => $process, 'assigned_user_id' => $other->id, 'status' => 'pending']);

        $this->assertTrue($this->allows(['people@task'], ['id' => $task]));
        $this->assertTrue($this->allows(['approver@task'], ['id' => $task]));
    }

    public function test_deleting_a_file_takes_the_permission_of_its_screen(): void
    {
        $other = $this->createEmployee($this->company);
        $theirs = $this->file(User::class, (string) $other->id);
        $company = $this->file(Company::class, (string) $this->company->id);
        $rule = ['people@media', 'files'];

        $this->assertTrue($this->allows($rule, ['id' => $this->file(User::class, (string) $this->user->id)]));
        $this->assertFalse($this->allows($rule, ['id' => $theirs]));

        $this->hold('PROFILE_PERSONAL_INFO_UPDATE');
        $this->assertTrue($this->allows($rule, ['id' => $theirs]));
        $this->assertFalse($this->allows($rule, ['id' => $company]));

        $stranger = $this->createEmployee($this->createCompany());
        tenancy()->initialize($this->company);
        $this->assertFalse($this->allows($rule, ['id' => $this->file(User::class, (string) $stranger->id)]));

        $this->hold('COMPANY_PROFILE_OFFICIAL_DATA_UPDATE');
        $this->assertTrue($this->allows($rule, ['id' => $company]));
    }

    public function test_an_approval_step_of_a_project_is_not_one_of_the_company(): void
    {
        $project = $this->project();
        $this->member($project, ['PROJECT_ARCHIVE_CYCLE_UPDATE']);
        $row = ['name' => 'P', 'type' => 'x', 'execute_type' => 'all'];
        $ofProject = $this->insert('procedure_settings', $row);
        $this->insert('project_procedure_settings', ['company_id' => $this->company->id, 'project_id' => $project, 'procedure_setting_id' => $ofProject]);
        $rule = ['project:PROJECT_ARCHIVE_CYCLE.UPDATE@procedure'];

        $this->assertTrue($this->allows($rule, ['procedureSettingId' => $ofProject], uri: 'x/{procedureSettingId}'));
        $this->assertFalse($this->allows($rule, ['id' => $this->insert('procedure_settings', $row)]));
    }

    /**
     * @param  list<string>  $rule
     * @param  array<string, mixed>  $parameters
     * @param  array<string, mixed>  $input
     */
    private function allows(array $rule, array $parameters = [], array $input = [], ?string $uri = null): bool
    {
        foreach ($rule as $part) {
            $this->assertTrue(ApiAccess::isKnown($part), $part);
        }

        $request = Request::create('/x', 'GET', $input);
        $route = new Route('GET', $uri ?? 'x/{'.(array_key_first($parameters) ?? 'nothing').'?}', fn () => null);
        $route->bind($request);
        foreach ($parameters as $name => $value) {
            $route->setParameter($name, (string) $value);
        }
        $request->setRouteResolver(fn () => $route);
        auth('api')->setUser($this->user);

        return app(ApiAccess::class)->allows($request, $rule);
    }

    private function hold(string $key): void
    {
        $this->grant($this->user, config("permissions.permissions.{$key}"), $key);
    }

    private function table(CompanyUserRole $role): string
    {
        $slug = 'table_'.Str::lower(Str::random(8));
        $form = $this->insert('registration_forms', ['name' => '{}', 'slug' => Str::random(8), 'company_user_role_map' => $role->value]);
        $this->insert('sub_entities', [
            'super_entity' => 'users', 'name' => $slug, 'slug' => $slug, 'icon' => 'x', 'main_program_id' => (string) Str::uuid(),
            'default_attributes' => '[]', 'registration_form_id' => $form,
        ]);

        return $slug;
    }

    private function project(?Company $company = null): string
    {
        return $this->insert('projects', [
            'serial_number' => Str::random(10), 'project_type_id' => 1, 'sub_project_type_id' => 1, 'sub_sub_project_type_id' => 1,
            'company_id' => ($company ?? $this->company)->id, 'status' => 1,
        ]);
    }

    /** @param  list<string>  $keys */
    private function member(string $project, array $keys): void
    {
        $role = $this->insert('project_roles', ['project_id' => $project, 'name' => 'R', 'slug' => Str::random(8)]);
        foreach ($keys as $key) {
            $name = config("projectmanagement.permissions.{$key}");
            $id = DB::table('project_permissions')->where('name', $name)->value('id')
                ?? $this->insert('project_permissions', ['name' => $name, 'submodule' => 'x', 'action' => 'x']);
            DB::table('project_role_permissions')->insert(['project_role_id' => $role, 'project_permission_id' => $id]);
        }
        $this->insert('project_employees', [
            'project_id' => $project, 'user_id' => $this->user->id, 'project_role_id' => $role, 'company_id' => $this->company->id,
        ]);
    }

    private function notification(string $project): string
    {
        return $this->insert('project_notifications', [
            'company_id' => DB::table('projects')->where('id', $project)->value('company_id'), 'project_id' => $project,
            'notification_number' => Str::random(8), 'created_by_user_id' => (string) Str::uuid(),
        ]);
    }

    private function task(User $user): string
    {
        return $this->insert('employee_task_requests', [
            'company_id' => $this->company->id, 'user_id' => $user->id, 'serial_number' => Str::random(8), 'title' => 'T',
            'duration_hours' => 1, 'task_date' => '2027-01-05', 'task_latitude' => 1, 'task_longitude' => 1,
        ]);
    }

    private function file(string $model, string $id): string
    {
        $row = ['model_type' => $model, 'model_id' => $id, 'collection_name' => 'c', 'name' => 'n', 'file_name' => 'n.pdf', 'disk' => 'local'];
        foreach (['manipulations', 'custom_properties', 'generated_conversions', 'responsive_images'] as $column) {
            $row[$column] = '[]';
        }

        return Schema::getColumnType('media', 'id') === 'char'
            ? $this->insert('media', $row + ['size' => 1])
            : (string) DB::table('media')->insertGetId($row + ['size' => 1]);
    }

    /** @param  array<string, mixed>  $row */
    private function insert(string $table, array $row): string
    {
        $row = ['id' => (string) Str::uuid()] + $row;
        Schema::withoutForeignKeyConstraints(fn () => DB::table($table)->insert($row));

        return $row['id'];
    }
}

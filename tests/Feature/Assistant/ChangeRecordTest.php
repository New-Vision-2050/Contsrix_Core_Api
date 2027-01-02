<?php

declare(strict_types=1);

namespace Tests\Feature\Assistant;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Assistant\Enums\TurnStatus;
use Modules\Assistant\Models\Event;
use Modules\Assistant\Models\Turn;
use Modules\Assistant\Records\Field;
use Modules\Assistant\Records\Groups\Forums;
use Modules\Assistant\Records\Groups\HumanResources;
use Modules\Assistant\Records\Groups\InsideProjects;
use Modules\Assistant\Records\Groups\People;
use Modules\Assistant\Records\Groups\Projects;
use Modules\Assistant\Records\Groups\Store;
use Modules\Assistant\Records\Groups\Website;
use Modules\Assistant\Records\Record;
use Modules\Assistant\Services\RecordCatalog;
use Modules\Assistant\Services\RecordPermissions;
use Modules\Assistant\Services\Rehearsal;
use Modules\Assistant\Services\ScreenRequest;
use Modules\Assistant\Tools\ChangeRecordTool;
use Modules\Company\CompanyCore\Models\Company;
use Modules\Company\CompanyCore\Models\Domain;
use Modules\CompanyUser\Enum\CompanyUserRole;
use Modules\EmployeeTask\Database\Seeders\EmployeeTaskTypeSeeder;
use Modules\JobTitle\Models\JobTitle;
use Modules\Project\ProjectManagement\Database\Seeders\ProjectPermissionsSeeder;
use Modules\Project\ProjectManagement\Models\ProjectManagement;
use Modules\Project\ProjectManagement\Models\ProjectNotificationType;
use Modules\RoleAndPermission\Enums\Permission;
use Modules\Shared\JobType\Models\JobType;
use Modules\User\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesCompanies;
use Tests\Support\CreatesRecords;
use Tests\Support\SendsWithOnePermission;
use Tests\Support\TalksToAssistant;
use Tests\TestCase;

/** Every kind of record in the catalog: added, edited and deleted through the API of its screen. */
class ChangeRecordTest extends TestCase
{
    use CreatesCompanies, CreatesRecords;
    use DatabaseTransactions;
    use TalksToAssistant;

    private Company $company;

    private User $actor;

    private Rehearsal $rehearsal;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('assistant_actions') || DB::table('cities')->count() === 0) {
            $this->markTestSkipped('Database tables missing.');
        }

        config(['mail.default' => 'array']);
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->switchOnAssistant(writes: ['*']);
        config(['assistant.daily_turns_per_user' => 10000]);
        $this->company = $this->createCompany();
        DB::table('companies')->where('id', $this->company->id)->update(['country_id' => DB::table('countries')->where('iso2', 'SA')->value('id')]);
        $this->actor = $this->named($this->createEmployee($this->company), 'مدير النظام');
        DB::table('users')->where('id', $this->actor->id)->update(['is_owner' => 1]);
        $this->named($this->createEmployee($this->company), 'سامي الحربي', $this->branchOf($this->actor));
        foreach (['نورة القحطاني', 'خالد المطيري'] as $name) {
            $this->named($this->createEmployee($this->company), $name, $this->branchOf($this->actor));
        }
        // Each of them came with a branch of this name, and one is enough.
        DB::table('management_hierarchies')->where(['company_id' => $this->company->id, 'name' => 'Branch'])->orderByDesc('id')->limit(2)->delete();
        DB::table('management_hierarchies')->where('id', $this->branchOf($this->actor))->update(['name' => 'الرياض', 'is_first_branch' => 1]);
        $this->mainManagement((int) $this->branchOf($this->actor));
        DB::table('source_management_hierarchies')->insert(['name' => 'الإدارة العامة', 'company_id' => $this->company->id, 'type' => 'management']);
        $this->mainManagement((int) DB::table('management_hierarchies')->where(['company_id' => $this->company->id, 'name' => 'Branch'])->value('id'));
        Domain::query()->create(['domain' => Str::random(8).'.example.test', 'company_id' => $this->company->id]);
        foreach (DB::table('management_hierarchies')->where('company_id', $this->company->id)->orderBy('id')->get() as $place) {
            $parent = DB::table('management_hierarchies')->where('id', $place->parent_id)->value('path');
            DB::table('management_hierarchies')->where('id', $place->id)->update(['path' => ltrim("{$parent}.{$place->id}", '.')]);
        }
        $this->company->refresh();
        tenancy()->end();
        tenancy()->initialize($this->company);
        app()->setLocale('ar');
        foreach (['general_manager' => 'محاسب', 'engineer' => 'مهندس'] as $key => $title) {
            $type = JobType::query()->create(['name' => "وظائف {$title}", 'company_id' => $this->company->id, 'status' => 1]);
            JobTitle::query()->create(['name' => $title, 'type' => $key, 'company_id' => $this->company->id, 'job_type_id' => $type->id, 'status' => 1]);
        }

        $this->grantEverything();
        $this->rehearsal = app(Rehearsal::class)->as($this->actor->fresh());
    }

    /** @return array<string, array{list<class-string>}> what a group needs from another one comes first */
    public static function screens(): array
    {
        return [
            'people and projects' => [[People::class, Projects::class, InsideProjects::class]],
            'human resources' => [[HumanResources::class]],
            'store' => [[Store::class]],
            'website' => [[Website::class]],
            'forums' => [[Forums::class]],
        ];
    }

    /** @param  list<class-string>  $groups */
    #[DataProvider('screens')]
    public function test_every_record_is_added_edited_and_deleted_and_nothing_else_changes(array $groups): void
    {
        $failures = $this->rehearse($groups);

        $this->assertSame([], $failures, implode("\n", $failures));
    }

    /**
     * Every save of every record, really sent with each of its permissions alone, and with none.
     *
     * @param  list<class-string>  $groups
     */
    #[DataProvider('screens')]
    public function test_one_permission_saves_and_none_is_refused(array $groups): void
    {
        SendsWithOnePermission::$failures = [];
        SendsWithOnePermission::$tried = [];
        $this->app->bind(ScreenRequest::class, SendsWithOnePermission::class);

        $this->rehearse($groups);

        $this->assertNotEmpty(SendsWithOnePermission::$tried);
        $this->assertSame([], SendsWithOnePermission::$failures);
    }

    /**
     * @param  list<class-string>  $groups
     * @return list<string> what went wrong
     */
    private function rehearse(array $groups): array
    {
        $failures = [];
        array_intersect([Projects::class, Store::class], $groups) === [] || $this->seededLists();
        in_array(InsideProjects::class, $groups, true) && $this->seededProjectLists();
        foreach ($groups as $group) {
            foreach (app($group)->records() as $record) {
                $failures = [...$failures, ...$this->rehearsal->failures($record)];
            }
        }

        return [...$failures, ...$this->rehearsal->clearUp()];
    }

    public function test_what_is_inside_a_project_is_found_by_its_project_and_kept_to_who_may_change_it(): void
    {
        $this->seed(ProjectPermissionsSeeder::class);
        $this->rehearsal->addLevels();
        $this->rehearsal->openTabs();
        $type = DB::table('project_types')->where(['company_id' => $this->company->id, 'name' => 'مباني سكنية كبيرة'])->value('id');
        $catalog = app(RecordCatalog::class);
        $change = fn (string $type, string $action, ?string $name, array $values) => $this->rehearsal->change($catalog->find($type), $action, $name, $values);
        $projects = collect(['برج النخيل', 'طريق الساحل'])->mapWithKeys(fn (string $name) => [$name => (string) ProjectManagement::query()->create([
            'name' => $name, 'company_id' => $this->company->id, 'manager_id' => (string) $this->actor->id, 'status' => 1,
            'project_type_id' => $type, 'sub_project_type_id' => $type, 'sub_sub_project_type_id' => $type,
        ])->getKey()]);
        $left = fn (string $project) => DB::table('project_contractors')->where('project_id', $projects[$project])->pluck('name')->all();

        foreach ($projects->keys() as $project) {
            $this->assertNull($change('project_contractor', 'add', null, ['project' => $project, 'name' => 'شركة النور', 'country' => 'المملكة العربية السعودية']));
        }
        $this->assertStringContainsString('برج النخيل', $change('project_contractor', 'delete', 'شركة النور', []));
        $this->assertNull($change('project_contractor', 'edit', 'شركة النور', ['project' => 'طريق الساحل', 'name' => 'شركة الفجر']));
        $this->assertSame([['شركة النور'], ['شركة الفجر']], [$left('برج النخيل'), $left('طريق الساحل')]);
        // Only one of the two was mentioned.
        $this->assertNull($change('project_contractor', 'delete', 'التاني', ['said' => 'شركة الفجر']));
        $this->assertSame([['شركة النور'], []], [$left('برج النخيل'), $left('طريق الساحل')]);

        // The model left out what the message names.
        $named = ['name' => 'شركة السلام', 'country' => 'المملكة العربية السعودية'];
        $this->assertStringContainsString('طريق الساحل', $change('project_contractor', 'add', null, $named));
        $this->assertNull($change('project_contractor', 'add', null, [...$named, 'said' => 'ضيف المقاول شركة السلام لبرج النخيل']));
        $this->assertContains('شركة السلام', $left('برج النخيل'));
        $this->assertNull($change('project_contractor', 'delete', null, ['said' => 'امسح شركة السلام']));
        $this->assertSame(['شركة النور'], $left('برج النخيل'));

        $join = ['project' => 'برج النخيل', 'employees' => 'سامي الحربي'];
        $role = DB::table('project_employees')->where('project_id', $projects['برج النخيل'])->where('user_id', $this->actor->id);
        $roleId = (clone $role)->value('project_role_id');
        $role->update(['project_role_id' => null]);
        $this->assertSame(__('assistant_records.not_in_project'), $change('project_employee', 'add', null, $join));
        $folder = ['name' => 'مخططات', 'project' => 'برج النخيل', 'access' => 'public'];
        $this->assertSame(__('assistant_records.not_in_project'), $change('folder', 'add', null, $folder));
        $role->update(['project_role_id' => $roleId]);
        $this->assertNull($change('project_employee', 'add', null, $join));
        $this->assertNull($change('folder', 'add', null, $folder));

        // "Take Sami off the team" is not "delete Sami", and what is in a project is found by the project.
        $meant = fn (array $arguments, string $message) => app(ChangeRecordTool::class)->ofItsKind($arguments, $this->rehearsal->viewer(), $message, fn () => true);
        $this->assertSame(
            ['action' => 'delete', 'type' => 'project_employee', 'name' => 'سامي الحربي', 'values' => ['project' => 'برج النخيل']],
            $meant(['action' => 'delete', 'type' => 'employee', 'name' => 'سامي الحربي'], 'معلش شيل سامي الحربي من فريق برج النخيل'),
        );
        $this->assertSame('folder', $meant(['action' => 'delete', 'type' => 'product', 'name' => 'مخططات', 'values' => ['project' => 'برج النخيل']], 'امسح مخططات من مشروع برج النخيل')['type']);
        $this->assertSame(
            ['action' => 'edit', 'type' => 'project', 'name' => 'برج النخيل', 'values' => ['manager' => 'سامي الحربي']],
            $meant(['action' => 'add', 'type' => 'project_employee', 'values' => $join], 'حط سامي الحربي مدير على مشروع برج النخيل'),
        );

        // Contractors go by the role in the project, whatever the company allows.
        $granted = DB::table('project_role_permissions')->where('project_role_id', $roleId)
            ->whereIn('project_permission_id', DB::table('project_permissions')->where('name', config('projectmanagement.permissions.PROJECT_CONTRACTOR_CREATE'))->select('id'));
        $this->assertSame(1, $granted->delete());
        $this->assertSame(__('assistant_records.not_in_project'), $change('project_contractor', 'add', null, ['project' => 'برج النخيل', ...$named]));
        $this->assertNull($change('project_contractor', 'edit', 'شركة النور', ['project' => 'برج النخيل', 'activity' => 'حفر']));

        // Without the role there, what it holds is not even listed.
        $role->update(['project_role_id' => null]);
        foreach (['folder' => 'مخططات', 'project_employee' => 'سامي الحربي'] as $type => $name) {
            $this->assertNotNull($change($type, 'delete', $name, []));
            $this->assertFalse($catalog->find($type)->lookup->names($this->rehearsal->viewer(), [], null)->contains($name));
        }
        DB::table('contractor_settings')->update(['is_shown' => 0]);
        $this->assertSame(__('assistant_records.not_in_project'), $change('project_contractor', 'add', null, ['project' => 'برج النخيل', 'name' => 'شركة البدر']));
    }

    public function test_a_name_that_is_no_employee_is_looked_for_where_the_user_may_look(): void
    {
        $branch = app(RecordCatalog::class)->find('branch')->lookup->names($this->rehearsal->viewer(), [], null)->first();
        $this->assertNull($this->rehearsal->change(app(RecordCatalog::class)->find('client'), 'add', null, [
            'name' => 'محمود السيد', 'phone' => '0550000101', 'email' => 'mahmoud@example.test', 'branches' => [$branch],
        ]));
        $find = fn () => $this->tool($this->send('محمود السيد رقمه كام')->json('payload.stream_token'), 'search_employees', ['name' => 'محمود السيد'])->json('answer');
        $this->assertStringContainsString('550000101', $find());

        DB::table('model_has_roles')->where('model_uuid', (string) $this->actor->id)->delete();
        $this->actor->unsetRelation('roles')->unsetRelation('permissions');
        // The employees table only, and not the clients one.
        $table = $this->table(CompanyUserRole::EMPLOYEE);
        $this->grant($this->actor, "users.{$table}*{$table}.list", "DYNAMIC.{$table}_LIST");
        Turn::query()->update(['status' => TurnStatus::DONE]);
        $this->assertSame(__('assistant.heading.employees', ['total' => 0])."\n".__('assistant.nothing'), $find());
    }

    public function test_records_are_read_with_the_permission_of_their_list_and_inside_open_tabs(): void
    {
        $this->seed(ProjectPermissionsSeeder::class);
        $this->rehearsal->addLevels();
        $this->rehearsal->openTabs();
        $type = DB::table('project_types')->where(['company_id' => $this->company->id, 'name' => 'مباني سكنية كبيرة'])->value('id');
        foreach (['برج النخيل', 'طريق الساحل'] as $name) {
            $project = ProjectManagement::query()->create([
                'name' => $name, 'company_id' => $this->company->id, 'manager_id' => (string) $this->actor->id, 'status' => 1,
                'project_type_id' => $type, 'sub_project_type_id' => $type, 'sub_sub_project_type_id' => $type,
            ]);
            $this->assertNull($this->rehearsal->change(app(RecordCatalog::class)->find('project_contractor'), 'add', null, [
                'project' => $name, 'name' => "مقاول {$name}", 'country' => 'المملكة العربية السعودية', 'activity' => 'تشطيبات',
            ]));
        }
        $read = function (array $arguments): string {
            $token = $this->send('سؤال')->json('payload.stream_token');
            $answer = $this->tool($token, 'find_records', $arguments)->json('answer');
            $this->finish($token);

            return $answer;
        };
        $inside = ['type' => 'project_contractor', 'project' => 'برج النخيل'];
        $refusal = __('assistant.no_permission', ['what' => __('assistant.what.find_records')]);

        // Whoever may change them sees them. Without any of it, no.
        $this->assertNotContains($refusal, [$read($inside), $read(['type' => 'brand'])]);
        DB::table('model_has_roles')->where('model_uuid', (string) $this->actor->id)->delete();
        $this->actor->unsetRelation('roles')->unsetRelation('permissions');
        $this->assertSame([$refusal, $refusal], [$read($inside), $read(['type' => 'brand'])]);
        $this->grant($this->actor, Permission::PROJECT_MANAGEMENT_LIST());

        $this->assertSame($refusal, $read(['type' => 'brand']));
        $this->assertSame("مقاول في مشروع: 1\nمقاول برج النخيل\n- الدولة: المملكة العربية السعودية\n- النشاط: تشطيبات", $read($inside));
        // "The work orders of Palm Tower": the project came as the name.
        $read(['type' => 'work_order', 'name' => 'برج النخيل']);
        $this->assertTrue(Event::query()->where('tool', 'find_records')->get()->contains(fn (Event $event) => $event->arguments == ['type' => 'work_order', 'project' => 'برج النخيل']));
        $this->assertStringContainsString('مقاول في مشروع: 2', $read(['type' => 'project_contractor']));
        $this->assertStringContainsString('طريق الساحل', $read(['type' => 'project_contractor', 'project' => 'مشروع غير موجود']));
        // Somebody else's project does not exist for them.
        $project->update(['company_id' => $this->createCompany()->id]);
        $this->assertStringNotContainsString('طريق الساحل', $read(['type' => 'project_contractor']));
        DB::table('contractor_settings')->update(['is_shown' => 0]);
        $this->assertSame(__('assistant_records.not_in_project'), $read($inside));
    }

    private function mainManagement(int $branchId): void
    {
        DB::table('management_hierarchies')->insert([
            'name' => 'إدارة', 'company_id' => $this->company->id, 'type' => 'management', 'parent_id' => $branchId, 'is_main' => 1,
        ]);
    }

    /** Lists that the app seeds, and a type with its two levels. */
    private function seededLists(): void
    {
        foreach (['social_icons', 'project_schemas', 'term_services', 'client_request_services', 'client_request_receiver_from', 'client_request_types'] as $table) {
            foreach (['الأول', 'الثاني'] as $name) {
                $row = ['name' => "{$table} {$name}", 'type' => Str::random(6), 'key' => Str::random(6), 'created_at' => now()];
                DB::table($table)->insert(array_intersect_key($row, array_flip(Schema::getColumnListing($table))) + ($table === 'social_icons' ? ['id' => (string) Str::uuid()] : []));
            }
        }
        $this->rehearsal->addLevels();
        $this->rehearsal->openTabs();
    }

    /** What a project manager may do in it, and what a work order and a notification choose from. */
    private function seededProjectLists(): void
    {
        $this->seed([ProjectPermissionsSeeder::class, EmployeeTaskTypeSeeder::class]);
        foreach (['الأول', 'الثاني'] as $number => $name) {
            DB::table('order_permit')->insert(['code' => 901 + $number, 'type' => "{$name} type", 'description' => "تمديد {$name}"]);
            ProjectNotificationType::query()->create(['name_ar' => "عطل {$name}", 'name_en' => "Fault {$number}", 'type' => $number === 0 ? 'electricity' : 'water', 'is_active' => true]);
        }
    }

    private function grantEverything(): void
    {
        foreach (app(RecordCatalog::class)->all() as $record) {
            foreach ($this->neededFor($record) as $permission) {
                $this->grant($this->actor, $permission);
            }
        }
    }

    /** @return list<string> one of each list that its actions and its fields ask for */
    private function neededFor(Record $record): array
    {
        $permissions = app(RecordPermissions::class);

        return array_column([
            ...array_merge(...array_map(fn (string $action) => $permissions->toDo($action, $record) ?? [], ['add', 'edit', 'delete'])),
            ...array_merge(...array_map(fn (Field $field) => $permissions->toSet($field, $record), $record->fields)),
        ], 0);
    }
}

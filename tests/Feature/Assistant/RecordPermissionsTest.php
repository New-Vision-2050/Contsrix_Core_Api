<?php

declare(strict_types=1);

namespace Tests\Feature\Assistant;

use App\Support\Permission\PermissionCheck;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Assistant\Services\RecordCatalog;
use Modules\Assistant\Services\RecordPermissions;
use Modules\Assistant\Services\Toolbox;
use Modules\RoleAndPermission\Enums\Permission;
use Modules\User\Models\User;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\CreatesCompanies;
use Tests\Support\TalksToAssistant;
use Tests\TestCase;

/** Who may read, add, edit and delete what from the chat: the permissions of the route and of the button, both. */
class RecordPermissionsTest extends TestCase
{
    use CreatesCompanies;
    use DatabaseTransactions;
    use TalksToAssistant;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('assistant_actions') || DB::table('permissions')->count() === 0) {
            $this->markTestSkipped('Database tables missing.');
        }

        $this->switchOnAssistant(writes: ['*']);
        $company = $this->createCompany();
        $this->actor = $this->createEmployee($company);
        $this->grant($this->actor, Permission::ROLE_LIST());
        $this->actingAs($this->actor, 'api');
        tenancy()->initialize($company);
    }

    public function test_every_action_on_every_record_needs_each_of_its_permissions(): void
    {
        $box = app(Toolbox::class);
        $permissions = app(RecordPermissions::class);
        $checked = 0;

        foreach (app(RecordCatalog::class)->all() as $type => $record) {
            foreach (['add', 'edit', 'delete', 'list'] as $action) {
                $needed = $action === 'list' ? $permissions->toRead($record) : $permissions->toDo($action, $record);
                if ($needed === null) {
                    continue;
                }
                [$tool, $arguments] = $action === 'list' ? ['find_records', ['type' => $type]] : ['change_record', ['type' => $type, 'action' => $action]];
                $mayWith = function (array $names) use ($box, $tool, $arguments): bool {
                    $this->holdOnly($names);

                    return $box->allows($box->find($tool), $arguments);
                };
                $all = array_column($needed, 0);

                $this->assertNotContains([], $needed, "{$action} {$type}");
                $this->assertTrue($mayWith($all), "{$action} {$type} with all of them");
                $this->assertFalse($mayWith([]), "{$action} {$type} with none");
                foreach ($needed as $group) {
                    // Whoever may change a thing may see it, so for seeing it the whole feature is taken away.
                    $taken = fn (string $name): bool => collect($group)->contains(fn (string $one) => Str::endsWith($one, ['.list', '.view'])
                        ? Str::startsWith($name, Str::beforeLast($one, '.').'.') : $name === $one);
                    $without = array_filter(Permission::all(), fn (string $name) => ! $taken($name));
                    $this->assertFalse($mayWith($without), "{$action} {$type} with all but {$group[0]}");
                }
                $checked++;
            }
        }

        $this->assertGreaterThan(200, $checked);
    }

    public function test_the_buttons_that_ask_for_something_else_than_their_route(): void
    {
        $needed = function (string $type, string $action): array {
            $record = app(RecordCatalog::class)->find($type);
            $permissions = app(RecordPermissions::class);

            return match ($action) {
                'add', 'edit', 'delete' => $permissions->toDo($action, $record),
                'list' => $permissions->toRead($record),
                default => $permissions->toSet(collect($record->fields)->firstWhere('param', $action), $record),
            };
        };

        $this->assertSame([[Permission::ORGANIZATION_BRANCH_DELETE()], [Permission::ORGANIZATION_MANAGEMENT_DELETE()]], $needed('management', 'delete'));
        $this->assertSame([[Permission::COMPANY_PROFILE_BRANCH_CREATE()]], $needed('branch', 'add'));
        $this->assertSame([[Permission::ECOMMERCE_STORE_BRANCH_UPDATE()]], $needed('store_branch', 'edit'));
        $this->assertSame([[Permission::ECOMMERCE_STORE_BRANCH_ACTIVATE()]], $needed('store_branch', 'is_active'));
        $this->assertSame([[Permission::ECOMMERCE_FEATURE_LIST()]], $needed('store_feature', 'list'));
        $this->assertContains([Permission::ECOMMERCE_ECO_BRAND_ACTIVATE()], $needed('brand', 'is_active'));
        $this->assertSame([[Permission::MEDICAL_INSURANCE_DELETE()]], $needed('medical_insurance', 'delete'));
        $this->assertSame([[Permission::MEDICAL_INSURANCE_LIST()]], $needed('medical_insurance', 'list'));
        $this->assertSame([[Permission::ECOMMERCE_COUPON_ACTIVATE()]], $needed('coupon', 'is_active'));
        $this->assertSame([[Permission::ORGANIZATION_JOB_TYPE_ACTIVATE()]], $needed('job_type', 'status'));
        $this->assertSame([[Permission::USER_UPDATE()], [Permission::PROFILE_CONTACT_INFO_UPDATE()], [Permission::USER_PROFILE_CONTACT_UPDATE()]], $needed('employee', 'phone'));
        $this->assertSame([[Permission::SUB_ENTITY_UPDATE()]], $needed('employee', 'status'));
        $this->assertContains([Permission::SUB_ENTITY_UPDATE()], $needed('client', 'status'));
    }

    public function test_asking_uses_nothing_up_of_what_the_company_bought(): void
    {
        $this->holdOnly([Permission::FOLDER_CREATE(), Permission::FOLDER_DELETE()]);
        $limit = ['company_id' => $this->actor->company_id, 'permission_id' => DB::table('permissions')->where('name', Permission::FOLDER_CREATE())->value('id')];
        DB::table('company_permissions_limits')->insert([...$limit, 'id' => (string) Str::uuid(), 'limit' => 5, 'actual_limit' => 3]);

        // Adding takes one off and deleting gives one back, so each is looked at by itself.
        foreach ([Permission::FOLDER_CREATE(), Permission::FOLDER_DELETE()] as $permission) {
            $this->assertTrue(app(PermissionCheck::class)->allowsAny([$permission]));
            $this->assertSame(3, (int) DB::table('company_permissions_limits')->where($limit)->value('actual_limit'), $permission);
        }
    }

    /** @param  array<int, string>  $names */
    private function holdOnly(array $names): void
    {
        $role = DB::table('model_has_roles')->where('model_uuid', (string) $this->actor->id)->value('role_id');
        DB::table('role_has_permissions')->where('role_id', $role)->delete();
        DB::table('role_has_permissions')->insert(DB::table('permissions')->whereIn('name', $names)->pluck('id')
            ->map(fn (string $id) => ['role_id' => $role, 'permission_id' => $id])->all());
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actor->unsetRelation('roles')->unsetRelation('permissions');
    }
}

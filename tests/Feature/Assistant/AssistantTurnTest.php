<?php

declare(strict_types=1);

namespace Tests\Feature\Assistant;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Company\CompanyCore\Models\Domain;
use Modules\Company\CompanyCore\Models\Company;
use Modules\JobTitle\Models\JobTitle;
use Modules\RoleAndPermission\Enums\Permission;
use Modules\User\Models\User;
use Tests\Support\CreatesCompanies;
use Tests\TestCase;

/**
 * The assistant sees what its user may see, and nothing else.
 */
class AssistantTurnTest extends TestCase
{
    use CreatesCompanies;
    use DatabaseTransactions;

    private Company $company;

    private User $actor;

    private User $sameBranch;

    private User $otherBranch;

    private User $stranger;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('assistant_turns')) {
            $this->markTestSkipped('Database tables missing.');
        }

        config([
            'assistant.enabled' => true, 'assistant.companies' => ['*'], 'assistant.service_secret' => 'test-secret',
            'assistant.provider' => 'local', 'assistant.daily_turns_per_user' => 5,
        ]);

        $otherCompany = $this->createCompany();
        $this->company = $this->createCompany();
        $this->stranger = $this->named($this->createEmployee($otherCompany), 'سامي الغريب');
        $this->actor = $this->named($this->createEmployee($this->company), 'مدير الفرع');
        $this->sameBranch = $this->named($this->createEmployee($this->company), 'سامي محمد الحربي', $this->branchOf($this->actor));
        $this->otherBranch = $this->named($this->createEmployee($this->company), 'سامي البعيد');
        tenancy()->initialize($this->company);
    }

    public function test_it_is_closed_unless_it_is_switched_on_for_the_company(): void
    {
        foreach ([['assistant.enabled' => false], ['assistant.enabled' => true, 'assistant.companies' => [(string) Str::uuid()]]] as $config) {
            config($config);
            $this->assertFalse($this->dashboard()->getJson('/api/v1/assistant/status')->assertOk()->json('payload.enabled'));
            $this->send('مرحبا')->assertNotFound();
        }
    }

    public function test_it_can_be_opened_for_a_company_by_its_domain(): void
    {
        Domain::query()->create(['domain' => 'one.example.test', 'company_id' => $this->company->id]);
        config(['assistant.companies' => ['other.example.test']]);
        $this->assertFalse($this->dashboard()->getJson('/api/v1/assistant/status')->json('payload.enabled'));

        config(['assistant.companies' => ['one.example.test']]);
        $this->assertTrue($this->dashboard()->getJson('/api/v1/assistant/status')->json('payload.enabled'));
    }

    public function test_the_turn_token_needs_the_service_secret_and_opens_nothing_else(): void
    {
        $token = $this->send('مرحبا')->assertOk()->json('payload.stream_token');
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/v1/assistant/turn', ['X-Assistant-Turn' => $token])->assertUnauthorized();
        $this->getJson('/api/v1/assistant/turn', ['X-Assistant-Turn' => 'x', 'X-Assistant-Secret' => 'test-secret'])->assertUnauthorized();
        $this->getJson('/api/v1/users/me', ['X-Assistant-Turn' => $token, 'X-Assistant-Secret' => 'test-secret', 'Authorization' => "Bearer {$token}"])
            ->assertUnauthorized();
        $this->assertDatabaseMissing('assistant_turns', ['token_hash' => $token]);

        $this->service($token)->getJson('/api/v1/assistant/turn')->assertOk();
    }

    public function test_an_expired_or_finished_turn_is_closed(): void
    {
        $token = $this->send('مرحبا')->json('payload.stream_token');
        $this->service($token)->postJson('/api/v1/assistant/turn/finish', ['status' => 'done', 'text' => 'أهلا'])->assertOk();
        $this->service($token)->getJson('/api/v1/assistant/turn')->assertUnauthorized();

        $token = $this->send('مرحبا')->json('payload.stream_token');
        $this->travel(301)->seconds();
        $this->service($token)->getJson('/api/v1/assistant/turn')->assertUnauthorized();
    }

    public function test_tools_follow_the_permissions_of_the_user(): void
    {
        $token = $this->send('مين غايب؟')->json('payload.stream_token');
        $this->assertSame([], $this->service($token)->getJson('/api/v1/assistant/turn')->assertOk()->json('tools'));

        // The model asks anyway.
        $this->tool($token, 'get_attendance', ['day' => 'today'])->assertOk()->assertJsonPath('error', 'not_allowed');
        $this->tool($token, 'drop_users', [])->assertOk()->assertJsonPath('error', 'not_allowed');
        $this->assertSame(
            ['drop_users' => 'refused', 'get_attendance' => 'refused'],
            DB::table('assistant_events')->where('user_id', $this->actor->id)->orderBy('tool')->pluck('outcome', 'tool')->all(),
        );

        $this->grant($this->actor, Permission::USER_LIST());
        $names = collect($this->service($token)->getJson('/api/v1/assistant/turn')->json('tools'))->pluck('name')->all();
        $this->assertSame(['search_employees'], $names);
    }

    public function test_employees_come_from_the_users_branches_only(): void
    {
        $this->grant($this->actor, Permission::USER_LIST());
        $token = $this->send('دور على سامي الحربي')->json('payload.stream_token');

        $result = $this->tool($token, 'search_employees', ['name' => 'سامي'])->assertOk()->json();
        $this->assertSame([1, ['سامي محمد الحربي']], [$result['total'], array_column($result['rows'], 'name')]);
        $this->assertSame(1, $this->tool($token, 'search_employees', ['name' => 'سامي الحربي'])->json('total'));

        DB::table('users_can_access_management_hierarchies')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $this->actor->id, 'management_hierarchy_id' => $this->branchOf($this->otherBranch),
        ]);
        $this->assertSame(2, $this->tool($token, 'search_employees', ['name' => 'سامي'])->json('total'));

        // The owner sees the whole company, and still not another company.
        DB::table('users')->where('id', $this->actor->id)->update(['is_owner' => 1]);
        $this->assertSame(2, $this->tool($token, 'search_employees', ['name' => 'سامي'])->json('total'));
        $this->assertSame(4, DB::table('assistant_events')->where('outcome', 'allowed')->where('user_id', $this->actor->id)->count());
    }

    public function test_employees_can_be_found_by_job_title_and_branch(): void
    {
        $this->grant($this->actor, Permission::USER_LIST());
        $titleId = JobTitle::query()->create(['name' => ['ar' => 'مهندس مدني', 'en' => 'Civil engineer'], 'type' => 'engineer'])->id;
        DB::table('user_professional_datas')->where('user_id', $this->sameBranch->id)->update(['job_title_id' => $titleId]);
        DB::table('management_hierarchies')->where('id', $this->branchOf($this->actor))->update(['name' => 'فرع جدة']);
        app()->setLocale('ar');
        $token = $this->send('المهندسين')->json('payload.stream_token');

        $result = $this->tool($token, 'search_employees', ['job_title' => 'مدني', 'branch' => 'جدة'])->assertOk()->json();
        $this->assertSame(1, $result['total']);
        $this->assertEquals(
            ['name' => 'سامي محمد الحربي', 'job_title' => 'مهندس مدني', 'branch' => 'فرع جدة', 'status' => 'active'],
            $result['rows'][0],
        );
        $this->assertSame(0, $this->tool($token, 'search_employees', ['branch' => 'الدمام'])->json('total'));
    }

    public function test_only_listed_fields_reach_the_model(): void
    {
        $this->grant($this->actor, Permission::USER_LIST());

        $token = $this->send('سامي')->json('payload.stream_token');
        $row = $this->tool($token, 'search_employees', ['name' => 'سامي'])->json('rows.0');
        $this->assertSame(['branch', 'name', 'status'], collect($row)->keys()->sort()->values()->all());
        $this->finish($token);

        // Outside our server: names, jobs and attendance only.
        config(['assistant.provider' => 'anthropic']);
        $token = $this->send('سامي')->json('payload.stream_token');
        $row = $this->tool($token, 'search_employees', ['name' => 'سامي'])->json('rows.0');
        $this->assertSame(['name'], array_keys($row));
    }

    public function test_attendance_of_a_day(): void
    {
        $this->grant($this->actor, Permission::EMPLOYEE_ATTENDANCE_VIEW());
        $this->travelTo('2026-12-31 12:00:00');
        $this->attendance($this->actor, '2026-12-31', ['is_late' => 1, 'clock_in_time' => '2026-12-31 07:00:00']);
        $this->attendance($this->sameBranch, '2026-12-31', ['is_absent' => 1]);
        $this->attendance($this->otherBranch, '2026-12-31', ['is_absent' => 1]);
        $this->attendance($this->sameBranch, '2026-12-30', ['clock_in_time' => '2026-12-30 05:00:00']);
        $token = $this->send('مين غايب؟')->json('payload.stream_token');

        $absent = $this->tool($token, 'get_attendance', ['day' => 'today', 'status' => 'absent'])->assertOk()->json();
        $this->assertSame(['سامي محمد الحربي'], array_column($absent['rows'], 'name'));
        $this->assertSame('2026-12-31', $absent['day']);
        $this->assertEquals(['late' => 1, 'absent' => 1], $absent['counts']);

        $yesterday = $this->tool($token, 'get_attendance', ['day' => 'yesterday', 'employee_name' => 'سامي'])->json();
        $this->assertSame(['present'], array_column($yesterday['rows'], 'attendance'));

        $this->tool($token, 'get_attendance', ['day' => 'tomorrow'])->assertJsonPath('error', 'invalid_arguments');
    }

    public function test_limits(): void
    {
        $this->send('1')->assertOk();
        $this->send('2')->assertConflict();
        DB::table('assistant_turns')->update(['status' => 'done']);

        DB::table('assistant_turns')->update(['cost_usd' => 100]);
        $this->send('2')->assertTooManyRequests();
        DB::table('assistant_turns')->update(['cost_usd' => 0]);

        config(['assistant.daily_turns_per_user' => 1]);
        $this->send('2')->assertTooManyRequests();
    }

    public function test_a_chat_belongs_to_its_user(): void
    {
        $sent = $this->send('سؤال')->json('payload');
        $this->service($sent['stream_token'])->postJson('/api/v1/assistant/turn/finish', ['status' => 'done', 'text' => 'رد'])->assertOk();
        $uri = '/api/v1/assistant/conversations/'.$sent['conversation_id'];

        $this->assertSame(['سؤال', 'رد'], collect($this->dashboard()->getJson($uri)->assertOk()->json('payload.messages'))->pluck('text')->all());
        $this->actingAs($this->sameBranch, 'api')->getJson($uri)->assertNotFound();
        $this->actingAs($this->sameBranch, 'api')->deleteJson($uri)->assertNotFound();
        $this->actingAs($this->sameBranch, 'api')
            ->postJson('/api/v1/assistant/messages', ['text' => 'x', 'conversation_id' => $sent['conversation_id']])->assertNotFound();
    }

    // ---- Helpers ---------------------------------------------------------------------------

    private function dashboard(): static
    {
        return $this->actingAs($this->actor->fresh(), 'api')->withHeaders(['X-Tenant' => (string) $this->company->id]);
    }

    private function send(string $text): TestResponse
    {
        return $this->dashboard()->postJson('/api/v1/assistant/messages', ['text' => $text]);
    }

    /** The assistant service: no login, only the turn token and the shared secret. */
    private function service(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['X-Assistant-Turn' => $token, 'X-Assistant-Secret' => 'test-secret']);
    }

    /** @param array<string, mixed> $arguments */
    private function tool(string $token, string $name, array $arguments): TestResponse
    {
        return $this->service($token)->postJson("/api/v1/assistant/turn/tools/{$name}", ['arguments' => $arguments]);
    }

    private function finish(string $token): void
    {
        $this->service($token)->postJson('/api/v1/assistant/turn/finish', ['status' => 'done'])->assertOk();
    }

    private function branchOf(User $user): string
    {
        return (string) DB::table('user_professional_datas')->where('user_id', $user->id)->value('branch_id');
    }

    /** Names the employee and puts them in a branch, their own one if none is given. */
    private function named(User $user, string $name, ?string $branchId = null): User
    {
        $branchId ??= (string) $user->management_hierarchy_id;
        DB::table('users')->where('id', $user->id)->update(['name' => $name]);
        DB::table('user_professional_datas')->insert([
            'id' => (string) Str::uuid(), 'company_id' => $user->company_id, 'global_id' => $user->global_company_user_id,
            'user_id' => $user->id, 'branch_id' => $branchId, 'management_id' => $branchId,
        ]);

        return $user;
    }

    /** @param array<string, mixed> $values */
    private function attendance(User $user, string $day, array $values): void
    {
        DB::table('attendances')->insert($values + [
            'id' => (string) Str::uuid(), 'user_id' => $user->id, 'company_id' => $user->company_id,
            'business_date' => $day, 'start_time' => $day.' 05:00:00', 'status' => 'active',
            'is_late' => 0, 'is_absent' => 0, 'is_holiday' => 0, 'clock_in_time' => null,
        ]);
    }
}

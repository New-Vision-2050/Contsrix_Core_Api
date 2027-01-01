<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Attendance\Services\DefaultConstraintService;
use Modules\Company\CompanyCore\Models\Company;
use Modules\Company\ManagementHierarchy\Models\ManagementHierarchy;
use Modules\User\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesCompanies;
use Tests\TestCase;

/**
 * What every employee does for themselves works whatever their role or the company's package:
 * here the employee has no role and no permission, and the company has no package.
 */
class SelfServiceTest extends TestCase
{
    use CreatesCompanies;
    use DatabaseTransactions;

    private const PLACE = ['latitude' => 24.7, 'longitude' => 46.6];

    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        // The automatic clock-out is a delayed job; the sync queue would run it at once.
        Queue::fake();

        // A Monday morning, inside the default working hours.
        Carbon::setTestNow(Carbon::parse('2027-01-04 09:30:00', 'Asia/Riyadh')->utc());

        $this->company = $this->createCompany();
        $this->user = $this->createEmployee($this->company);

        $branch = ManagementHierarchy::query()->findOrFail($this->user->management_hierarchy_id);
        $branch->forceFill(['manager_id' => $this->user->id] + self::PLACE);
        app(DefaultConstraintService::class)->createForBranch($branch);
        DB::table('user_professional_datas')->updateOrInsert(
            ['user_id' => $this->user->id, 'company_id' => $this->company->id],
            [
                'id' => (string) Str::uuid(), 'global_id' => $this->user->global_company_user_id, 'branch_id' => $branch->id, 'management_id' => $branch->id,
                'attendance_constraint_id' => DB::table('attendance_constraints')->where('company_id', $this->company->id)->value('id'),
            ],
        );

        $this->assertCount(0, $this->user->getAllPermissions());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_app_gets_the_schedule_of_today_before_clocking_in(): void
    {
        $today = $this->send('GET', 'attendance/user-constraint/today')->assertSuccessful()->json('payload');

        $this->assertSame((string) $this->user->id, $today['user_id']);
        $this->assertSame('2027-01-04', $today['date']);
        $this->assertStringContainsString('08:30', json_encode($today['work_rules']));
    }

    public function test_clocks_in_takes_a_break_and_clocks_out(): void
    {
        $this->send('POST', 'attendance/clock-in', ['location' => self::PLACE])->assertSuccessful();
        $this->assertDatabaseHas('attendances', ['user_id' => $this->user->id, 'clock_out_time' => null]);

        $this->send('POST', 'attendance/start-break')->assertSuccessful();
        $this->send('POST', 'attendance/end-break')->assertSuccessful();
        $this->send('POST', 'attendance/track-location', [self::PLACE + ['timestamp' => now()->toDateTimeString()]])->assertSuccessful();

        Carbon::setTestNow(now()->addHours(8));
        $this->send('POST', 'attendance/clock-out', ['location' => self::PLACE])->assertSuccessful();
        $this->assertDatabaseMissing('attendances', ['user_id' => $this->user->id, 'clock_out_time' => null]);
    }

    public function test_asks_for_a_leave_and_cancels_it(): void
    {
        $policy = $this->leavePolicy();

        $this->assertSame($policy, $this->send('GET', 'my/leave-policies')->assertSuccessful()->json('payload.0.leave_policy_id'));
        $this->send('POST', 'leave-requests', [
            'leave_policy_id' => $policy, 'start_date' => '2027-01-11', 'end_date' => '2027-01-12', 'reason' => 'Family',
        ])->assertSuccessful();

        $mine = $this->send('GET', 'leave-requests/my')->assertSuccessful()->json('payload');
        $this->assertCount(1, $mine);

        // No approval steps here, so it is approved at once; put it back to waiting to cancel it.
        DB::table('leave_requests')->where('id', $mine[0]['id'])->update(['status' => 'pending']);
        $this->send('POST', 'leave-requests/'.$mine[0]['id'].'/cancel')->assertSuccessful();
    }

    public function test_asks_for_a_work_task_and_reads_it(): void
    {
        $this->send('POST', 'attendance/clock-in', ['location' => self::PLACE])->assertSuccessful();
        $this->send('POST', 'employee-tasks', [
            'title' => 'Site visit', 'duration_hours' => 1, 'task_date' => '2027-01-05', 'task_time' => '11:00',
            'task_latitude' => 24.7, 'task_longitude' => 46.6, 'current_latitude' => 24.7, 'current_longitude' => 46.6,
        ])->assertSuccessful();

        $tasks = $this->send('GET', 'employee-tasks')->assertSuccessful()->json('payload');
        $this->assertCount(1, $tasks);
        $this->send('GET', 'employee-tasks/'.$tasks[0]['id'])->assertSuccessful();
    }

    /** @return array<string, array{string}> */
    public static function screensOfTheEmployee(): array
    {
        $paths = [
            'users/me', 'users/my-permissions', 'users/my-roles',
            'attendance/status', 'attendance/current-status',
            'attendance/user-constraint/today', 'attendance/constraints/user', 'attendance/user-attendance/status',
            'attendance/out-zone-warning',
            'attendance/user-attendance/history', 'attendance/user-attendance/calendar',
            'my/leave-policies', 'leave-requests/my',
            'employee-tasks', 'employee-tasks/types', 'employee-tasks/items', 'employee-tasks/filters',
            'employee-tasks/pre-conditions', 'employee-tasks/in-form-conditions',
            'projects/notifications/my-tasks', 'projects/notifications/my-inbox', 'projects/notifications/my-inbox-counts',
        ];

        return array_combine($paths, array_map(static fn (string $path) => [$path], $paths));
    }

    #[DataProvider('screensOfTheEmployee')]
    public function test_opens_their_own_screens(string $path): void
    {
        $this->send('GET', $path)->assertSuccessful();
    }

    private function leavePolicy(): string
    {
        $type = (string) Str::uuid();
        $policy = (string) Str::uuid();
        Schema::withoutForeignKeyConstraints(function () use ($type, $policy) {
            DB::table('leave_types')->insert([
                'id' => $type, 'name' => 'Annual', 'is_deduct_from_balance' => 1, 'requires_attachment' => 0,
                'company_id' => $this->company->id,
            ]);
            DB::table('leave_policies')->insert([
                'id' => $policy, 'name' => 'Annual', 'leave_type_id' => $type, 'total_days' => 21, 'company_id' => $this->company->id,
                'day_calculation_type' => 'calendar', 'entitlement_type' => 'upfront', 'allow_exceed_balance' => 0,
            ]);
            DB::table('user_leave_policies')->insert([
                'id' => (string) Str::uuid(), 'user_id' => $this->user->id, 'leave_policy_id' => $policy,
                'company_id' => $this->company->id,
            ]);
        });

        return $policy;
    }

    private function send(string $method, string $path, array $body = []): TestResponse
    {
        return $this->json($method, '/api/v1/'.$path, $body, [
            'Authorization' => 'Bearer '.auth('api')->login($this->user),
            'X-Tenant' => (string) $this->company->id,
            'Lang' => 'en',
        ]);
    }
}

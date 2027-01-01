<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Support\Broadcasting\LiveChannel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Modules\Company\CompanyCore\Models\Company;
use Modules\CompanyUser\Enum\CompanyUserRole;
use Modules\User\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesCompanies;
use Tests\Support\CreatesRecords;
use Tests\TestCase;

/**
 * What an employee gets about a colleague: nothing without a permission, and with one only the part that it is about.
 */
class OtherPeopleTest extends TestCase
{
    use CreatesCompanies;
    use CreatesRecords;
    use DatabaseTransactions;

    private const REFUSAL = 'User does not have the right permissions.';

    private Company $company;

    private User $user;

    private User $colleague;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany();
        $this->user = $this->createEmployee($this->company);
        $this->colleague = $this->createEmployee($this->company);
    }

    /** @return array<string, array{string}> */
    public static function ownLists(): array
    {
        return [
            'alerts' => ['users/info-alert'],
            'attendance' => ['attendance/history'],
            'activity' => ['audits'],
        ];
    }

    #[DataProvider('ownLists')]
    public function test_naming_myself_in_the_body_does_not_open_a_colleague_in_the_address(string $path): void
    {
        [$me, $them] = [(string) $this->user->id, (string) $this->colleague->id];

        $this->assertNotRefused($this->send('GET', "{$path}?user_id={$me}"));
        $this->assertRefused($this->send('GET', "{$path}?user_id={$them}"));
        $this->assertRefused($this->send('GET', "{$path}?user_id={$them}", ['user_id' => $me]));
        $this->assertRefused($this->send('GET', "{$path}?user_id={$me}", ['user_id' => $them]));
    }

    /** @return array<string, array{string, string}> table and address */
    public static function requests(): array
    {
        return ['leave' => ['leave_requests', 'leave-requests'], 'advance' => ['advance_requests', 'advance-requests']];
    }

    #[DataProvider('requests')]
    public function test_my_own_request_opens_without_a_permission(string $table, string $path): void
    {
        $request = fn (User $of) => $this->row($table, ['user_id' => $of->id, 'company_id' => $this->company->id, 'status' => 'pending']);

        $this->assertNotRefused($this->send('GET', "{$path}/".$request($this->user)));
        $this->assertRefused($this->send('GET', "{$path}/".$request($this->colleague)));
    }

    #[DataProvider('requests')]
    public function test_who_may_not_reject_a_request_leaves_no_trace_in_it(string $table, string $path): void
    {
        $id = $this->row($table, ['user_id' => $this->colleague->id, 'company_id' => $this->company->id, 'status' => 'pending', 'rejection_reason' => null]);
        $state = fn () => json_encode(DB::table($table)->where('id', $id)->first());
        $before = $state();

        $answer = $this->send('PATCH', "admin/{$path}/{$id}/reject", ['rejection_reason' => 'X']);

        $this->assertFalse($answer->isSuccessful());
        $this->assertSame($before, $state());
    }

    public function test_the_activity_of_everyone_is_the_log_screens(): void
    {
        $stranger = $this->createEmployee($this->createCompany());
        tenancy()->initialize($this->company);
        foreach ([$this->user, $this->colleague, $stranger] as $one) {
            $this->row('audits', [
                'auditable_type' => User::class, 'auditable_id' => $one->id, 'event' => 'updated', 'user_type' => User::class, 'user_id' => $one->id,
                'created_at' => now(), 'old_values' => '[]', 'new_values' => '{"name":"X"}',
            ]);
        }
        [$me, $them] = [(string) $this->user->id, (string) $this->colleague->id];
        $whose = fn (string $query = '') => array_values(array_unique($this->send('GET', "audits?per_page=100{$query}")->assertSuccessful()->json('payload.*.user.id')));

        $this->hold('USER_PROFILE_CONTACT_VIEW');
        $this->assertSame([$me], $whose());
        $this->assertSame([$them], $whose("&user_id={$them}"));

        $this->hold('LOG_LIST');
        $this->assertEqualsCanonicalizing([$me, $them], $whose());
    }

    public function test_a_picker_gets_names_and_the_screen_of_the_people_gets_the_rest(): void
    {
        DB::table('users')->where('id', $this->colleague->id)->update(['phone' => '+966500001234']);
        $find = fn () => collect($this->send('GET', 'users?per_page=100')->assertSuccessful()->json('payload'))->firstWhere('id', (string) $this->colleague->id);

        $this->hold('PROJECT_MANAGEMENT_CREATE');
        $brief = $find();
        $this->hold('USER_LIST');
        $full = $find();

        $this->assertSame($this->colleague->name, $brief['name']);
        $this->assertSame([null, $this->colleague->email], [$brief['email'], $full['email']]);
        $this->assertSame(array_keys($full), array_keys($brief), 'A form finds the same fields');
    }

    public function test_the_list_of_employees_is_whole_for_their_own_table_only(): void
    {
        $find = fn () => collect($this->send('GET', 'company-users/employees?per_page=100')->assertSuccessful()->json('payload'))->firstWhere('name', $this->colleague->name);

        $this->hold('PROJECT_MANAGEMENT_CREATE');
        $this->assertNull($find()['email']);

        $slug = $this->table(CompanyUserRole::EMPLOYEE);
        $this->grant($this->user, "client-relations.{$slug}.list", "DYNAMIC.{$slug}_LIST");
        $this->assertSame($this->colleague->email, $find()['email']);
    }

    public function test_each_paper_of_a_person_has_its_own_permission(): void
    {
        DB::table('company_users')->where('global_id', $this->colleague->global_company_user_id)->update(['passport' => 'P-1', 'entry_number' => '222']);
        $paper = fn () => DB::table('company_users')->where('global_id', $this->colleague->global_company_user_id)->first(['passport', 'entry_number']);
        $path = 'identity-data/'.$this->colleague->id;
        $this->assertRefused($this->send('GET', "company-users/show-{$path}"));

        $this->hold('PROFILE_PASSPORT_INFO_VIEW');
        $seen = $this->send('GET', "company-users/show-{$path}")->assertSuccessful()->json('payload');
        $this->assertSame(['P-1', null], [$seen['passport'], $seen['entry_number']]);
        $this->assertRefused($this->send('POST', "company-users/{$path}", ['passport' => 'P-2']));

        $this->hold('PROFILE_PASSPORT_INFO_UPDATE');
        $this->assertRefused($this->send('POST', "company-users/{$path}", ['passport' => 'P-2', 'entry_number' => '333']));
        $this->assertEquals((object) ['passport' => 'P-1', 'entry_number' => '222'], $paper());
        $this->send('POST', "company-users/{$path}", ['passport' => 'P-2'])->assertSuccessful();
        $this->assertEquals((object) ['passport' => 'P-2', 'entry_number' => '222'], $paper());
    }

    public function test_live_updates_go_out_on_a_channel_that_asks_who_listens(): void
    {
        config(['broadcasting.open_copies' => false]);
        $channels = LiveChannel::for('company.'.$this->company->id);
        $this->assertSame(['private-company.'.$this->company->id], array_map(fn ($one) => $one->name, $channels));
        $this->assertContainsOnlyInstancesOf(PrivateChannel::class, $channels);

        $stranger = $this->createEmployee($this->createCompany());
        $may = Broadcast::driver()->getChannels()->get('company.{companyId}');
        $this->assertTrue((bool) $may($this->user, (string) $this->company->id));
        $this->assertFalse((bool) $may($stranger, (string) $this->company->id));
    }

    /** @param  array<string, mixed>  $body */
    private function send(string $method, string $path, array $body = []): TestResponse
    {
        return $this->json($method, '/api/v1/'.$path, $body, [
            'Authorization' => 'Bearer '.auth('api')->login($this->user->fresh()),
            'X-Tenant' => (string) $this->company->id,
            'Lang' => 'en',
        ]);
    }

    private function assertRefused(TestResponse $response): void
    {
        $this->assertSame([404, self::REFUSAL], [$response->status(), $response->json('error')]);
    }

    private function assertNotRefused(TestResponse $response): void
    {
        $this->assertStringNotContainsString(self::REFUSAL, (string) $response->getContent());
    }
}

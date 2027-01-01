<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Company\CompanyCore\Models\Company;
use Modules\Project\ProjectManagement\Models\ProjectProcedureSetting;
use Modules\User\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesCompanies;
use Tests\Support\CreatesRecords;
use Tests\TestCase;

/**
 * What somebody may do in one project says nothing about the next one. The user here is in `$mine` with a role that holds
 * everything, and not in `$other`, a project of the same company.
 */
class ProjectBoundariesTest extends TestCase
{
    use CreatesCompanies;
    use CreatesRecords;
    use DatabaseTransactions;

    private const REFUSAL = 'User does not have the right permissions.';

    private Company $company;

    private User $user;

    private string $mine;

    private string $other;

    private string $role;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany();
        $this->user = $this->createEmployee($this->company);
        $this->mine = $this->project();
        $this->other = $this->project();
        $this->role = $this->member($this->mine, array_keys((array) config('projectmanagement.permissions')));
    }

    /** @return array<string, array{string}> */
    public static function lists(): array
    {
        $paths = [
            'projects/attachment-requests', 'projects/attachment-requests/outgoing', 'projects/attachment-requests/charts',
            'projects/attachment-requests/folders/children', 'projects/notifications', 'projects/notifications/map-tasks',
            'projects/notifications/charts', 'projects/order-permits', 'files', 'folders', 'folders/get-all-folders', 'folders/contents',
            'attendance/history', 'attendance/live-tracking',
        ];

        return array_combine($paths, array_map(fn (string $path) => [$path], $paths));
    }

    #[DataProvider('lists')]
    public function test_a_list_opens_for_the_project_of_the_request_only(string $path): void
    {
        $this->assertNotRefused($this->send('GET', "{$path}?project_id={$this->mine}"));

        $this->assertRefused($this->send('GET', $path), 'Without a project it is the list of all of them');
        $this->assertRefused($this->send('GET', "{$path}?project_id={$this->other}"));
        $this->assertRefused($this->send('GET', "{$path}?project_id={$this->other}", ['project_id' => $this->mine]), 'The address and the body disagree');
        $this->assertRefused($this->send('GET', "{$path}?project_id={$this->mine}", ['project_id' => $this->other]), 'The address and the body disagree');
    }

    /** The company's permission on projects, for somebody in no team. */
    #[DataProvider('lists')]
    public function test_the_companys_permission_does_not_open_the_sections_of_the_team(string $path): void
    {
        $this->user = $this->createEmployee($this->company);
        $this->hold('PROJECT_MANAGEMENT_LIST');

        // The work orders of all the projects have a screen of their own in the company
        $path === 'projects/order-permits'
            ? $this->assertNotRefused($this->send('GET', $path))
            : $this->assertRefused($this->send('GET', $path));
        if (! in_array($path, ['projects/order-permits', 'projects/attachment-requests/folders/children'], true)) {
            $this->assertRefused($this->send('GET', "{$path}?project_id={$this->other}"));
        }
    }

    public function test_the_answer_of_a_list_stays_in_the_project(): void
    {
        $ours = [
            $this->row('folders', ['name' => 'F', 'company_id' => $this->company->id, 'project_id' => $this->mine, 'parent_id' => null]),
            $this->row('files', ['name' => 'F', 'company_id' => $this->company->id, 'project_id' => $this->mine, 'folder_id' => null]),
        ];
        foreach ([$this->other, null] as $project) {
            $this->row('folders', ['name' => 'F', 'company_id' => $this->company->id, 'project_id' => $project, 'parent_id' => null]);
            $this->row('files', ['name' => 'F', 'company_id' => $this->company->id, 'project_id' => $project, 'folder_id' => null]);
        }

        $ids = fn (string $path) => $this->send('GET', "{$path}?project_id={$this->mine}&per_page=100")->assertSuccessful()->json('payload.*.id');

        $this->assertSame([$ours[1]], $ids('files'));
        $this->assertSame([$ours[0]], $ids('folders/get-all-folders'));
    }

    public function test_the_attendance_of_a_project_is_of_its_people(): void
    {
        $outside = $this->createEmployee($this->company);
        $day = ['company_id' => $this->company->id, 'clock_in_time' => '2027-01-01 08:00:00', 'start_time' => '2027-01-01 08:00:00'];
        $theirs = $this->row('attendances', ['user_id' => $outside->id] + $day);
        $ours = $this->row('attendances', ['user_id' => $this->user->id] + $day);

        $all = $this->send('GET', "attendance/history?project_id={$this->mine}&start_date=2026-12-31&end_date=2027-01-02")->getContent();
        $one = $this->send('GET', "attendance/history?project_id={$this->mine}&user_id={$outside->id}&start_date=2026-12-31&end_date=2027-01-02")->getContent();

        $this->assertStringContainsString($ours, $all);
        $this->assertStringNotContainsString($theirs, $all.$one);
    }

    public function test_root_folders_of_other_companies_stay_out(): void
    {
        $stranger = $this->createCompany();
        $theirs = $this->row('folders', ['name' => 'F', 'company_id' => $stranger->id, 'project_id' => null, 'parent_id' => null]);

        $answer = $this->send('GET', "projects/attachment-requests/folders/children?project_id={$this->mine}");

        $this->assertNotRefused($answer);
        $this->assertStringNotContainsString($theirs, $answer->getContent());
    }

    public function test_a_role_is_of_the_project_in_the_address(): void
    {
        $theirs = $this->projectRole($this->other, ['PROJECT_SAFETY_VIEW']);
        $state = fn () => json_encode([DB::table('project_roles')->find($theirs), DB::table('project_role_permissions')->where('project_role_id', $theirs)->count()]);
        $before = $state();

        $this->send('PUT', "projects/{$this->mine}/roles/{$theirs}", ['name' => 'X']);
        $this->send('POST', "projects/{$this->mine}/roles/{$theirs}/sync-permissions", ['permissions' => []]);
        $this->send('POST', "projects/{$this->mine}/roles/{$theirs}/assign-permissions", ['permissions' => []]);
        $this->send('DELETE', "projects/{$this->mine}/roles/{$theirs}");

        $this->assertSame($before, $state());
        $this->send('PUT', "projects/{$this->mine}/roles/{$this->role}", ['name' => 'Renamed'])->assertSuccessful();
    }

    public function test_somebody_joins_with_a_role_of_this_project(): void
    {
        $colleague = $this->createEmployee($this->company);
        $add = fn (string $role) => $this->send('POST', 'projects/employees/assign', [
            'project_id' => $this->mine, 'user_ids' => [$colleague->id], 'project_role_id' => $role,
        ]);

        $add($this->projectRole($this->other, []))->assertStatus(422);
        $this->assertDatabaseMissing('project_employees', ['user_id' => $colleague->id]);
    }

    public function test_every_file_that_is_named_is_checked(): void
    {
        $file = fn (?string $project) => $this->row('files', ['name' => 'F', 'company_id' => $this->company->id, 'project_id' => $project, 'folder_id' => null]);
        $folder = fn (?string $project) => $this->row('folders', ['name' => 'F', 'company_id' => $this->company->id, 'project_id' => $project, 'parent_id' => null]);
        [$mine, $theirs, $myFolder, $theirFolder] = [$file($this->mine), $file($this->other), $folder($this->mine), $folder($this->other)];

        $this->assertRefused($this->send('POST', 'files/download', ['file_ids' => [$mine], 'ids' => [$theirs]]));
        $this->assertRefused($this->send('POST', 'files/download', ['file_ids' => [$mine, $theirs]]));
        $this->assertRefused($this->send('POST', 'files/cut', ['file_ids' => [$mine], 'folder_id' => $theirFolder]));
        $this->assertRefused($this->send('POST', 'files/cut', ['file_ids' => [$theirs], 'folder_id' => $myFolder]));
        $this->assertRefused($this->send('POST', 'folders', ['name' => 'N', 'project_id' => $this->mine, 'parent_id' => $theirFolder]));
        $this->assertRefused($this->send('POST', 'files', ['name' => 'N', 'project_id' => $this->mine, 'folder_id' => $theirFolder]));
        $this->assertDatabaseHas('files', ['id' => $mine, 'folder_id' => null]);

        $this->assertNotRefused($this->send('POST', 'files/cut', ['file_ids' => [$mine], 'folder_id' => $myFolder]));
    }

    public function test_the_steps_of_another_project_keep_their_order(): void
    {
        $procedure = function (string $project, int $order) {
            $id = $this->row('procedure_settings', [
                'name' => 'P', 'type' => ProjectProcedureSetting::PROCEDURE_TYPE, 'execute_type' => 'all',
                'company_id' => $this->company->id, 'sort_order' => $order, 'parent_id' => null,
            ]);
            $this->row('project_procedure_settings', ['company_id' => $this->company->id, 'project_id' => $project, 'procedure_setting_id' => $id]);

            return $id;
        };
        [$first, $second] = [$procedure($this->mine, 1), $procedure($this->mine, 2)];
        $theirs = $procedure($this->other, 7);

        $this->assertRefused($this->send('POST', 'procedure-settings/reorder', ['ids' => [$first], 'ordered_ids' => [$theirs]]));
        $this->send('POST', 'procedure-settings/reorder', ['ids' => [$second, $first]])->assertSuccessful();

        $order = fn (string $id) => (int) DB::table('procedure_settings')->where('id', $id)->value('sort_order');
        $this->assertSame([2, 1, 7], [$order($first), $order($second), $order($theirs)]);
    }

    public function test_the_report_of_a_project_is_about_its_people(): void
    {
        $outside = $this->createEmployee($this->company);
        $ask = fn (array $fields) => $this->send('POST', 'reports/employees-report', ['user_ids' => [$outside->id]] + $fields);

        $this->assertRefused($ask([]));
        $this->assertRefused($ask(['project_id' => $this->other]));
        $ask(['project_id' => $this->mine])->assertStatus(422)->assertJsonValidationErrors('user_ids.0');
    }

    /** @return array<string, array{string, string, string}> method, address, project permission */
    public static function buttonsOfAMember(): array
    {
        return [
            'delete a work order' => ['DELETE', 'projects/{mine}/order-permits/999999999', 'PROJECT_WORK_ORDER_DELETE'],
            'add a maintenance notification' => ['POST', 'projects/notifications?project_id={mine}', 'PROJECT_NOTIFICATION_CREATE'],
            'delete a maintenance notification' => ['DELETE', 'projects/notifications/{notification}', 'PROJECT_NOTIFICATION_DELETE'],
        ];
    }

    #[DataProvider('buttonsOfAMember')]
    public function test_the_role_in_the_project_is_enough_for_its_buttons(string $method, string $path, string $key): void
    {
        $path = str_replace(['{mine}', '{notification}'], [$this->mine, $this->notification($this->mine)], $path);
        $this->user = $this->createEmployee($this->company);
        $this->member($this->mine, [$key]);
        $this->assertNotRefused($this->send($method, $path));

        $this->user = $this->createEmployee($this->company);
        $this->member($this->mine, ['PROJECT_SAFETY_VIEW']);
        $this->assertRefused($this->send($method, $path));
    }

    /** The technician does these from the mobile app, like the other steps of a notification. */
    public function test_who_works_on_a_notification_passes_it_on(): void
    {
        $technician = $this->createEmployee($this->company);
        $stranger = $this->createEmployee($this->company);
        $notification = $this->notification($this->mine);
        DB::table('project_notifications')->where('id', $notification)->update(['assigned_user_ids' => json_encode([(string) $technician->id])]);

        foreach (['reassign', 'site-status-updates/'.Str::uuid().'/copy'] as $step) {
            $this->user = $technician;
            $this->assertNotRefused($this->send('POST', "projects/notifications/{$notification}/{$step}"));
            $this->user = $stranger;
            $this->assertRefused($this->send('POST', "projects/notifications/{$notification}/{$step}"));
        }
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

    private function assertRefused(TestResponse $response, string $why = ''): void
    {
        $this->assertSame([404, self::REFUSAL], [$response->status(), $response->json('error')], $why);
    }

    private function assertNotRefused(TestResponse $response): void
    {
        $this->assertStringNotContainsString(self::REFUSAL, (string) $response->getContent());
    }
}

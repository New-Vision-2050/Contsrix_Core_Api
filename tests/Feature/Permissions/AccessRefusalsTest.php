<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Modules\Company\CompanyCore\Models\Company;
use Modules\RoleAndPermission\Access\AccessRefusals;
use Modules\RoleAndPermission\Access\ApiAccess;
use Modules\User\Models\User;
use RuntimeException;
use Tests\Support\CreatesCompanies;
use Tests\Support\CreatesRecords;
use Tests\TestCase;

/**
 * A check that is off stops nobody, and says who it would have stopped.
 */
class AccessRefusalsTest extends TestCase
{
    use CreatesCompanies;
    use CreatesRecords;
    use DatabaseTransactions;

    private const REFUSAL = 'User does not have the right permissions.';

    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('api_access_refusals')->delete();
        $this->company = $this->createCompany();
        $this->user = $this->createEmployee($this->company);
    }

    public function test_a_check_that_is_off_lets_everyone_in_and_writes_down_who_it_would_refuse(): void
    {
        config(['api_access.enforced' => false, 'company_records.enforced' => false]);
        $theirs = $this->createEmployee($this->createCompany());

        $this->send('companies/widget');
        $this->send('companies/widget');
        $this->send('companies/widget', 'Dart/3.2 (dart:io)');
        $this->send("projects/{$this->project($this->createCompany())}/order-permits");

        $this->assertSame([
            ['GET companies/widget', 'rule', 0, 'Dart', 1],
            ['GET companies/widget', 'rule', 0, 'Mozilla', 2],
        ], $this->lines('companies/widget'));
        $this->assertContains('company', array_column($this->lines('order-permits'), 1));
        $this->assertSame([(string) $this->user->id], DB::table('api_access_refusals')->distinct()->pluck('user_id')->all());
        $this->assertNotSame((string) $theirs->id, (string) $this->user->id);
    }

    public function test_it_writes_nothing_about_who_may(): void
    {
        config(['api_access.enforced' => false, 'company_records.enforced' => false]);
        $this->send('countries');
        $this->send('users/me');

        $this->assertSame(0, DB::table('api_access_refusals')->count());
    }

    public function test_a_refusal_is_written_down_too(): void
    {
        $this->send('companies/widget')->assertNotFound();

        $this->assertSame([['GET companies/widget', 'rule', 1, 'Mozilla', 1]], $this->lines('companies/widget'));
    }

    public function test_a_check_that_is_off_changes_neither_the_request_nor_the_answer(): void
    {
        config(['api_access.enforced' => false]);
        $project = $this->project();
        $this->member($project, ['PROJECT_NOTIFICATION_VIEW']);
        $this->send("projects/notifications?project_id={$project}")->assertOk();
        $this->assertNull(ApiAccess::projectsOfAnswer(), 'The answer is not limited while the rules are off.');
        $this->assertSame([], $this->lines('projects/notifications'));

        $request = Request::create('/api/v1/countries', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"company_id":"a"}');
        $request->setRouteResolver(fn () => Route::getRoutes()->getRoutes()[0]);
        app(AccessRefusals::class)->watch($request, AccessRefusals::RULE, function (Request $copy): bool {
            $copy->merge(['company_id' => 'b']);
            $copy->attributes->set('limit', true);

            return true;
        });
        $this->assertSame('a', $request->input('company_id'));
        $this->assertNull($request->attributes->get('limit'));
    }

    public function test_an_error_in_a_check_that_is_off_stops_nobody(): void
    {
        config(['api_access.enforced' => false]);
        $this->mock(ApiAccess::class)->shouldReceive('allows')->andThrow(new RuntimeException('broken'));

        $this->assertNotSame('broken', $this->send('companies/widget')->json('error'));
        $this->assertSame([], $this->lines('companies/widget'));
    }

    public function test_it_can_be_switched_off(): void
    {
        config(['api_access.enforced' => false, 'api_access.watch' => false]);
        $this->send('companies/widget');

        $this->assertSame([], $this->lines('companies/widget'));
    }

    public function test_the_command_counts_and_seals_the_addresses(): void
    {
        config(['api_access.enforced' => false]);
        $this->send('companies/widget');
        $keys = sodium_crypto_box_keypair();

        Artisan::call('permissions:refusals', ['--seal' => base64_encode(sodium_crypto_box_publickey($keys))]);
        $output = Artisan::output();

        $this->assertStringContainsString('1 people in 1 companies would be refused, on 1 addresses', $output);
        $this->assertStringNotContainsString('companies/widget', $output);
        preg_match('/sealed: (\S+)/', $output, $found);
        $rows = json_decode((string) gzdecode((string) sodium_crypto_box_seal_open((string) base64_decode($found[1]), $keys)), true);
        $this->assertSame('GET companies/widget', $rows[0][0]);

        $this->artisan('permissions:refusals', ['--seal' => 'x'])->assertFailed();
        $this->artisan('permissions:refusals')->assertSuccessful();
    }

    public function test_no_answer_gets_shorter_while_both_checks_are_off(): void
    {
        $other = $this->createCompany();
        $stranger = $this->createEmployee($other);
        $this->row('stakeholders', ['company_id' => (string) $other->id]);
        $this->row('users_can_access_management_hierarchies', ['user_id' => (string) $stranger->id]);
        $this->row('projects_districts', ['project_id' => $this->project($other)]);
        $this->row('audits', ['user_id' => (string) $stranger->id]);
        $this->hold('PROJECT_MANAGEMENT_LIST');

        foreach (['stakeholders', 'management_hierarchies/user-access', 'projects-districts', 'users'] as $list) {
            config(['api_access.enforced' => false, 'company_records.enforced' => false]);
            $off = $this->send($list)->assertOk()->json('payload');
            config(['api_access.enforced' => true, 'company_records.enforced' => true]);
            $on = $this->send($list)->json('payload') ?? [];

            $this->assertGreaterThan(strlen((string) json_encode($on)), strlen((string) json_encode($off)), $list);
        }
        $this->assertContains('short', array_column($this->lines('users'), 1), 'Whoever would get a shorter answer is written down.');
    }

    public function test_a_permission_that_was_enough_before_is_enough_while_the_rules_are_off(): void
    {
        config(['api_access.enforced' => false, 'company_records.enforced' => false]);
        $this->hold('ORGANIZATION_JOB_TYPE_VIEW');
        $this->send('job_types/export')->assertOk();
        $this->assertSame([['GET job_types/export', 'rule', 0, 'Mozilla', 1]], $this->lines('job_types/export'));

        config(['api_access.enforced' => true]);
        $this->send('job_types/export')->assertNotFound();

        config(['api_access.enforced' => false]);
        $this->user = $this->createEmployee($this->company);
        $this->send('job_types/export')->assertNotFound();
    }

    public function test_a_permission_about_all_companies_counts_everywhere_while_the_company_check_is_off(): void
    {
        $this->hold('COMPANY_LIST');
        $this->assertSame(self::REFUSAL, $this->send('companies/brokers')->json('error'));

        config(['api_access.enforced' => false, 'company_records.enforced' => false]);
        $this->send('companies/brokers')->assertOk();
        $this->assertSame(1, DB::table('api_access_refusals')->where(['route' => 'GET companies/brokers', 'kind' => 'rule', 'blocked' => 0])->count());

        // Nor does it open what was closed: these didn't show the companies before
        $this->user = $this->createEmployee($this->company);
        $this->hold('COMPANY_VIEW');
        $this->hold('CLIENT_REQUEST_VIEW');
        $this->hold('USER_UPDATE');
        $this->send('companies')->assertNotFound();
        $this->send('companies/brokers')->assertNotFound();
    }

    /** @return list<array{string, string, int, string, int}> */
    private function lines(string $address): array
    {
        return DB::table('api_access_refusals')->where('route', 'like', "%{$address}")->orderBy('route')->orderBy('program')->get()
            ->map(fn (object $line) => [$line->route, $line->kind, (int) $line->blocked, $line->program, (int) $line->hits])->all();
    }

    private function send(string $path, string $program = 'Mozilla/5.0 (Windows NT 10.0)'): TestResponse
    {
        return $this->getJson('/api/v1/'.$path, [
            'Authorization' => 'Bearer '.auth('api')->login($this->user->fresh()),
            'X-Tenant' => (string) $this->company->id, 'User-Agent' => $program,
        ]);
    }
}

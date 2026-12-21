<?php

namespace Tests\Feature;

use App\Models\SlowQuery;
use App\Models\SlowRequest;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PerformanceMonitorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default'                => 'perf_test',
            'database.connections.perf_test'  => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'performance.slow_request_ms'     => 50,
            'performance.slow_query_ms'       => 0,
            'performance.max_queries'         => 1000,
            'api_request_log.enabled'         => false,
            'performance.sample_percent'      => 0,
            'performance.report_token'        => '',
        ]);
        DB::purge('perf_test');

        $migration = require database_path('migrations/2026_12_20_000000_create_performance_log_tables.php');
        $migration->up();
        (require database_path('migrations/2026_12_21_180000_add_sampled_to_slow_requests.php'))->up();
        Schema::create('things', fn (Blueprint $t) => $t->id());

        Route::get('api/v1/perf-test/{id}', function () {
            for ($i = 0; $i < 5; $i++) {
                DB::table('things')->where('id', $i)->first();
            }
            usleep(80_000);

            return response()->json(['ok' => true]);
        });

        Route::get('api/v1/perf-fast', fn () => response()->json(['ok' => true]));
    }

    public function test_cors_exposes_server_timing_and_caches_preflight(): void
    {
        $origin = ['Origin' => 'https://vd.constrix-nv.com'];

        $preflight = $this->call('OPTIONS', 'api/v1/perf-fast', [], [], [], [
            'HTTP_ORIGIN' => $origin['Origin'],
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization,x-domain',
        ]);
        $this->assertSame('7200', $preflight->headers->get('Access-Control-Max-Age'));

        $response = $this->getJson('api/v1/perf-fast', $origin);
        $response->assertOk();
        $this->assertSame('Server-Timing', $response->headers->get('Access-Control-Expose-Headers'));
        $this->assertSame('*', $response->headers->get('Timing-Allow-Origin'));
    }

    public function test_slow_request_is_stored_with_route_pattern_and_query_stats(): void
    {
        $response = $this->getJson('api/v1/perf-test/42', ['X-Tenant' => 'company-1']);

        $response->assertOk();
        $this->assertStringContainsString('db;dur=', $response->headers->get('Server-Timing'));

        $row = SlowRequest::query()->sole();
        $this->assertSame('GET', $row->method);
        $this->assertSame('api/v1/perf-test/{id}', $row->route);
        $this->assertSame('api/v1/perf-test/42', $row->path);
        $this->assertSame('company-1', $row->company_id);
        $this->assertGreaterThanOrEqual(80, $row->duration_ms);
        $this->assertSame(5, (int) $row->query_count);
        $this->assertSame(5, (int) $row->top_repeated_count);
        $this->assertStringContainsString('"things"', $row->top_repeated_sql);

        // slow_query_ms = 0 so every query of the request is a "slow query";
        // the recorder's own inserts must not be recorded.
        $this->assertSame(5, SlowQuery::query()->count());
        $this->assertSame('api/v1/perf-test/{id}', SlowQuery::query()->first()->route);
    }

    public function test_fast_request_is_not_stored(): void
    {
        config(['performance.slow_query_ms' => 10_000]);

        $this->getJson('api/v1/perf-fast')->assertOk();

        $this->assertSame(0, SlowRequest::query()->count());
        $this->assertSame(0, SlowQuery::query()->count());
    }

    public function test_perf_top_ranks_endpoints(): void
    {
        $this->getJson('api/v1/perf-test/1')->assertOk();
        $this->getJson('api/v1/perf-test/2')->assertOk();

        $this->artisan('perf:top')
            ->expectsOutputToContain('GET api/v1/perf-test/{id}')
            ->assertSuccessful();

        $this->artisan('perf:top --queries')->assertSuccessful();
    }

    public function test_sampled_fast_requests_are_stored_and_reported_separately(): void
    {
        config(['performance.sample_percent' => 100, 'performance.slow_query_ms' => 10_000]);

        $this->getJson('api/v1/perf-fast')->assertOk();
        $this->getJson('api/v1/perf-fast')->assertOk();

        $this->assertSame(2, SlowRequest::query()->where('sampled', true)->count());

        // perf:top lists only requests that crossed a threshold.
        $this->artisan('perf:top')->expectsOutputToContain('No slow requests')->assertSuccessful();
    }

    public function test_report_needs_the_configured_token(): void
    {
        $this->getJson('perf/report')->assertNotFound();

        config(['performance.report_token' => 'secret-token']);
        $this->getJson('perf/report')->assertForbidden();
        $this->getJson('perf/report', ['X-Perf-Token' => 'wrong'])->assertForbidden();
    }

    public function test_report_returns_sampled_and_slow_endpoints(): void
    {
        config(['performance.sample_percent' => 100, 'performance.report_token' => 'secret-token']);

        $this->getJson('api/v1/perf-test/1')->assertOk();
        $this->getJson('api/v1/perf-fast')->assertOk();
        config(['performance.sample_percent' => 0]);

        $response = $this->getJson('perf/report?hours=1&route=perf-', ['X-Perf-Token' => 'secret-token'])->assertOk();

        $this->assertSame(['GET api/v1/perf-fast'], array_column($response->json('sampled_endpoints'), 'endpoint'));
        $this->assertSame(1, $response->json('sampled_endpoints.0.samples'));
        $this->assertSame('api/v1/perf-test/{id}', $response->json('slow_endpoints.0.route'));
        $this->assertNotEmpty($response->json('slow_queries'));
    }
}

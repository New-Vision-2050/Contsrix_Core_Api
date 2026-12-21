<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Setting\Models\IdentifierSetting;
use Modules\Setting\Models\LoginWay;
use Modules\Setting\Models\LoginWayStep;
use Modules\Shared\AcademicSpecialization\Repositories\AcademicSpecializationRepository;
use Tests\TestCase;

/**
 * Queries from `perf:top --queries` that scanned whole tables on production.
 */
class SlowQueryFixesTest extends TestCase
{
    public function test_uuid_models_bind_eager_load_keys_as_strings(): void
    {
        $setting = new IdentifierSetting();
        $setting->setRawAttributes(['id' => '274156ab-0000-4000-8000-000000000000'], true);
        $setting->exists = true;

        DB::enableQueryLog();
        (new Collection([$setting]))->load('translations');
        $query = DB::getQueryLog()[0];
        DB::disableQueryLog();

        // Before: "translatable_id in (274156)", which MySQL can't look up by index.
        $this->assertStringNotContainsString('274156)', $query['query']);
        $this->assertContains('274156ab-0000-4000-8000-000000000000', $query['bindings']);

        foreach ([IdentifierSetting::class, LoginWay::class, LoginWayStep::class] as $model) {
            $this->assertSame('string', (new $model())->getKeyType(), $model);
        }
    }

    public function test_academic_specializations_sort_uses_the_translations_index(): void
    {
        DB::enableQueryLog();
        app(AcademicSpecializationRepository::class)->paginated();
        $list = collect(DB::getQueryLog())->first(fn ($q) => str_contains($q['query'], 'CASE WHEN EXISTS'));
        DB::disableQueryLog();

        $this->assertNotNull($list);
        $this->assertStringContainsString('translations.translatable_type = ?', $list['query']);
        $this->assertContains('Modules\\Shared\\AcademicSpecialization\\Models\\AcademicSpecialization', $list['bindings']);
    }

    public function test_polled_inbox_counters_are_not_logged(): void
    {
        $middleware = app(\App\Http\Middleware\LogApiRequestMiddleware::class);
        $shouldLog = fn (string $path) => (fn () => $this->shouldLog(\Illuminate\Http\Request::create($path)))->call($middleware);

        $this->assertFalse($shouldLog('/api/v1/admin/employee-tasks/inbox-counts'));
        $this->assertFalse($shouldLog('/api/v1/admin/leave-requests/inbox-counts'));
        $this->assertFalse($shouldLog('/api/v1/projects/notifications/my-inbox-counts'));
        $this->assertFalse($shouldLog('/telescope/requests'));
        $this->assertTrue($shouldLog('/api/v1/users'));
        $this->assertTrue($shouldLog('/api/v1/admin/employee-tasks'));
    }

    public function test_health_check_does_not_write_a_session(): void
    {
        config(['session.driver' => 'database']);
        $before = DB::table('sessions')->count();

        $this->get('/health')->assertOk()->assertJsonPath('status', 'ok');

        $this->assertSame($before, DB::table('sessions')->count());
    }
}

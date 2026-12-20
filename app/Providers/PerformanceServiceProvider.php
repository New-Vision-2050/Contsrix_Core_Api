<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Performance\PerformanceRecorder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class PerformanceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // scoped = new instance per Octane request and per queued job.
        $this->app->scoped(PerformanceRecorder::class);
    }

    public function boot(): void
    {
        if (! config('performance.enabled', true)) {
            return;
        }

        // app() (not $this->app): under Octane it returns the per-request sandbox,
        // which is where the middleware resolves the recorder too.
        DB::listen(function (QueryExecuted $event): void {
            app(PerformanceRecorder::class)->recordQuery($event);
        });

        // Queued jobs: same thresholds, route = "job:<JobName>".
        // If the job runs inside a request (sync queue) the request owns the timing.
        $ownsJob = false;

        Event::listen(JobProcessing::class, function () use (&$ownsJob): void {
            $ownsJob = app(PerformanceRecorder::class)->start();
        });

        $finishJob = function (JobProcessed|JobExceptionOccurred $event) use (&$ownsJob): void {
            if (! $ownsJob) {
                return;
            }

            $ownsJob  = false;
            $recorder = app(PerformanceRecorder::class);

            $recorder->finish([
                'method'     => 'JOB',
                'route'      => 'job:' . $event->job->resolveName(),
                'path'       => null,
                'status'     => $event instanceof JobExceptionOccurred ? 500 : 200,
                'company_id' => null,
                'user_id'    => null,
            ]);
            $recorder->persist();
        };

        Event::listen(JobProcessed::class, $finishJob);
        Event::listen(JobExceptionOccurred::class, $finishJob);
    }
}

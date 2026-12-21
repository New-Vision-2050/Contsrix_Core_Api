<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * Written by App\Support\Performance\PerformanceRecorder; read by `php artisan perf:top`.
 */
class SlowRequest extends Model
{
    use MassPrunable;

    public const UPDATED_AT = null;

    protected $table = 'slow_requests';

    protected $fillable = ['method', 'route', 'path', 'response_status', 'duration_ms', 'db_ms', 'query_count', 'top_repeated_sql', 'top_repeated_count', 'top_repeated_ms', 'company_id', 'user_id', 'sampled', 'created_at'];

    protected $casts = ['sampled' => 'boolean'];

    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subDays((int) config('performance.retention_days', 14)));
    }
}

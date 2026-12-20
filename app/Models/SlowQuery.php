<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * Written by App\Support\Performance\PerformanceRecorder; read by `php artisan perf:top`.
 */
class SlowQuery extends Model
{
    use MassPrunable;

    public const UPDATED_AT = null;

    protected $table = 'slow_queries';

    protected $fillable = ['route', 'sql_hash', 'sql', 'duration_ms', 'connection', 'company_id', 'created_at'];

    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subDays((int) config('performance.retention_days', 14)));
    }
}

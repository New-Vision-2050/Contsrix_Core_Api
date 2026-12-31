<?php

declare(strict_types=1);

namespace Modules\Assistant\Models;

use BasePackage\Shared\Traits\UuidTrait;
use Illuminate\Database\Eloquent\Model;
use Modules\Assistant\Enums\ToolOutcome;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

class Event extends Model
{
    use BelongsToTenant;
    use UuidTrait;

    protected $table = 'assistant_events';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    public const UPDATED_AT = null;

    protected $casts = [
        'arguments' => 'array',
        'outcome' => ToolOutcome::class,
    ];
}

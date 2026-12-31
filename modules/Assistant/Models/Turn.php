<?php

declare(strict_types=1);

namespace Modules\Assistant\Models;

use BasePackage\Shared\Traits\UuidTrait;
use Illuminate\Database\Eloquent\Model;
use Modules\Assistant\Enums\TurnStatus;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

class Turn extends Model
{
    use BelongsToTenant;
    use UuidTrait;

    protected $table = 'assistant_turns';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $hidden = ['token_hash'];

    protected $casts = [
        'status' => TurnStatus::class,
        'expires_at' => 'datetime',
    ];
}

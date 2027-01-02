<?php

declare(strict_types=1);

namespace Modules\Assistant\Models;

use BasePackage\Shared\Traits\UuidTrait;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Modules\Assistant\Enums\ActionStatus;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/** A change the assistant proposed. Nothing happens before its user confirms it. */
class Action extends Model
{
    use BelongsToTenant;
    use UuidTrait;

    protected $table = 'assistant_actions';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = [
        'status' => ActionStatus::class,
        'arguments' => 'array',
        'card' => 'array',
        'expires_at' => 'datetime',
    ];

    public function currentStatus(): ActionStatus
    {
        return $this->status === ActionStatus::PENDING && $this->expires_at->isPast()
            ? ActionStatus::EXPIRED
            : $this->status;
    }

    /** @return array<string, mixed> the card in the chat */
    public function present(): array
    {
        return [
            'id' => $this->id,
            'status' => $this->currentStatus()->value,
            ...Arr::except($this->card, 'asked'),
            'message' => $this->message,
        ];
    }
}

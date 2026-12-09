<?php

declare(strict_types=1);

namespace Modules\Forum\Models;

use App\Traits\CustomBelongsToTenant;
use BasePackage\Shared\Traits\UuidTrait;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ForumPoll extends Model
{
    use CustomBelongsToTenant;
    use UuidTrait;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'company_id',
        'message_id',
        'closes_at',
    ];

    protected $casts = [
        'id' => 'string',
        'closes_at' => 'datetime',
    ];

    public function message(): BelongsTo
    {
        return $this->belongsTo(ForumMessage::class, 'message_id');
    }

    public function options(): HasMany
    {
        return $this->hasMany(ForumPollOption::class, 'poll_id')->orderBy('position');
    }

    public function votes(): HasMany
    {
        return $this->hasMany(ForumPollVote::class, 'poll_id');
    }
}

<?php

declare(strict_types=1);

namespace Modules\Forum\Models;

use App\Traits\CustomBelongsToTenant;
use BasePackage\Shared\Traits\UuidTrait;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Forum\Enums\ForumMessageType;
use Modules\User\Models\User;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class ForumMessage extends Model implements HasMedia
{
    use CustomBelongsToTenant;
    use InteractsWithMedia;
    use UuidTrait;

    public const ATTACHMENT_COLLECTION = 'attachments';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'company_id',
        'group_id',
        'sender_id',
        'reply_to_id',
        'type',
        'body',
        'forwarded_from_name',
        'forwarded_from_group',
        'mentions',
        'duration_seconds',
        'edited_at',
        'deleted_at',
    ];

    protected $casts = [
        'id' => 'string',
        'type' => ForumMessageType::class,
        'mentions' => 'array',
        'duration_seconds' => 'integer',
        'edited_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    public function group(): BelongsTo
    {
        return $this->belongsTo(ForumGroup::class, 'group_id');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    public function replyTo(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reply_to_id');
    }

    public function reactions(): HasMany
    {
        return $this->hasMany(ForumMessageReaction::class, 'message_id');
    }
}

<?php

declare(strict_types=1);

namespace Modules\Forum\Models;

use App\Traits\CustomBelongsToTenant;
use BasePackage\Shared\Traits\UuidTrait;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\User\Models\User;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class ForumAnnouncement extends Model implements HasMedia
{
    use CustomBelongsToTenant;
    use InteractsWithMedia;
    use UuidTrait;

    public const ATTACHMENT_COLLECTION = 'attachments';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'company_id',
        'forum_id',
        'title',
        'body',
        'status',
        'notify',
        'requires_ack',
        'ack_user_ids',
        'scheduled_for',
        'dispatched_at',
        'cancelled_at',
        'created_by',
    ];

    protected $attributes = [
        'status' => 'published',
        'notify' => true,
    ];

    protected $casts = [
        'id' => 'string',
        'notify' => 'boolean',
        'requires_ack' => 'boolean',
        'ack_user_ids' => 'array',
        'scheduled_for' => 'datetime',
        'dispatched_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function forum(): BelongsTo
    {
        return $this->belongsTo(Forum::class, 'forum_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reads(): HasMany
    {
        return $this->hasMany(ForumAnnouncementRead::class, 'announcement_id');
    }

    public function replies(): HasMany
    {
        return $this->hasMany(ForumAnnouncementReply::class, 'announcement_id');
    }

    public function reactions(): HasMany
    {
        return $this->hasMany(ForumAnnouncementReaction::class, 'announcement_id');
    }
}

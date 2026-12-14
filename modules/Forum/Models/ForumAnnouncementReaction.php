<?php

declare(strict_types=1);

namespace Modules\Forum\Models;

use BasePackage\Shared\Traits\UuidTrait;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ForumAnnouncementReaction extends Model
{
    use UuidTrait;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'announcement_id',
        'user_id',
        'emoji',
    ];

    public function announcement(): BelongsTo
    {
        return $this->belongsTo(ForumAnnouncement::class, 'announcement_id');
    }
}

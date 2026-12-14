<?php

declare(strict_types=1);

namespace Modules\Forum\Models;

use App\Traits\CustomBelongsToTenant;
use BasePackage\Shared\Traits\UuidTrait;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\User\Models\User;

class ForumAnnouncementReply extends Model
{
    use CustomBelongsToTenant;
    use UuidTrait;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'company_id',
        'announcement_id',
        'user_id',
        'body',
    ];

    protected $casts = [
        'id' => 'string',
    ];

    public function announcement(): BelongsTo
    {
        return $this->belongsTo(ForumAnnouncement::class, 'announcement_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}

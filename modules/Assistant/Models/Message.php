<?php

declare(strict_types=1);

namespace Modules\Assistant\Models;

use BasePackage\Shared\Traits\UuidTrait;
use Illuminate\Database\Eloquent\Model;

class Message extends Model
{
    use UuidTrait;

    protected $table = 'assistant_messages';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];
}

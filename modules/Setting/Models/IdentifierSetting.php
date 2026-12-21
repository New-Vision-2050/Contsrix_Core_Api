<?php

declare(strict_types=1);

namespace Modules\Setting\Models;

use BasePackage\Shared\Traits\HasTranslations;
use BasePackage\Shared\Traits\UuidTrait;
use Illuminate\Database\Eloquent\Model;
use BasePackage\Shared\Traits\BaseFilterable;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

// use BasePackage\Shared\Traits\HasTranslations;

class IdentifierSetting extends Model
{
    use UuidTrait;
    use BaseFilterable;
    use HasTranslations;
    use BelongsToTenant;


    // use SoftDeletes;

    public array $translatable = ["name"];

    public $incrementing = false;

    // UUID keys: without this, eager loads bind ids as integers (whereIntegerInRaw)
    // and MySQL scans the whole translations table instead of using its index.
    protected $keyType = 'string';


    protected $fillable = [
        "status",
        "company_id"
    ];

    protected $casts = [
        'id' => 'string',
        "key" => "string"
    ];
}

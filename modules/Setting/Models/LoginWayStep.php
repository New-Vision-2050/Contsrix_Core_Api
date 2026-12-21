<?php

declare(strict_types=1);

namespace Modules\Setting\Models;

use App\Casts\UuidCast;
use BasePackage\Shared\Traits\UuidTrait;
use Illuminate\Database\Eloquent\Model;
use BasePackage\Shared\Traits\BaseFilterable;
use Illuminate\Support\Facades\DB;
use phpseclib3\Common\Functions\Strings;
use Stancl\Tenancy\Database\Concerns\BelongsToPrimaryModel;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

// use BasePackage\Shared\Traits\HasTranslations;

class LoginWayStep extends Model
{
    use UuidTrait;
    use BaseFilterable;
    use BelongsToPrimaryModel;



    // use HasTranslations;
    // use SoftDeletes;

    protected $table = "login_way_steps";

    public array $translatable = [];

    public $incrementing = false;

    // UUID keys: without this, eager loads bind ids as integers (whereIntegerInRaw)
    // and MySQL scans the whole translations table instead of using its index.
    protected $keyType = 'string';


    protected $fillable = [
        'driver_id',
        'login_way_id',
        "login_option",
        "login_option_alternatives",
        "order",
        "drivers",
    ];

    protected $casts = [
        'id' => "string",
        'login_way_id' => "string",
        "drivers" => "array",
        "login_option_alternatives" => "array",
    ];


    public function loginWay()
    {
        return $this->belongsTo(LoginWay::class, 'login_way_id');

    }


    public function getRelationshipToPrimaryModel(): string
    {
        return "loginWay";
    }
}

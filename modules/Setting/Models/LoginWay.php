<?php

declare(strict_types=1);

namespace Modules\Setting\Models;

use App\Casts\UuidCast;
use BasePackage\Shared\Traits\BaseFilterable;
use BasePackage\Shared\Traits\UuidTrait;
use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

class LoginWay extends Model
{
    use UuidTrait;
    use BaseFilterable;
    use BelongsToTenant;


    public $incrementing = false;

    // UUID keys: without this, eager loads bind ids as integers (whereIntegerInRaw)
    // and MySQL scans the whole translations table instead of using its index.
    protected $keyType = 'string';

    public $with = ['loginWaySteps'];

    protected $table = 'login_ways';
    protected $fillable = [
        "name",
        "default",
        "company_id"
    ];
    protected $casts = [
        'id' => "string",
    ];

    public function loginWaySteps()
    {
        return $this->hasMany(LoginWayStep::class, 'login_way_id', 'id')->orderBy("order", "ASC");
    }

    public function delete()
    {
        try {

            $this->loginWaySteps()->delete();
            return parent::delete();
        } catch (\Exception $e) {
            throw new \Exception(__("validation.delete-not-successful"), 500);
        }

    }
}

<?php

declare(strict_types=1);

namespace Modules\Assistant\Models;

use BasePackage\Shared\Traits\UuidTrait;
use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * Files that came with a message, and what was read in them. Both are personal data. The files are deleted as
 * soon as they are read. What was read is encrypted, and deleted when it is saved or a day old.
 */
class Import extends Model
{
    use BelongsToTenant;
    use UuidTrait;

    protected $table = 'assistant_imports';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = [
        // list<array{id: string, name: string, kind: string}>
        'files' => 'array',
        // array{people?: list<array>, notes?: list<string>, tables?: list<array>}
        'content' => 'encrypted:array',
    ];
}

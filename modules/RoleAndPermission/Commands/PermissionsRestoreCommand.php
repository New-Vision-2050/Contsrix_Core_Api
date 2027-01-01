<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Commands;

use Illuminate\Console\Command;
use Modules\RoleAndPermission\Services\PermissionRollout;

class PermissionsRestoreCommand extends Command
{
    protected $signature = 'permissions:restore {names* : Full names of removed permissions}';

    protected $description = 'Put removed permissions back with the roles, packages and users that held them';

    public function handle(PermissionRollout $rollout): int
    {
        $names = (array) $this->argument('names');
        $back = $rollout->restore($names);
        $this->info('Put back: '.count($back));
        foreach (array_diff($names, $back) as $name) {
            $this->warn("Not among the removed permissions: {$name}");
        }

        return count($back) === count($names) ? self::SUCCESS : self::FAILURE;
    }
}

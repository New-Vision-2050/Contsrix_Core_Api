<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Commands;

use Illuminate\Console\Command;
use Modules\RoleAndPermission\Services\PermissionGaps;

class PermissionsGapsCommand extends Command
{
    protected $signature = 'permissions:gaps {--active= : Count only the people who used the system in the last days}';

    protected $description = 'Count the people who can open a feature but miss one of its actions. Reads only, prints counts only';

    public function handle(PermissionGaps $gaps): int
    {
        $rows = [];
        foreach ($gaps->run(((int) $this->option('active')) ?: null) as $feature => $gap) {
            $missing = implode(', ', array_map(fn (string $action, int $people) => "{$action} {$people}", array_keys($gap['missing']), $gap['missing']));
            $rows[] = [$feature, $gap['people'], $missing];
        }
        $this->table(['feature', 'people who open it', 'people who miss'], $rows);

        return self::SUCCESS;
    }
}

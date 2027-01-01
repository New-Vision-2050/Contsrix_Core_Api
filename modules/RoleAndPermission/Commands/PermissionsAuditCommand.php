<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Commands;

use Illuminate\Console\Command;
use Modules\RoleAndPermission\Services\PermissionAudit;

class PermissionsAuditCommand extends Command
{
    protected $signature = 'permissions:audit
                            {--json : Print the result as JSON}
                            {--keys : Print only the permission keys as JSON, for the frontend tests}
                            {--routes : Also list the routes that follow a rule of Config/access.php}
                            {--strict : Exit with an error when a route has no permission and no rule, or asks for one that does not exist}';

    protected $description = 'Check the permission names in the config against the permission middleware of every API route';

    public function handle(PermissionAudit $audit): int
    {
        if ($this->option('keys')) {
            $keys = $audit->keys();
            sort($keys);
            $this->line((string) json_encode($keys, JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        $result = $audit->run();
        $rules = $this->option('routes') ? $audit->rules() : null;

        if ($this->option('json')) {
            $this->line((string) json_encode($rules === null ? $result : [...$result, 'rules' => $rules], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $this->exitCode($result);
        }

        $permissions = $result['permissions'];
        $routes = $result['routes'];

        $this->info('Permissions in the config');
        $this->table(['keys', 'names', 'repeated names', 'names off the format'], [[
            $permissions['keys'], $permissions['names'], count($permissions['duplicate_names']), count($permissions['bad_names']),
        ]]);

        $this->info('API routes');
        $this->table(['all', 'public', 'signed in only', 'ask a permission', 'follow a rule'], [[
            $routes['total'], $routes['public'], $routes['signed_in_only'], $routes['with_permission'], $routes['with_rule'],
        ]]);

        foreach ([
            'no_rule' => 'Route with no permission and no rule, refused to everyone (add one of them, see docs/PERMISSIONS.md)',
            'unknown_rule' => 'Rule in Config/access.php that means nothing',
            'unknown_permission' => 'Route asks for a permission that is not in the config (only a super admin gets through)',
            'old_name' => 'Route asks for an old permission name that no config defines (only a super admin gets through)',
            'repeated_permission' => 'Route lists the same permission twice',
            'write_accepts_view' => 'Route that changes data accepts a view/list permission',
        ] as $problem => $title) {
            $this->line('');
            $this->line("<comment>{$title}:</comment> ".count($result['problems'][$problem]));
            foreach ($result['problems'][$problem] as $line) {
                $this->line("  {$line}");
            }
        }

        foreach ($rules ?? [] as $route => $rule) {
            $this->line("  {$route}  {$rule}");
        }

        return $this->exitCode($result);
    }

    /** @param  array{problems: array<string, list<string>>, permissions: array{duplicate_names: list<string>, bad_names: list<string>}}  $result */
    private function exitCode(array $result): int
    {
        $broken = $result['problems']['no_rule'] !== []
            || $result['problems']['unknown_rule'] !== []
            || $result['problems']['unknown_permission'] !== []
            || $result['permissions']['duplicate_names'] !== []
            || $result['permissions']['bad_names'] !== [];

        return $this->option('strict') && $broken ? self::FAILURE : self::SUCCESS;
    }
}

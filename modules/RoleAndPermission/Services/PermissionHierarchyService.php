<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Services;

use Modules\RoleAndPermission\Models\Permission;
use Illuminate\Support\Collection;

class PermissionHierarchyService
{
    /**
     * Array of program slugs to exclude from preview
     *
     * @var array
     */
    private $excludedPrograms = [
        // Add program slugs you want to exclude from preview
        // Example: 'system', 'admin', 'internal'
    ];

    /**
     * Set programs to exclude from preview
     *
     * @param array $programs
     * @return self
     */
    public function excludePrograms(array $programs): self
    {
        $this->excludedPrograms = array_merge($this->excludedPrograms, $programs);
        return $this;
    }

    /**
     * Get programs to exclude from preview
     *
     * @return array
     */
    public function getExcludedPrograms(): array
    {
        return $this->excludedPrograms;
    }

    /**
     * Check if a program should be excluded from preview
     *
     * @param string $programSlug
     * @return bool
     */
    private function shouldExcludeProgram(string $programSlug): bool
    {
        return in_array($programSlug, $this->excludedPrograms);
    }

    /**
     * Get permissions parsed from permission names following program.subEntity.action pattern
     *
     * @return array
     */
    public function getPermissionsFromNames(): array
    {
        // Get all permissions
        $permissions = Permission::where('is_active', true)->get();

        // Group permissions by program and sub-entity
        $groupedPermissions = $this->groupPermissionsByHierarchy($permissions);

        $result = [];

        foreach ($groupedPermissions as $programSlug => $subEntityGroups) {
            // Skip excluded programs
            if ($this->shouldExcludeProgram($programSlug)) {
                continue;
            }

            // Create program structure from permission name
            $programData = [
                'id' => $programSlug,
                'name' => (new PermissionLabel($programSlug))->program(),
                'slug' => $programSlug,
                'is_active' => 1,
                'sub_entities' => [],
                'children' => []
            ];

            foreach ($subEntityGroups as $subEntitySlug => $actions) {
                // Create sub-entity structure from permission name
                $subEntityData = [
                    'id' => $subEntitySlug,
                    'name' => (new PermissionLabel("{$programSlug}.{$subEntitySlug}"))->subProgram(),
                    'slug' => $subEntitySlug,
                    'main_program_id' => $programSlug,
                    'super_entity' => $programSlug,
                    'origin_super_entity' => $programSlug,
                    'is_active' => 1,
                    'children' => []
                ];

                $programData['sub_entities'][] = $subEntityData;
            }

            $result[] = $programData;
        }

        return $result;
    }

    /**
     * Group permissions by program and sub-entity from permission names
     *
     * @param Collection $permissions
     * @return array
     */
    private function groupPermissionsByHierarchy(Collection $permissions): array
    {
        $grouped = [];

        foreach ($permissions as $permission) {
            $parts = explode('.', $permission->name);

            if (count($parts) >= 3) {
                $program = $parts[0];
                $subEntity = $parts[1];
                if (str_contains($subEntity, "*")) {
                    $resources = explode('*', $parts[1]);
                    $subEntity = $resources[0];
                    if (uuid_is_valid($resources[1])) {
                        $subEntity = $parts[1];
                    }

                }
                $action = $parts[2];

                if (!isset($grouped[$program])) {
                    $grouped[$program] = [];
                }

                if (!isset($grouped[$program][$subEntity])) {
                    $grouped[$program][$subEntity] = [];
                }

                $grouped[$program][$subEntity][] = $action;
            }
        }

        return $grouped;
    }

    /**
     * Get permissions with detailed action information
     *
     * @return array
     */
    public function getDetailedPermissionsHierarchy(): array
    {
        $permissions = Permission::where('status', true)->get();
        $groupedPermissions = $this->groupPermissionsByHierarchy($permissions);

        $result = [];

        foreach ($groupedPermissions as $programSlug => $subEntityGroups) {
            // Skip excluded programs
            if ($this->shouldExcludeProgram($programSlug)) {
                continue;
            }

            $programData = [
                'id' => $programSlug,
                'name' => (new PermissionLabel($programSlug))->program(),
                'slug' => $programSlug,
                'is_active' => 1,
                'sub_entities' => [],
                'children' => []
            ];

            foreach ($subEntityGroups as $subEntitySlug => $actions) {
                $subEntityData = [
                    'id' => $subEntitySlug,
                    'name' => (new PermissionLabel("{$programSlug}.{$subEntitySlug}"))->subProgram(),
                    'slug' => $subEntitySlug,
                    'main_program_id' => $programSlug,
                    'super_entity' => $programSlug,
                    'origin_super_entity' => $programSlug,
                    'is_active' => 1,
                    'actions' => $actions, // Include available actions
                    'children' => []
                ];

                $programData['sub_entities'][] = $subEntityData;
            }

            $result[] = $programData;
        }

        return $result;
    }
}

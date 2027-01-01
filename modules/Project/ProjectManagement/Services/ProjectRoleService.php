<?php

declare(strict_types=1);

namespace Modules\Project\ProjectManagement\Services;

use Modules\Project\ProjectManagement\Repositories\ProjectRoleRepository;
use Modules\Project\ProjectManagement\Models\ProjectManagement;
use Modules\Project\ProjectManagement\Models\ProjectRole;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

class ProjectRoleService
{
    public function __construct(
        private ProjectRoleRepository $repository
    ) {
    }

    public function getProjectRoles(string $projectId): Collection
    {
        $project = ProjectManagement::findOrFail($projectId);
        return $this->repository->getByProject($projectId);
    }

    public function createRole(string $projectId, array $data, array $permissionIds = []): array
    {
        $project = ProjectManagement::findOrFail($projectId);

        $roleData = [
            'project_id' => $projectId,
            'name' => $data['name'],
            'slug' => $data['slug'] ?? Str::slug($data['name']),
            'description' => $data['description'] ?? null,
            'is_active' => $data['is_active'] ?? true,
        ];

        $role = $this->repository->createRole($roleData, $permissionIds);

        return $this->formatRoleData($role);
    }

    public function updateRole(string $projectId, string $id, array $data, ?array $permissionIds = null): array
    {
        $this->roleOf($projectId, $id);

        $updateData = array_filter([
            'name' => $data['name'] ?? null,
            'slug' => isset($data['slug']) ? $data['slug'] : (isset($data['name']) ? Str::slug($data['name']) : null),
            'description' => $data['description'] ?? null,
            'is_active' => $data['is_active'] ?? null,
        ], fn($value) => $value !== null);

        $role = $this->repository->updateRole($id, $updateData, $permissionIds);

        return $this->formatRoleData($role);
    }

    public function assignPermissions(string $projectId, string $roleId, array $permissionIds): array
    {
        $this->roleOf($projectId, $roleId);

        $role = $this->repository->assignPermissions($roleId, $permissionIds);
        return $this->formatRoleData($role);
    }

    public function syncPermissions(string $projectId, string $roleId, array $permissionIds): array
    {
        $this->roleOf($projectId, $roleId);

        $role = $this->repository->syncPermissions($roleId, $permissionIds);
        return $this->formatRoleData($role);
    }

    public function deleteRole(string $projectId, string $id): bool
    {
        $role = $this->roleOf($projectId, $id);

        if ($role->is_default) {
            throw new \Exception('Cannot delete default role');
        }

        return $this->repository->delete($id);
    }

    /** The permission that was checked is the one in this project, so the role has to be one of its own. */
    private function roleOf(string $projectId, string $id): ProjectRole
    {
        return ProjectRole::query()->where('project_id', $projectId)->findOrFail($id);
    }

    private function formatRoleData($role): array
    {
        return [
            'id' => $role->id,
            'project_id' => $role->project_id,
            'name' => $role->name,
            'slug' => $role->slug,
            'description' => $role->description,
            'is_default' => $role->is_default,
            'is_active' => $role->is_active,
            'permissions' => $role->permissions->map(fn($p) => [
                'id' => $p->id,
                'name' => $p->name,
                'submodule' => $p->submodule,
                'action' => $p->action,
                'title' => $p->title,
            ]),
            'created_at' => $role->created_at?->toISOString(),
            'updated_at' => $role->updated_at?->toISOString(),
        ];
    }
}

<?php

declare(strict_types=1);

namespace Modules\Assistant\Tools;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Modules\Assistant\Contracts\Tidies;
use Modules\Assistant\Contracts\Tool;
use Modules\Assistant\DTO\ToolResult;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Support\Sounds;
use Modules\Assistant\Support\Words;
use Modules\Project\ProjectManagement\Models\ProjectManagement;
use Modules\RoleAndPermission\Enums\Permission;

class SearchProjectsTool implements Tidies, Tool
{
    private const STATUSES = ['active' => 1, 'inactive' => 0, 'stopped' => -1];

    public function name(): string
    {
        return 'search_projects';
    }

    public function description(): string
    {
        return 'يبحث في مشاريع الشركة ومشاريع المستخدم نفسه، ويرجع عددها وأسماءها ومدير كل مشروع وحالته.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'description' => 'اسم المشروع أو جزء منه'],
                'manager_name' => ['type' => 'string', 'description' => 'اسم مدير المشروع أو جزء منه، أو me لو المستخدم يقصد نفسه'],
                'status' => ['type' => 'string', 'enum' => array_keys(self::STATUSES), 'description' => 'active = نشط، inactive = غير نشط، stopped = متوقف. لا ترسله إلا لو المستخدم طلب حالة'],
            ],
            'required' => [],
        ];
    }

    public function rules(): array
    {
        return [
            'name' => ['nullable', 'string', 'max:100'],
            'manager_name' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:'.implode(',', array_keys(self::STATUSES))],
        ];
    }

    public function permissions(array $arguments): array
    {
        return [[Permission::PROJECT_MANAGEMENT_LIST()]];
    }

    public function fields(): array
    {
        return ['name' => false, 'manager' => true, 'branch' => false, 'status' => false];
    }

    public function heading(array $arguments, ToolResult $result): string
    {
        return __('assistant.heading.projects', ['total' => $result->total]);
    }

    public function line(array $row): string
    {
        return Words::join([
            $row['name'], $row['branch'],
            $row['manager'] ? __('assistant.manager', ['name' => $row['manager']]) : null,
            $row['status'] ? __("assistant.status.{$row['status']}") : null,
        ]);
    }

    /** "Who is the manager of Palm Tower": the model gives the project for its manager, or asks for the user's own. */
    public function tidy(array $arguments, Viewer $viewer, string $question): array
    {
        $manager = $arguments['manager_name'] ?? null;
        if (filled($arguments['name'] ?? null) || blank($manager)) {
            return $arguments;
        }
        // "مدير مشروع برج النخيل" as the name of a manager.
        if (preg_match('/^(?:ال)?(?:مدير |مسؤول |مسئول )?مشروع\s+(.+)$/u', trim($manager), $found)) {
            return [...Arr::except($arguments, 'manager_name'), 'name' => $found[1]];
        }
        $written = ' '.Words::plain($question).' ';
        if (preg_match('/\sمدير (?:ال)?مشروع '.preg_quote(Words::plain($manager), '/').'\s/u', $written)) {
            return [...Arr::except($arguments, 'manager_name'), 'name' => $manager];
        }
        if (! Words::meanTheUser($manager)) {
            if ($this->named($this->seenBy($viewer), $manager)->exists()) {
                return [...Arr::except($arguments, 'manager_name'), 'name' => $manager];
            }
            if ($this->managedBy($this->seenBy($viewer), $manager)->exists()) {
                return $arguments;
            }
        }
        $name = $this->seenBy($viewer)->pluck('name')->first(fn (string $name) => str_contains($written, ' '.Words::plain($name)));

        return $name === null ? $arguments : [...Arr::except($arguments, 'manager_name'), 'name' => $name];
    }

    /** Same as the projects screen: the projects one manages or works on. */
    private function seenBy(Viewer $viewer): Builder
    {
        $user = $viewer->user;
        $query = ProjectManagement::query()->where('company_id', $user->company_id);

        return $user->hasRole('super-admin') ? $query : $query->where(fn ($mine) => $mine
            ->where('manager_id', (string) $user->id)
            ->orWhereHas('employees', fn ($employees) => $employees->where('user_id', (string) $user->id)));
    }

    private function managedBy(Builder $projects, ?string $manager): Builder
    {
        foreach (Words::patterns($manager) as $word) {
            $projects->whereHas('manager', fn ($managers) => $managers->where('name', 'like', $word));
        }

        return $projects;
    }

    private function named(Builder $projects, string $name): Builder
    {
        return tap(clone $projects, fn (Builder $query) => array_map(fn (string $word) => $query->where('name', 'like', $word), Words::patterns($name)));
    }

    public function run(array $arguments, Viewer $viewer): ToolResult
    {
        $user = $viewer->user;
        $query = $this->seenBy($viewer);
        $named = fn (string $name) => $this->named($query, $name);
        $wanted = $arguments['name'] ?? '';
        $query = $wanted === '' || $named($wanted)->exists() ? $named($wanted)
            : (clone $query)->whereKey(Sounds::like((clone $query)->pluck('name', 'id'), $wanted)->keys()->all());
        $manager = $arguments['manager_name'] ?? null;
        if (Words::meanTheUser($manager)) {
            $query->where('manager_id', (string) $user->id);
        } else {
            $this->managedBy($query, $manager);
        }
        if (isset($arguments['status'])) {
            $query->where('status', self::STATUSES[$arguments['status']]);
        }
        $total = $query->count();

        $rows = $query
            ->with(['manager:id,name', 'branch:id,name'])
            ->orderByDesc('created_at')
            ->limit(config('assistant.max_rows'))
            ->get()
            ->map(fn (ProjectManagement $project) => [
                'name' => $project->name,
                'manager' => $project->manager?->name,
                'branch' => $project->branch?->name,
                'status' => array_search($project->status, self::STATUSES, true) ?: null,
            ])
            ->all();

        return new ToolResult($total, $rows);
    }
}

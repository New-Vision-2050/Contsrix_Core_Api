<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Services;

use Illuminate\Support\Str;

/**
 * The name people see for a permission such as human-resources.organization-list*branch.update,
 * from lang/{locale}/permission_labels.php.
 *
 * Permissions made from program settings (program.Employees*{uuid}.list) carry their own name before the star.
 */
final class PermissionLabel
{
    private readonly string $program;

    private readonly string $subProgram;

    private readonly ?string $feature;

    private readonly string $action;

    public function __construct(private readonly string $name)
    {
        $parts = explode('.', $name);
        $this->program = $parts[0];
        $this->action = count($parts) > 1 ? end($parts) : '';
        $middle = explode('*', $parts[1] ?? $parts[0], 2);
        $this->subProgram = $middle[0];
        $this->feature = $middle[1] ?? null;
    }

    /** "تعديل الفروع (الهيكل التنظيمي)" */
    public function full(): string
    {
        $feature = $this->feature();
        $subProgram = $this->subProgram();

        return trim($this->action().' '.$feature).($feature === $subProgram ? '' : " ({$subProgram})");
    }

    public function program(): string
    {
        return $this->find('programs', $this->program) ?? Str::headline($this->program);
    }

    public function subProgram(): string
    {
        if ($this->isFromProgramSettings()) {
            return $this->subProgram;
        }

        return $this->find('sub_programs', "{$this->program}.{$this->subProgram}") ?? Str::headline($this->subProgram);
    }

    public function feature(): string
    {
        if ($this->feature === null || $this->isFromProgramSettings()) {
            return $this->subProgram();
        }

        return $this->find('features', "{$this->program}.{$this->subProgram}*{$this->feature}")
            ?? ($this->feature === $this->subProgram ? $this->subProgram() : Str::headline($this->feature));
    }

    public function action(): string
    {
        return $this->action === '' ? '' : $this->find('actions', $this->action) ?? Str::headline($this->action);
    }

    /**
     * The fields every screen that lists permissions reads.
     *
     * @return array{key: string, type: string, type_name: string, name: string}
     */
    public function toArray(): array
    {
        return [
            'key' => $this->name,
            'type' => $this->action === '' ? $this->name : $this->action,
            'type_name' => $this->action(),
            'name' => $this->full(),
        ];
    }

    /**
     * program name => sub program name => feature name => permissions
     *
     * @param  iterable<array{key: string}>  $permissions
     * @return array<string, array<string, array<string, list<array<string, mixed>>>>>
     */
    public static function tree(iterable $permissions): array
    {
        $tree = [];
        foreach ($permissions as $permission) {
            $label = new self($permission['key']);
            $tree[$label->program()][$label->subProgram()][$label->feature()][] = $permission;
        }

        return $tree;
    }

    private function isFromProgramSettings(): bool
    {
        return $this->feature !== null && Str::isUuid($this->feature);
    }

    private function find(string $group, string $key): ?string
    {
        // The keys hold dots, so the whole group is read and then indexed.
        $names = trans("permission_labels.{$group}");

        return is_array($names) ? $names[$key] ?? null : null;
    }
}

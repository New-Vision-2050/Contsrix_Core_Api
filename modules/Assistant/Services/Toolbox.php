<?php

declare(strict_types=1);

namespace Modules\Assistant\Services;

use App\Support\Permission\PermissionCheck;
use Modules\Assistant\Contracts\Definition;
use Modules\Assistant\Contracts\WriteTool;

/** The tools that exist on this deployment. */
class Toolbox
{
    /** @var list<Definition> */
    private readonly array $tools;

    /**
     * @param  list<Definition>  $tools
     * @param  list<string>  $writes  names of the write tools that are switched on, * = all
     */
    public function __construct(array $tools, array $writes)
    {
        $this->tools = array_values(array_filter($tools, fn (Definition $tool) => ! $tool instanceof WriteTool
            || in_array('*', $writes, true) || in_array($tool->name(), $writes, true)));
    }

    /**
     * All of them, whoever asks: one text for everyone stays ready in the model server's memory. Who
     * may use a tool is decided at the call, which answers with a clear "not allowed".
     *
     * @return list<array{name: string, description: string, parameters: array<string, mixed>}>
     */
    public function definitions(): array
    {
        return array_map(fn (Definition $tool) => [
            'name' => $tool->name(),
            'description' => $tool->description(),
            'parameters' => $tool->parameters(),
        ], $this->tools);
    }

    public function find(string $name): ?Definition
    {
        return collect($this->tools)->first(fn (Definition $tool) => $tool->name() === $name);
    }

    /** @param  array<string, mixed>  $arguments  validated */
    public function refusal(Definition $tool, array $arguments): string
    {
        return $tool instanceof WriteTool
            ? __('assistant.no_permission_to', ['action' => $tool->title($arguments)])
            : __('assistant.no_permission', ['what' => __("assistant.what.{$tool->name()}")]);
    }

    /** @param  array<string, mixed>  $arguments  validated */
    public function allows(Definition $tool, array $arguments): bool
    {
        $permissions = $tool->permissions($arguments);

        return $permissions === null || app(PermissionCheck::class)->allowsAny($permissions);
    }
}

<?php

declare(strict_types=1);

namespace Modules\Assistant\Tools;

use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Modules\Assistant\Contracts\Tidies;
use Modules\Assistant\Contracts\Tool;
use Modules\Assistant\DTO\ToolResult;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Exceptions\NotReady;
use Modules\Assistant\Records\Field;
use Modules\Assistant\Records\Record;
use Modules\Assistant\Services\ProjectAccess;
use Modules\Assistant\Services\RecordCatalog;
use Modules\Assistant\Services\RecordForm;
use Modules\Assistant\Services\RecordPermissions;
use Modules\Assistant\Support\Picker;
use Modules\Assistant\Support\Sounds;
use Modules\Assistant\Support\Words;

/** Reads the kinds of record that change_record changes, and that have no tool of their own for reading. */
class FindRecordsTool implements Tidies, Tool
{
    private const HAVE_THEIR_OWN = ['employee', 'project', 'client_request'];

    /** Up to here it shows everything about them, and above only their names. */
    private const DESCRIBED = 3;

    private const LINES = 20;

    public function __construct(
        private readonly RecordCatalog $catalog,
        private readonly RecordForm $form,
        private readonly RecordPermissions $permissions,
        private readonly ProjectAccess $projects,
    ) {}

    public function name(): string
    {
        return 'find_records';
    }

    public function description(): string
    {
        return 'يعرض ما هو مسجل من باقي الأنواع وعدده وبياناته: العملاء والوسطاء، وما داخل مشروع (مقاولين، كادر، أوامر عمل، زيارات سلامة، متطلبات، إشعارات، أحياء، إدارات)، والفروع والإدارات والمسميات وأنواع الإجازات والعطلات، والمتجر، والموقع، والملتقيات، والمجلدات.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'type' => ['type' => 'string', 'enum' => $this->types()],
                'name' => ['type' => 'string', 'description' => 'اسم سجل معين أو جزء منه'],
                'project' => ['type' => 'string', 'description' => 'اسم المشروع، لو السؤال عما داخل مشروع'],
            ],
            'required' => ['type'],
        ];
    }

    public function rules(): array
    {
        return [
            'type' => ['required', 'string', 'in:'.implode(',', $this->types())],
            'name' => ['nullable', 'string', 'max:255'],
            'project' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function permissions(array $arguments): array
    {
        return $this->permissions->toRead($this->catalog->find($arguments['type']));
    }

    public function fields(): array
    {
        return ['name' => true, 'details' => false];
    }

    public function heading(array $arguments, ToolResult $result): string
    {
        return __('assistant.heading.records', ['type' => $this->catalog->find($arguments['type'])->label(), 'total' => $result->total]);
    }

    public function line(array $row): string
    {
        return implode("\n", [$row['name'], ...($row['details'] ?? [])]);
    }

    public function run(array $arguments, Viewer $viewer): ToolResult
    {
        $record = $this->catalog->find($arguments['type']);
        $names = $this->named($record, $arguments['name'] ?? null, $this->projectIn($record, $arguments['project'] ?? null, $viewer), $viewer);
        $shown = $names->take(config('assistant.max_rows'));

        return new ToolResult($names->count(), $shown->map(fn (string $name, int|string $id) => [
            'name' => $name,
            'details' => $shown->count() > self::DESCRIBED ? null : $this->details($record, $id, $viewer, [$name, $arguments['project'] ?? '']),
        ])->values()->all());
    }

    /**
     * "The contractors in Palm Tower": the model takes the project for the name of a contractor.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function tidy(array $arguments, Viewer $viewer, string $question): array
    {
        // "The brands that we work with": no name at all.
        if (preg_match('/^(?:(?:اللي|عندنا|شغالين|بيها|معانا|الموجوده?|الموجودين|المتاحه?|كلها|كلهم|الشركه|all|ours?)\s*)+$/u', Words::plain($arguments['name'] ?? null))) {
            unset($arguments['name']);
        }
        $record = $this->catalog->find($arguments['type']);
        $field = Arr::first($record->fields, fn (Field $field) => $field->name === 'project');
        $name = $arguments['name'] ?? null;
        if ($field === null || blank($name) || filled($arguments['project'] ?? null)
            || $this->named($record, $name, [], $viewer)->isNotEmpty() || Picker::matches($field->lookup->names($viewer, [], $name), $name)->count() !== 1) {
            return $arguments;
        }

        return [...Arr::except($arguments, 'name'), 'project' => $name];
    }

    /**
     * @param  array<string, string>  $project  column => id
     * @return Collection<int|string, string> id => name
     */
    private function named(Record $record, ?string $wanted, array $project, Viewer $viewer): Collection
    {
        $names = $record->lookup->names($viewer, $project, $wanted)->filter(filled(...));
        if ($project !== []) {
            $query = ($record->lookup->query)($viewer, $project)->where('project_id', Arr::first($project));
            $names = $names->intersectByKeys($query->get()->keyBy->getKey());
        }

        return collect([$wanted, Words::withoutKind($wanted, $record->label()), Words::withoutAnd($wanted)])
            ->map(fn (?string $name, int $at) => $at > 0 && blank($name) ? collect() : Picker::matches($names, $name))
            ->first(fn (Collection $found) => $found->isNotEmpty(), fn () => Sounds::like($names, $wanted));
    }

    /**
     * @return array<string, string> param => id
     *
     * @throws NotReady
     */
    private function projectIn(Record $record, ?string $wanted, Viewer $viewer): array
    {
        $field = Arr::first($record->fields, fn (Field $field) => $field->name === 'project');
        if ($field === null || blank($wanted)) {
            return [];
        }
        $needs = [];
        $id = Picker::pick($field->lookup->names($viewer, [], $wanted), $wanted, $field->label(), $needs) ?? throw NotReady::needs($needs);
        $this->projects->assertSees($record->type, (string) $id, $viewer);

        return [$field->param => (string) $id];
    }

    /**
     * @param  list<string>  $known  what the reader has in front of them already
     * @return list<string>
     */
    private function details(Record $record, int|string $id, Viewer $viewer, array $known): array
    {
        $lines = array_slice($this->form->describe($record, $record->lookup->find($viewer, $id), $viewer, self::LINES), 1);

        $lines = array_filter($lines, fn (array $line) => Arr::first($known, fn (string $text) => str_contains($text, $line['value'])) === null);

        return array_values(array_map(fn (array $line) => "- {$line['label']}: {$line['value']}", $lines));
    }

    /** @return list<string> */
    private function types(): array
    {
        return array_values(array_diff(array_keys($this->catalog->all()), self::HAVE_THEIR_OWN));
    }
}

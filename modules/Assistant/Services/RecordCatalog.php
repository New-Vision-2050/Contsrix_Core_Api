<?php

declare(strict_types=1);

namespace Modules\Assistant\Services;

use Illuminate\Contracts\Foundation\Application;
use Modules\Assistant\Records\Field;
use Modules\Assistant\Records\Groups\Forums;
use Modules\Assistant\Records\Groups\HumanResources;
use Modules\Assistant\Records\Groups\InsideProjects;
use Modules\Assistant\Records\Groups\People;
use Modules\Assistant\Records\Groups\Projects;
use Modules\Assistant\Records\Groups\Store;
use Modules\Assistant\Records\Groups\Website;
use Modules\Assistant\Records\Record;

/** Every kind of record the assistant may change. A kind that is not here does not exist for it. */
class RecordCatalog
{
    /** @var array<string, Record> */
    private readonly array $records;

    private const GROUPS = [People::class, Projects::class, InsideProjects::class, HumanResources::class, Store::class, Website::class, Forums::class];

    public function __construct(Application $app)
    {
        $this->records = collect(self::GROUPS)->flatMap(fn (string $group) => $app->make($group)->records())->keyBy('type')->all();
    }

    /** @return array<string, Record> */
    public function all(): array
    {
        return $this->records;
    }

    public function find(string $type): ?Record
    {
        return $this->records[$type] ?? null;
    }

    /** Read by the model, once: the types, what people call them, and the names of their fields. */
    public function guide(): string
    {
        $names = fn (array $fields) => array_map(fn (Field $field) => $field->name, $fields);

        return collect($this->records)->map(fn (Record $record) => sprintf(
            '- %s (%s): %s',
            $record->type,
            __("assistant_records.type.{$record->type}", locale: 'ar'),
            implode(', ', array_unique($record->adder !== null
                ? [...array_keys($record->adder->rules()), ...$names($record->offered('edit'))]
                : $names([...array_filter($record->fields, fn (Field $field) => $field->isOffered())]))),
        ))->implode("\n");
    }
}

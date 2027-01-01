<?php

declare(strict_types=1);

namespace Modules\Assistant\Services;

use Illuminate\Support\Str;
use Modules\Assistant\Records\Field;
use Modules\Assistant\Records\Record;
use Modules\RoleAndPermission\Enums\Permission;

/**
 * Who may do what with a kind of record: what its API route asks for, and what the button on its screen
 * asks for where that is something else. Everywhere one of each list is needed.
 */
class RecordPermissions
{
    public function __construct(private readonly ScreenRequest $screen) {}

    /** @return list<list<string>>|null null when the chat can't do it at all */
    public function toDo(string $action, Record $record): ?array
    {
        if ($action === 'add' && $record->adder !== null) {
            return $record->adder->permissions([]);
        }

        if (! isset($record->routes[$action])) {
            return null;
        }
        $alone = $action === 'edit' ? array_filter($record->fields, fn (Field $field) => in_array($field->param, $record->alone, true)) : [];

        return [
            array_values(array_unique(array_merge($this->ofRoute($action, $record), ...array_map(fn (Field $field) => $this->ofField($field, $record), array_values($alone))))),
            ...$this->ofButton($action, $record),
        ];
    }

    /** @return list<list<string>> besides the ones for editing. Empty: nothing more. */
    public function toSet(Field $field, Record $record): array
    {
        return [
            // Those who may only switch it on and off have come this far too.
            ...($record->alone === [] || in_array($field->param, $record->alone, true) ? [] : [$this->ofRoute('edit', $record)]),
            ...($field->endpoint === null ? [] : [$this->ofField($field, $record)]),
            ...$this->ofButton($field->param, $record),
        ];
    }

    /** @return list<list<string>> */
    public function toRead(Record $record): array
    {
        return [$record->permissionsFor('list') ?: $this->ofList($record), ...$this->ofButton('list', $record)];
    }

    /**
     * The list on the screen has the name of what changes its records: "...*coupon.update", "...*coupon.list".
     *
     * @return list<string>
     */
    private function ofList(Record $record): array
    {
        $feature = Str::beforeLast($this->ofRoute('edit', $record)[0] ?? $this->ofRoute('add', $record)[0], '.');

        return array_slice(array_values(array_intersect(["{$feature}.list", "{$feature}.view"], Permission::all())), 0, 1);
    }

    /** @return list<string> */
    private function ofRoute(string $action, Record $record): array
    {
        return isset($record->routes[$action]) ? ($this->screen->permissions($record->routes[$action]) ?: $record->permissionsFor($action)) : [];
    }

    /** @return list<string> */
    private function ofField(Field $field, Record $record): array
    {
        return $this->screen->permissions($field->endpoint) ?: $record->permissionsFor($field->endpoint);
    }

    /** @return list<list<string>> */
    private function ofButton(string $for, Record $record): array
    {
        return isset($record->buttons[$for]) ? [$record->buttons[$for]] : [];
    }
}

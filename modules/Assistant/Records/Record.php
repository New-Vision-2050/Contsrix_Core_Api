<?php

declare(strict_types=1);

namespace Modules\Assistant\Records;

use Closure;
use Modules\Assistant\Contracts\WriteTool;

/**
 * A kind of record that can be added, edited or deleted from the chat, through the API of its screen.
 */
final readonly class Record
{
    public Lookup $lookup;

    /**
     * @param  string  $type  the model's word for it, and the key of its label in assistant_records
     * @param  array{add?: string, edit?: string, delete?: string}  $routes  "PUT leave-types/{id}". A missing one can't be done from the chat.
     * @param  Closure  $query  fn (Viewer $viewer): Builder, only what this user may touch
     * @param  list<Field>  $fields
     * @param  string|Closure  $title  what people call one of them
     * @param  Closure|null  $detail  see Lookup
     * @param  array<string, list<string>|Closure>  $permissions  action or route of a field => only where the route names none
     * @param  array<string, list<string>>  $buttons  action, "list" or param of a field => what its button on the screen asks for, besides what the route does
     * @param  list<string>  $alone  params that people may change who may not edit the rest
     * @param  bool  $savesPart  the route for editing keeps what it is not sent
     * @param  list<string>  $sharedParams  of the editing route, that the routes of single fields want too
     * @param  array<string, mixed>  $deleteParams  what the deleting route wants besides the id
     * @param  Closure|null  $guard  fn (string $action, ?Model $record, array $params, list<string> $changed, Viewer $viewer): ?string
     *                               a warning for the card. Throws NotReady when it can't be done.
     * @param  WriteTool|null  $adder  adds one in its own way
     * @param  string|null  $rows  the adding route takes a list of them, under this name
     * @param  string|null  $within  the field that says which project it is in. On an existing one it only helps to find it.
     */
    public function __construct(
        public string $type,
        public array $routes,
        Closure $query,
        public array $fields = [],
        string|Closure $title = 'name',
        ?Closure $detail = null,
        public array $permissions = [],
        public array $buttons = [],
        public array $alone = [],
        public bool $savesPart = false,
        public array $sharedParams = [],
        public array $deleteParams = [],
        public ?Closure $guard = null,
        public ?WriteTool $adder = null,
        public ?string $rows = null,
        public ?string $within = null,
    ) {
        $this->lookup = new Lookup($query, $title, $detail);
    }

    /**
     * @param  list<string>  $only
     * @return array<string, string>
     */
    public static function routes(string $path, string $edit = 'PUT', array $only = ['add', 'edit', 'delete'], string $id = '{id}'): array
    {
        return array_intersect_key([
            'add' => "POST {$path}",
            'edit' => "{$edit} {$path}/{$id}",
            'delete' => "DELETE {$path}/{$id}",
        ], array_flip($only));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed> as the route for $action takes them
     */
    public function body(string $action, array $params): array
    {
        return $action === 'add' && $this->rows !== null ? [...$params, $this->rows => [$params]] : $params;
    }

    public function label(): string
    {
        return __("assistant_records.type.{$this->type}");
    }

    /** @return list<Field> what the model may fill */
    public function offered(string $action): array
    {
        return array_values(array_filter($this->fields, fn (Field $field) => $field->isOffered()
            && in_array($field->onlyTo, [null, $action], true) && ($action === 'edit' || $field->endpoint === null)));
    }

    /** @return list<string> any of them is enough. Empty: nobody may. */
    public function permissionsFor(string $actionOrRoute): array
    {
        $permissions = $this->permissions[$actionOrRoute] ?? [];

        return $permissions instanceof Closure ? $permissions() : $permissions;
    }
}

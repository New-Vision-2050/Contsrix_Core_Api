<?php

declare(strict_types=1);

namespace Modules\Assistant\Records;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Support\Words;

/** Records that a user may point at by name, and only those. */
final readonly class Lookup
{
    /** Up to here all names are compared in PHP, which forgives Arabic spelling better than LIKE. */
    private const SMALL = 1000;

    /**
     * @param  Closure  $query  fn (Viewer $viewer, array $params): Builder
     * @param  string|Closure  $title  attribute, or fn (Model): string
     * @param  Closure|null  $detail  fn (Model): list<string|null>, what tells two with the same title apart
     */
    public function __construct(
        public Closure $query,
        private string|Closure $title = 'name',
        private ?Closure $detail = null,
    ) {}

    /**
     * @param  array<string, mixed>  $params  of the request so far
     * @return Collection<int|string, string> id => name
     */
    public function names(Viewer $viewer, array $params, ?string $wanted): Collection
    {
        /** @var Builder $query */
        $query = ($this->query)($viewer, $params);

        if (is_string($this->title) && filled($wanted) && (clone $query)->count() > self::SMALL) {
            foreach (Words::patterns($wanted) as $word) {
                method_exists($query->getModel(), 'isTranslatableAttribute') && $query->getModel()->isTranslatableAttribute($this->title)
                    ? $query->whereHas('translations', fn ($text) => $text->where('field', $this->title)->where('content', 'like', $word))
                    : $query->where($query->getModel()->qualifyColumn($this->title), 'like', $word);
            }
        }

        $records = $query->limit(self::SMALL)->get();
        $titles = $records->mapWithKeys(fn (Model $record) => [(string) $record->getKey() => $this->titleOf($record)]);
        $repeated = $this->detail === null ? collect() : $titles->duplicatesStrict()->flip();

        return $repeated->isEmpty() ? $titles : $records->mapWithKeys(fn (Model $record) => [
            (string) $record->getKey() => $repeated->has($titles[(string) $record->getKey()]) ? $this->describe($record) : $titles[(string) $record->getKey()],
        ]);
    }

    public function find(Viewer $viewer, int|string $id): ?Model
    {
        return ($this->query)($viewer, [])->whereKey($id)->first();
    }

    public function describe(Model $record): string
    {
        return Words::join([$this->titleOf($record), ...($this->detail === null ? [] : ($this->detail)($record))]);
    }

    public function titleOf(Model $record): string
    {
        return trim((string) ($this->title instanceof Closure ? ($this->title)($record) : $record->getAttribute($this->title)));
    }
}

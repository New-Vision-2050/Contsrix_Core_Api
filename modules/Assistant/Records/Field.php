<?php

declare(strict_types=1);

namespace Modules\Assistant\Records;

use BackedEnum;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Modules\Assistant\Enums\FieldKind;
use Stringable;

/** One field of a screen: what the model calls it, and what the API behind the screen calls it. */
final readonly class Field
{
    /**
     * @param  string  $name  the model's word for it, and the key of its label in assistant_records
     * @param  string  $param  in the request, "name.ar" = nested
     * @param  array<int|string, string>  $options  value in the request => key of its label
     * @param  Closure|null  $read  fn (Model): the current value. By default the column named like $param.
     * @param  mixed  $default  when there is no value and the user said nothing, or fn (array $params, bool $isNew): mixed
     * @param  string|null  $follows  see follows()
     * @param  string|null  $endpoint  see through()
     * @param  string|null  $onlyTo  see onlyTo()
     * @param  bool  $isNeeded  see needed()
     */
    private function __construct(
        public string $name,
        public string $param,
        public FieldKind $kind,
        public array $options = [],
        public ?Lookup $lookup = null,
        private ?Closure $read = null,
        public mixed $default = null,
        public ?string $endpoint = null,
        public ?string $follows = null,
        public ?string $onlyTo = null,
        public bool $isNeeded = false,
    ) {}

    public static function text(string $name, ?string $param = null, ?Closure $read = null, mixed $default = null): self
    {
        return new self($name, $param ?? $name, FieldKind::TEXT, read: $read, default: $default);
    }

    /**
     * Arabic and English, kept by HasTranslations, which breaks on null. The Arabic one is the plain
     * $name, and a new record without an English one gets the same text.
     */
    public static function translated(string $name, string $param, string $locale): self
    {
        $arabic = preg_replace('/en$/', 'ar', $param);

        return new self($locale === 'ar' ? $name : "{$name}_{$locale}", $param, FieldKind::TEXT,
            default: fn (array $params, bool $isNew) => $isNew ? $params[$arabic] ?? '' : '',
            read: fn (Model $record) => $record->translations->where('field', $name)->where('locale', $locale)->value('content'));
    }

    public static function email(string $name = 'email', ?Closure $read = null): self
    {
        return new self($name, $name, FieldKind::EMAIL, read: $read);
    }

    public static function phone(string $name = 'phone', ?Closure $read = null, ?string $param = null): self
    {
        return new self($name, $param ?? $name, FieldKind::PHONE, read: $read);
    }

    public static function number(string $name, mixed $default = null, ?string $param = null, ?Closure $read = null): self
    {
        return new self($name, $param ?? $name, FieldKind::NUMBER, read: $read, default: $default);
    }

    public static function yesNo(string $name, ?string $param = null, ?bool $default = null, ?Closure $read = null): self
    {
        return new self($name, $param ?? $name, FieldKind::YES_NO, read: $read, default: $default);
    }

    public static function date(string $name, ?string $param = null, mixed $default = null, ?Closure $read = null): self
    {
        return new self($name, $param ?? $name, FieldKind::DATE, read: $read, default: $default);
    }

    public static function monthDay(string $name, string $param, mixed $default = null): self
    {
        return new self($name, $param, FieldKind::MONTH_DAY, default: $default);
    }

    /** @param  array<int|string, string>  $options  a list means that the value is its own label key */
    public static function choice(string $name, array $options, ?string $param = null, mixed $default = null, ?Closure $read = null): self
    {
        $options = array_is_list($options) ? array_combine($options, $options) : $options;

        return new self($name, $param ?? $name, FieldKind::CHOICE, $options, read: $read, default: $default);
    }

    public static function lookup(string $name, Lookup $lookup, ?string $param = null, mixed $default = null, ?Closure $read = null): self
    {
        return new self($name, $param ?? "{$name}_id", FieldKind::LOOKUP, lookup: $lookup, read: $read, default: $default);
    }

    public static function lookups(string $name, Lookup $lookup, string $param, Closure $read, mixed $default = null): self
    {
        return new self($name, $param, FieldKind::LOOKUPS, lookup: $lookup, read: $read, default: $default);
    }

    /**
     * Keeps what the chat does not offer. Without it, saving the screen's form would empty the field.
     *
     * @param  mixed  $default  for a new record, or fn (array $params): mixed
     */
    public static function silent(string $param, ?Closure $read = null, mixed $default = null): self
    {
        return new self($param, $param, FieldKind::SILENT, read: $read, default: $default);
    }

    /** @param  array<string, mixed>  $params  of the request so far */
    public function defaultFor(array $params, bool $isNew): mixed
    {
        return $this->default instanceof Closure ? ($this->default)($params, $isNew) : $this->default;
    }

    /** Saved by a route of its own, and only on an existing record. Fields with the same route go together. */
    public function through(string $endpoint): self
    {
        return $this->with(['endpoint' => $endpoint]);
    }

    /** Worked out or asked again when another param changes: a city belongs to its country. */
    public function follows(string $param): self
    {
        return $this->with(['follows' => $param]);
    }

    /** What the screen takes for a new record only ("add"), or for an existing one only ("edit"). */
    public function onlyTo(string $action): self
    {
        return $this->with(['onlyTo' => $action]);
    }

    /** The screen's own form asks for it, but its API does not. */
    public function needed(): self
    {
        return $this->with(['isNeeded' => true]);
    }

    public function isOffered(): bool
    {
        return $this->kind !== FieldKind::SILENT;
    }

    public function current(Model $record): mixed
    {
        $value = $this->read === null ? $record->getAttribute($this->param) : ($this->read)($record);
        $value = match (true) {
            $value instanceof BackedEnum => $value->value,
            $value instanceof Stringable => (string) $value,
            default => $value,
        };

        return match ($this->kind) {
            FieldKind::YES_NO => $value === null ? null : (int) (bool) $value,
            FieldKind::NUMBER => is_numeric($value) ? $value + 0 : null,
            FieldKind::DATE => $value === null ? null : substr((string) $value, 0, 10),
            FieldKind::MONTH_DAY => $value === null ? null : substr((string) $value, 5, 5),
            FieldKind::LOOKUPS => collect($value)->map(fn ($id) => (string) $id)->sort()->values()->all(),
            default => $value,
        };
    }

    public function label(): string
    {
        return __("assistant_records.field.{$this->name}");
    }

    /** @param  array<string, mixed>  $changes */
    private function with(array $changes): self
    {
        return new self(...[...get_object_vars($this), ...$changes]);
    }
}

<?php

declare(strict_types=1);

namespace Modules\Assistant\Services;

use App\Support\Permission\PermissionCheck;
use BackedEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Enums\FieldKind;
use Modules\Assistant\Exceptions\NothingToChange;
use Modules\Assistant\Exceptions\NotReady;
use Modules\Assistant\Records\Field;
use Modules\Assistant\Records\Record;
use Modules\Assistant\Support\Contact;
use Modules\Assistant\Support\Day;
use Modules\Assistant\Support\Picker;
use Modules\Assistant\Support\Words;
use Throwable;

/** Turns what the user said into the request that the screen would send, and into the card. */
class RecordForm
{
    /** A card for deleting shows enough to recognise the record. */
    private const SHOWN = 5;

    public function __construct(
        private readonly ScreenRequest $screen,
        private readonly PermissionCheck $check,
        private readonly RecordPermissions $permissions,
    ) {}

    /**
     * With "-" for what is not known yet, so that the rest can be checked.
     *
     * @param  array<string, mixed>  $params
     */
    public static function url(string $endpoint, int|string $id, array $params): string
    {
        return preg_replace_callback('/\{([^}]+)\}/', fn (array $found) => ($found[1] === 'id' ? $id : $params[$found[1]] ?? null) ?: '-', $endpoint);
    }

    /**
     * @param  array<string, mixed>  $values  by field name, as the model wrote them
     * @return array{warning: string|null, lines: list<array<string, string>>, params: array<string, mixed>|null, own_routes: array<string, array<string, mixed>>}
     *
     * @throws NotReady with everything that is missing or refused, at once
     */
    public function fill(Record $record, string $endpoint, ?Model $model, array $values, Viewer $viewer, string $said): array
    {
        $current = $model === null ? [] : $this->current($record, $model);
        $params = $current;
        $offered = $record->offered($model === null ? 'add' : 'edit');
        $changed = $needs = $asked = [];

        foreach ($record->fields as $field) {
            $given = in_array($field, $offered, true) ? ($values[$field->name] ?? null) : null;
            if ($given !== null) {
                $params[$field->param] = $this->read($field, $given, $params, $viewer, $said, $needs);
                $asked = array_pad($asked, count($needs), $field->param);
            } elseif (($params[$field->param] ?? null) === null || in_array($field->follows, $changed, true)) {
                $default = $field->defaultFor($params, $model === null);
                $params[$field->param] = $default instanceof BackedEnum ? $default->value : $default;
            }
            // The API has no rule for what is in its address.
            $isNeeded = $field->isNeeded || in_array($field->param, $this->inUrl($endpoint), true);
            if ($isNeeded && $model === null && $given === null && blank($params[$field->param])) {
                $params[$field->param] = $this->mentioned($field, $params, $viewer, $said);
            }
            if ($isNeeded && $model === null && $given === null && blank($params[$field->param])) {
                $needs[] = $this->question($field, $params, $viewer);
                $asked[] = $field->param;
            }

            if ($model !== null && $this->differs($params[$field->param], $current[$field->param] ?? null)) {
                $changed[] = $field->param;
            }
        }

        foreach ($record->fields as $field) {
            if ($field->isOffered() && in_array($field->param, $changed, true)) {
                $this->assertAllowed($record, $field);
            }
        }

        $ownRoutes = [];
        $own = array_filter($record->fields, fn (Field $field) => $field->endpoint !== null);
        foreach ($own as $field) {
            if ($field->isOffered() && in_array($field->param, $changed, true)) {
                $together = array_filter($own, fn (Field $other) => $other->endpoint === $field->endpoint);
                $ownRoutes[$field->endpoint] = array_filter(
                    Arr::only($params, [...array_map(fn (Field $other) => $other->param, $together), ...$record->sharedParams]),
                    fn ($value) => $value !== null,
                );
            }
        }
        $ownParams = array_diff(array_map(fn (Field $field) => $field->param, $own), $record->sharedParams);
        $main = Arr::except($params, $ownParams);
        $main = $record->savesPart && $model !== null ? Arr::only($main, $changed) : array_filter($main, fn ($value) => $value !== null);
        $savesMain = $model === null || array_diff($changed, array_map(fn (Field $field) => $field->param, $own)) !== [];

        $requests = [...($savesMain ? [$endpoint => $main] : []), ...$ownRoutes];
        foreach ($requests as $to => $sent) {
            $this->validate($record, $model === null ? 'add' : 'edit', self::url($to, (string) $model?->getKey(), $params), $sent, $asked, $viewer, $needs);
        }
        if ($needs !== []) {
            throw NotReady::needs($needs, $asked);
        }
        if ($model !== null && $requests === []) {
            throw new NothingToChange(__('assistant_records.already_so'));
        }

        $warning = $record->guard === null ? null : ($record->guard)($model === null ? 'add' : 'edit', $model, $params, $changed, $viewer);
        // After the guard, whose reason says more.
        foreach ($requests as $to => $sent) {
            $this->assertOpen($record, $model === null ? 'add' : 'edit', self::url($to, (string) $model?->getKey(), $params), $sent);
        }

        return [
            'warning' => $warning,
            'lines' => $model === null
                ? $this->lines($record, $params, $viewer)
                : [$this->head($record, $model), ...$this->lines($record, $params, $viewer, $current, $changed)],
            // {forum_id} in the route is read from here too.
            'params' => $savesMain ? [...$main, ...array_intersect_key($params, array_flip($this->inUrl($endpoint)))] : null,
            'own_routes' => $ownRoutes,
        ];
    }

    /**
     * "Add a group in the staff forum": the model may leave the forum out.
     *
     * @param  array<string, mixed>  $params
     * @return int|string|null the only choice that the last message names
     */
    private function mentioned(Field $field, array $params, Viewer $viewer, string $said): int|string|null
    {
        if ($field->kind !== FieldKind::LOOKUP) {
            return null;
        }
        $question = Words::plain(Str::afterLast($said, "\n"));
        $named = $field->lookup->names($viewer, $params, null)->filter(
            fn (?string $name) => mb_strlen(Words::plain($name)) > 2 && preg_match('/(^|\s)[وفبل]?'.preg_quote(Words::plain($name), '/').'(\s|$)/u', $question),
        );

        return $named->count() === 1 ? $named->keys()->first() : null;
    }

    /** @return array<string, mixed> param => value, as the screen would load it */
    public function current(Record $record, Model $model): array
    {
        return collect($record->fields)->mapWithKeys(fn (Field $field) => [$field->param => $field->current($model)])->all();
    }

    /** @return list<array<string, string>> */
    public function describe(Record $record, Model $model, Viewer $viewer, int $limit = self::SHOWN): array
    {
        $head = $this->head($record, $model);
        $rest = array_filter(
            $this->lines($record, $this->current($record, $model), $viewer),
            fn (array $line) => $line['value'] !== $head['value'],
        );

        return array_slice([$head, ...$rest], 0, $limit);
    }

    /** @return array{label: string, value: string} */
    private function head(Record $record, Model $model): array
    {
        return ['label' => $record->label(), 'value' => $record->lookup->describe($model)];
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>|null  $before  shows what changes, next to what was there
     * @param  list<string>|null  $only
     * @return list<array<string, string>>
     */
    private function lines(Record $record, array $params, Viewer $viewer, ?array $before = null, ?array $only = null): array
    {
        return collect($record->fields)
            ->filter(fn (Field $field) => $field->isOffered()
                && ($only === null ? filled($params[$field->param] ?? null) : in_array($field->param, $only, true)))
            ->map(fn (Field $field) => [
                'label' => $field->label(),
                'value' => $this->show($field, $params[$field->param] ?? null, $viewer),
                ...($before === null ? [] : ['before' => $this->show($field, $before[$field->param] ?? null, $viewer)]),
            ])->values()->all();
    }

    private function show(Field $field, mixed $value, Viewer $viewer): string
    {
        if (blank($value)) {
            return '-';
        }

        return match ($field->kind) {
            FieldKind::YES_NO => __('assistant_records.'.($value ? 'yes' : 'no')),
            FieldKind::DATE => Day::forPeople($value, withYear: true),
            FieldKind::MONTH_DAY => preg_replace('/^\S+\s/u', '', Day::forPeople("2024-{$value}")),
            FieldKind::CHOICE => isset($field->options[$value]) ? __("assistant_records.option.{$field->options[$value]}") : (string) $value,
            FieldKind::LOOKUP, FieldKind::LOOKUPS => Words::join(array_map(
                fn ($id) => ($found = $field->lookup->find($viewer, $id)) === null ? '-' : $field->lookup->titleOf($found), (array) $value,
            )),
            default => (string) $value,
        };
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  list<string>  $needs
     */
    private function read(Field $field, mixed $given, array $params, Viewer $viewer, string $said, array &$needs): mixed
    {
        $text = is_scalar($given) ? trim(is_bool($given) ? (string) (int) $given : (string) $given) : '';
        $pick = function (?string $wanted) use ($field, $params, $viewer, &$needs) {
            return Picker::pick($field->lookup->names($viewer, $params, $wanted), $wanted, $field->label(), $needs);
        };

        $before = count($needs);
        $value = match ($field->kind) {
            FieldKind::EMAIL => Contact::email($text, $said),
            FieldKind::PHONE => Contact::phone($text, $said),
            FieldKind::NUMBER => is_numeric(Words::plain($text)) ? Words::plain($text) + 0 : null,
            FieldKind::YES_NO => match (Words::plain($text)) {
                '1', 'true', 'yes', 'نعم', 'ايوه', 'اه', 'active', 'نشط', 'مفعل' => 1,
                '0', 'false', 'no', 'لا', 'inactive', 'stopped', 'غير نشط', 'موقوف', 'متوقف', 'غير مفعل' => 0,
                default => null,
            },
            FieldKind::DATE => $this->day($text),
            FieldKind::MONTH_DAY => preg_match('/^\d{2}-\d{2}$/', $text) ? $text : (substr((string) $this->day($text), 5) ?: null),
            FieldKind::CHOICE => $this->choice($field, $text, $said),
            FieldKind::LOOKUP => $pick($text),
            FieldKind::LOOKUPS => $this->chosen($given, $said)->map(fn (string $name) => $pick($name))->filter()->map(fn ($id) => (string) $id)->unique()->sort()->values()->all(),
            default => Words::asWritten($text, $said),
        };

        if (($value === null || $value === []) && count($needs) === $before) {
            $needs[] = $this->question($field, $params, $viewer);
        }

        return $value;
    }

    /**
     * The model likes to take all the choices it was shown. Of several only the ones that the user wrote
     * count, unless they asked for all.
     *
     * @return Collection<int, string>
     */
    private function chosen(mixed $given, string $said): Collection
    {
        $names = collect(is_array($given) ? $given : preg_split('/\s*[,،]\s*/u', (string) $given))->filter(fn ($name) => is_string($name) && $name !== '');
        $said = Words::plain($said);
        $words = fn (string $name) => array_filter(explode(' ', Words::plain($name)), fn (string $word) => mb_strlen($word) > 2);
        // "فرع جدة" is not said by writing "فرع الرياض".
        $shared = $names->flatMap($words)->countBy()->filter(fn (int $count) => $count === $names->count())->keys()->all();
        $isSaid = fn (string $name) => Str::contains($said, array_diff($words($name), $shared) ?: $words($name));

        return $names->count() < 2 || preg_match('/(^|\s)(ال)?(كل|كلهم|جميع|اتنين|اثنين|all|both)(\s|$)/u', $said) ? $names : $names->filter($isSaid)->values();
    }

    private function day(string $text): ?string
    {
        try {
            $day = Day::resolve(Words::plain($text));

            return preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) && checkdate((int) substr($day, 5, 2), (int) substr($day, 8), (int) substr($day, 0, 4)) ? $day : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function choice(Field $field, string $text, string $said): ?string
    {
        // "active": false
        $text = in_array('inactive', $field->options, true) ? ['0' => 'inactive', 'false' => 'inactive', '1' => 'active', 'true' => 'active'][$text] ?? $text : $text;
        // "Stop the project" where "inactive" is something else.
        $stops = preg_match('/(^|\s)[وف]?([انتي]?وقف\p{L}{0,2}|stop|pause)(\s|$)/u', Words::plain(Str::afterLast($said, "\n"))) === 1;
        $text = $stops && $text === 'inactive' && in_array('stopped', $field->options, true) ? 'stopped' : $text;
        // "publishing": true
        $text = $text === '1' && in_array('published', $field->options, true) ? 'published' : $text;
        foreach ($field->options as $value => $label) {
            $names = [(string) $value, $label, ...array_map(fn (string $locale) => __("assistant_records.option.{$label}", locale: $locale), ['ar', 'en'])];
            if (in_array(Words::plain($text), array_map(Words::plain(...), $names), true)) {
                return (string) $value;
            }
        }

        return null;
    }

    /**
     * The same rules as the screen, in one answer.
     *
     * @param  array<string, mixed>  $sent
     * @param  list<string|null>  $asked  the param of each of $needs
     * @param  list<string>  $needs
     */
    private function validate(Record $record, string $action, string $endpoint, array $sent, array &$asked, Viewer $viewer, array &$needs): void
    {
        $fields = Arr::keyBy($record->fields, fn (Field $field) => $field->param);
        $labels = array_map(fn (Field $field) => $field->isOffered() || Lang::has("assistant_records.field.{$field->name}") ? $field->label() : $field->param, $fields);

        $inRow = $action === 'add' && $record->rows !== null ? "{$record->rows}.0." : '';

        $errors = $this->screen->errors($endpoint, $record->body($action, $sent), [...$labels, ...Arr::prependKeysWith($labels, $inRow)]);
        foreach ($errors->messages() as $param => $messages) {
            $param = Str::chopStart($param, $inRow);
            $field = $fields[$param] ?? $fields[preg_replace('/\.(\d+|ar)(\..*)?$/', '', $param)] ?? $fields["{$param}.ar"] ?? null;
            if (in_array($field?->param, $asked, true)) {
                continue;
            }
            // Its choices are known only after the one it follows.
            if ($field?->lookup !== null && $field->follows !== null && blank($sent[$field->follows] ?? null)
                && (in_array($field->follows, $asked, true) || $errors->has($inRow.$field->follows))) {
                continue;
            }
            $asked[] = $field?->param;
            $needs[] = $field?->isOffered() && blank($sent[$field->param] ?? null) ? $this->question($field, $sent, $viewer) : $messages[0];
        }
    }

    /** @param  array<string, mixed>  $params */
    private function question(Field $field, array $params, Viewer $viewer): string
    {
        $needs = [];
        match ($field->kind) {
            FieldKind::LOOKUP, FieldKind::LOOKUPS => Picker::pick($field->lookup->names($viewer, $params, null), null, $field->label(), $needs),
            FieldKind::CHOICE => $needs[] = __('assistant.need.choose', [
                'label' => $field->label(),
                'choices' => Words::join(array_map(fn (string $label) => __("assistant_records.option.{$label}"), $field->options)),
            ]),
            default => $needs[] = $field->label(),
        };

        // Nothing is added when there is one choice only.
        return $needs[0] ?? __('assistant.need.choose', [
            'label' => $field->label(), 'choices' => $field->lookup->names($viewer, $params, null)->first(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $params
     *
     * @throws NotReady when the route refuses this user
     */
    public function assertOpen(Record $record, string $action, string $endpoint, array $params): void
    {
        throw_unless($this->screen->mayCall($endpoint, $params), new NotReady(__('assistant.no_permission_to', [
            'action' => __("assistant_records.action.{$action}", ['type' => $record->label()]),
        ])));
    }

    private function assertAllowed(Record $record, Field $field): void
    {
        $permissions = $this->permissions->toSet($field, $record);

        throw_unless($permissions === [] || $this->check->allows($permissions), new NotReady(__('assistant.no_permission_to', [
            'action' => __('assistant_records.action.edit', ['type' => $field->label()]),
        ])));
    }

    private function differs(mixed $new, mixed $old): bool
    {
        return is_array($new) || is_array($old) ? (array) $new != (array) $old : (string) $new !== (string) $old;
    }

    /** @return list<string> */
    private function inUrl(string $endpoint): array
    {
        preg_match_all('/\{([^}]+)\}/', $endpoint, $found);

        return array_diff($found[1], ['id']);
    }
}

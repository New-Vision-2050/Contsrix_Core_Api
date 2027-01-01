<?php

declare(strict_types=1);

namespace Modules\Assistant\Profiles;

use App\Support\Permission\PermissionCheck;
use Illuminate\Support\Arr;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Enums\FieldKind;
use Modules\Assistant\Exceptions\NothingToChange;
use Modules\Assistant\Exceptions\NotReady;
use Modules\Assistant\Records\Field;
use Modules\Assistant\Records\Record;
use Modules\Assistant\Services\RecordForm;
use Modules\Assistant\Services\ScreenRequest;
use Modules\Assistant\Support\Picker;
use Modules\CompanyUser\Rules\ArabicThreeWords;
use Modules\User\Models\User;

/**
 * What one file says about one employee, as the requests that their profile screen would send. A value that
 * the user may not save, or that is not clear, is left out and named. The rest goes on.
 */
class Filler
{
    public function __construct(
        private readonly Sections $sections,
        private readonly RecordForm $form,
        private readonly ScreenRequest $screen,
        private readonly PermissionCheck $permissions,
    ) {}

    /**
     * @param  array<string, array<string|int, mixed>>  $data  section => field => value, or a list of those
     * @param  list<string>  $without  sections that the user wants to leave alone
     * @return array{lines: list<array<string, string>>, notes: list<string>, refused: list<string>, requests: list<array<string, mixed>>}
     */
    public function fill(User $employee, array $data, string $said, Viewer $viewer, array $without = []): array
    {
        $result = ['lines' => [], 'notes' => [], 'refused' => [], 'requests' => []];
        $isOwn = (string) $employee->id === (string) $viewer->user->id;

        foreach ($this->sections->all() as $key => $section) {
            $entries = array_values(array_filter(array_map(
                fn (array $values) => array_filter($values, fn (mixed $value) => ! Values::isEmpty($value)),
                $section->isList() ? ($data[$key] ?? []) : [$data[$key] ?? []],
            )));
            if ($entries === [] || in_array($key, $without, true)) {
                continue;
            }
            if (($isOwn && ! $section->isOwn) || ! $this->isAllowed($section, $employee)) {
                $result['refused'][] = $section->label();

                continue;
            }
            foreach ($entries as $values) {
                $this->add($result, $section, $employee, $values, $said, $viewer);
            }
        }

        return $result;
    }

    /** The screen asks for a permission of its own, and the route behind it can ask for another. */
    private function isAllowed(Section $section, User $employee): bool
    {
        $record = $section->record($employee);
        $ofRoute = $this->screen->permissions(current($record->routes));

        return $this->permissions->allowsAny([$section->permission]) && ($ofRoute === [] || $this->permissions->allowsAny($ofRoute));
    }

    /**
     * @param  array{lines: list<array<string, string>>, notes: list<string>, refused: list<string>, requests: list<array<string, mixed>>}  $result
     * @param  array<string, mixed>  $values
     */
    private function add(array &$result, Section $section, User $employee, array $values, string $said, Viewer $viewer): void
    {
        $record = $section->record($employee);
        $fields = Arr::keyBy($record->fields, fn (Field $field) => $field->name);
        $note = function (string $text) use (&$result, $section) {
            $result['notes'][] = "{$section->label()}: {$text}";
        };
        $values = $this->clean($section, $employee, $values, $fields, $viewer, $note);

        $model = $section->isList() ? null : $employee;
        $endpoint = current($record->routes);
        $filled = null;
        // Each round leaves out at least one value, so it ends.
        while ($filled === null && $values !== []) {
            try {
                $filled = $this->form->fill($record, $endpoint, $model, $values, $viewer, $said);
            } catch (NothingToChange) {
                return;
            } catch (NotReady $e) {
                $wrong = $this->wrongIn($e, $values, $fields);
                if ($wrong === [] || $section->isList()) {
                    $note($this->explain($section, $e, $values, $fields));

                    return;
                }
                foreach ($wrong as $name => $problem) {
                    $note($problem);
                }
                $values = array_diff_key($values, $wrong);
            }
        }
        if ($filled === null || $filled['params'] === null) {
            return;
        }

        if ($section->isList()) {
            if ($section->isThere($employee, $filled['params'])) {
                return;
            }
            $result['lines'][] = [
                'label' => __('assistant_profile.new', ['section' => $section->label()]),
                'value' => implode('، ', array_map(fn (array $line) => $line['value'], $filled['lines'])),
            ];
        } else {
            // The first line only names the record.
            foreach (array_slice($filled['lines'], 1) as $line) {
                $isShort = in_array($line['label'], [__('assistant_records.field.number'), __('assistant_records.field.start_date'), __('assistant_records.field.end_date')], true);
                $result['lines'][] = $isShort ? [...$line, 'label' => "{$section->label()}: {$line['label']}"] : $line;
            }
        }
        $result['requests'][] = ['section' => $section->key, 'to' => RecordForm::url($endpoint, (string) $employee->id, $filled['params']), 'params' => $filled['params']];
    }

    /**
     * From what is written to what the screen takes.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, Field>  $fields
     * @param  callable(string): void  $note
     * @return array<string, string>
     */
    private function clean(Section $section, User $employee, array $values, array $fields, Viewer $viewer, callable $note): array
    {
        $clean = [];
        if ($section->key === 'qualification' && ! isset($values['specialization']) && ($parts = Values::degree((string) ($values['degree'] ?? ''))) !== null) {
            [$values['degree'], $values['specialization']] = $parts;
        }
        foreach ($values as $name => $value) {
            $field = $fields[$name] ?? null;
            if ($field === null) {
                continue;
            }
            $text = Values::tidy((string) $value);
            $read = match (true) {
                $field->kind === FieldKind::DATE => $this->day($field, $text, $note),
                $name === 'nationality' => Values::country($text),
                $name === 'sex' => Values::sex($text),
                $name === 'salary', $field->kind === FieldKind::NUMBER && $name !== 'grade' => Values::amount($text),
                $name === 'grade' => Values::grade($text),
                in_array($name, ['contract_duration', 'notice_period', 'probation_period'], true) => $this->length($name, $text, $clean),
                $name === 'iban' => Values::iban($text),
                $name === 'salary_period' => preg_replace('/ا$/u', '', Values::flat($text)),
                $section->key === 'social' => preg_replace('#^(?=(?:[\w-]+\.)+[a-z]{2,}/)#i', 'https://', $text),
                $name === 'number' && $section->key !== 'certificate' => preg_replace('/\s+/', '', $text),
                $name === 'marital_status' => in_array(Values::flat($text), ['متزوج', 'متزوجه', 'married'], true) ? $this->married(true) : $this->married(false, $text),
                $name === 'degree' => in_array(Values::flat($text), ['بكالوريوس', 'بكالريوس', 'bachelor', 'bachelors', "bachelor's", 'bachelor degree', "bachelor's degree", 'جامعي', 'bsc', 'ba'], true) ? __('assistant_profile.bachelor') : $text,
                default => $text,
            };
            if ($read === null) {
                $note(__('assistant_profile.unclear', ['field' => $field->label(), 'value' => $text]));

                continue;
            }
            $clean[$name] = $field->kind === FieldKind::LOOKUP ? $this->inThisLanguage($field, $read, $viewer) : $read;
        }

        // The card of the employee is not renamed to a shorter name, or to another spelling of the same one.
        if (isset($clean['name']) && $section->key === 'personal'
            && (! (new ArabicThreeWords)->passes('name', $clean['name']) || Values::flat($clean['name']) === Values::flat((string) $employee->name))) {
            unset($clean['name']);
        }

        return $clean;
    }

    /** @param  callable(string): void  $note */
    private function day(Field $field, string $text, callable $note): ?string
    {
        [$day, $isWhole] = Values::date($text, $field->name === 'to') ?? [null, true];
        if (! $isWhole) {
            $note(__('assistant_profile.part_of_date', ['field' => $field->label(), 'value' => $text, 'day' => $day]));
        }

        return $day;
    }

    /** @param  array<string, string>  $clean  gets the unit */
    private function length(string $name, string $text, array &$clean): ?string
    {
        [$number, $unit] = Values::length($text) ?? [null, null];
        if ($unit === null) {
            return null;
        }
        $clean["{$name}_unit"] = $unit;

        return $number;
    }

    private function married(bool $isMarried, string $text = ''): ?string
    {
        return match (true) {
            $isMarried => __('assistant_profile.married'),
            in_array(Values::flat($text), ['اعزب', 'عزباء', 'غير متزوج', 'غير متزوجه', 'انسه', 'single', 'unmarried', 'not married'], true) => __('assistant_profile.single'),
            default => null,
        };
    }

    /** The lists of the system are in two languages, and a file is in either of them. */
    private function inThisLanguage(Field $field, string $wanted, Viewer $viewer): string
    {
        $here = app()->getLocale();
        foreach ([$here, $here === 'ar' ? 'en' : 'ar'] as $locale) {
            app()->setLocale($locale);
            try {
                $unused = [];
                $id = Picker::pick($field->lookup->names($viewer, [], $wanted), $wanted, '', $unused);
            } finally {
                app()->setLocale($here);
            }
            if ($id !== null) {
                return $field->lookup->titleOf($field->lookup->find($viewer, $id));
            }
        }

        return $wanted;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, Field>  $fields
     * @return array<string, string> name of a value that was given => why it can't be saved
     */
    private function wrongIn(NotReady $e, array $values, array $fields): array
    {
        $wrong = [];
        foreach ($e->problems as [$param, $problem]) {
            $field = Arr::first($fields, fn (Field $field) => $field->param === $param);
            if ($field !== null && isset($values[$field->name])) {
                $wrong[$field->name] = $this->say($field, $problem, (string) $values[$field->name]);
            }
        }

        return $wrong;
    }

    /**
     * Nothing of it can be saved.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, Field>  $fields
     */
    private function explain(Section $section, NotReady $e, array $values, array $fields): string
    {
        $params = array_column($e->problems, 0);
        if ($section->key === 'personal' && in_array('name', $params, true)) {
            return __('assistant_profile.three_words');
        }
        $missing = $problems = [];
        foreach ($e->problems as [$param, $problem]) {
            $field = Arr::first($fields, fn (Field $field) => $field->param === $param);
            // It comes from another value, which is the one to name.
            if ($field !== null && ! isset($values[$field->name]) && $field->default !== null && count($e->problems) > 1) {
                continue;
            }
            if ($field?->isOffered() && ! isset($values[$field->name])) {
                $missing[] = $field->label();
            } else {
                $problems[] = $field === null ? $problem : $this->say($field, $problem, (string) ($values[$field->name] ?? ''));
            }
        }
        $name = $section->isList() ? ' «'.mb_strimwidth(implode('، ', array_slice($values, 0, 2)), 0, 60, '…').'»' : '';

        return implode(' ', array_filter([
            __('assistant_profile.not_saved', ['name' => $name]),
            $missing === [] ? null : __('assistant_profile.missing', ['fields' => implode('، ', $missing)]),
            ...$problems,
        ])) ?: $e->getMessage();
    }

    private function say(Field $field, string $problem, string $value): string
    {
        return match (true) {
            $problem === $field->label() => __('assistant_profile.unclear', ['field' => $field->label(), 'value' => $value]),
            $field->lookup !== null => __('assistant_profile.not_in_list', ['field' => $field->label(), 'value' => $value]),
            default => "{$problem} («{$value}»)",
        };
    }

    /** @param  array<string, mixed>  $params */
    public function save(string $to, array $params): void
    {
        $this->screen->send($to, $params);
    }

    public function label(string $section): string
    {
        return $this->sections->all()[$section]->label();
    }
}

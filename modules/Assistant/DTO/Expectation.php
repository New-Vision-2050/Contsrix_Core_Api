<?php

declare(strict_types=1);

namespace Modules\Assistant\DTO;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Modules\Assistant\Profiles\Values;
use Modules\Assistant\Support\Day;
use Modules\Assistant\Support\Sounds;
use Modules\Assistant\Support\Words;

/**
 * What one message of a written chat has to lead to:
 *
 *     get_attendance: day=today; status=late/absent; employee_name!
 *     edit client: of=محمود السيد; phone=0554440000; outcome=proposed; press
 *     none        the model calls no tool
 *     notcard     there is nothing to confirm
 *
 * "one && other" is two things asked for in one message: both have to be called, in any order.
 * "a/b" is either of them, "key!" is a value that must not be there, and {+1 day} is a date.
 */
final readonly class Expectation
{
    /** @param  array<string, list<string>|null>  $values  null: must not be there */
    private function __construct(
        public string $tool,
        public ?string $action,
        public array $values,
        public bool $isPressed,
        public ?self $and = null,
    ) {}

    public static function read(string $line): self
    {
        [$line, $other] = [...explode(' && ', $line, 2), null];
        $line = preg_replace_callback('/\{([^}]+)\}/', fn (array $found) => Carbon::parse($found[1])->toDateString(), $line);
        [$tool, $rest] = [...explode(':', $line, 2), ''];
        $words = explode(' ', trim($tool));
        $values = [];
        $isPressed = false;
        foreach (array_filter(array_map(trim(...), explode(';', $rest))) as $part) {
            if ($part === 'press') {
                $isPressed = true;
            } elseif (str_ends_with($part, '!') && ! str_contains($part, '=')) {
                $values[rtrim($part, '!')] = null;
            } else {
                [$key, $wanted] = explode('=', $part, 2);
                $values[$key] = str_contains($wanted, '://') ? [$wanted] : explode('/', $wanted);
            }
        }

        return new self(count($words) === 2 ? $words[1] : $words[0], count($words) === 2 ? $words[0] : null, $values, $isPressed, $other === null ? null : self::read($other));
    }

    /**
     * @param  list<array{tool: string, arguments: array<string, mixed>, outcome: string, shown?: string}>  $calls
     * @return string|null what is wrong
     */
    public function missedIn(array $calls, bool $hasCard, string $said = ''): ?string
    {
        if ($this->and !== null) {
            $alone = new self($this->tool, $this->action, $this->values, $this->isPressed);
            // A third one is the "and" of the second, and looks at all of the calls again.
            $missed = fn (self $one) => $one->and !== null ? $one->missedIn($calls, $hasCard, $said) !== null : Arr::first($calls, fn (array $call) => $one->missedIn([$call], $hasCard, $said) === null) === null;

            return match (true) {
                $missed($alone) => 'not done: '.trim("{$this->action} {$this->tool}"),
                $missed($this->and) => 'not done: '.trim("{$this->and->action} {$this->and->tool}"),
                default => null,
            };
        }
        if ($this->tool === 'none') {
            return $calls === [] ? null : 'called '.$calls[0]['tool'];
        }
        if (in_array($this->tool, ['notcard', 'unsupported'], true)) {
            return $hasCard ? 'made a card' : null;
        }
        $call = Arr::last($calls);
        if ($call === null) {
            return in_array('none', $this->values['outcome'] ?? [], true) ? null : 'called nothing';
        }

        $given = $call['arguments'];
        if ($this->action !== null) {
            if ($call['tool'] !== 'change_record' || ($given['action'] ?? null) !== $this->action || ($given['type'] ?? null) !== $this->tool) {
                return 'called '.trim("{$call['tool']} ".($given['action'] ?? '').' '.($given['type'] ?? ''));
            }
            $given = [...(array) ($given['values'] ?? []), 'of' => $given['name'] ?? null];
        } elseif ($call['tool'] !== $this->tool) {
            return "called {$call['tool']}";
        }

        $given['outcome'] = $call['outcome'];
        foreach ($this->values as $key => $wanted) {
            $value = $given[$key] ?? null;
            // The server writes a name as the user did.
            $value = is_string($value) && $said !== '' ? Words::asWritten($value, $said) : $value;
            $text = is_bool($value) ? ($value ? 'true' : 'false') : implode(' ', Arr::flatten([$value]));
            $isRight = $wanted === null ? $text === '' : Arr::first($wanted, fn (string $one) => self::isSame($one, $text)) !== null;
            // "ra2ed el salem": the server finds a name by its sound.
            if (! $isRight && $wanted !== null && in_array($key, ['name', 'employee_name', 'manager_name'], true) && $text !== '') {
                $isRight = Sounds::like(collect($wanted), $text)->isNotEmpty();
            }
            // The server found it in the message itself.
            if (! $isRight && $wanted !== null && $text === '' && $key !== 'outcome') {
                $isRight = Arr::first($wanted, fn (string $one) => self::isSame($one, $call['shown'] ?? '') || (is_numeric($one) && in_array($one, explode(' ', $call['shown'] ?? ''), true))) !== null;
            }
            // The server found the one that was meant: the card names it.
            if (! $isRight && $wanted !== null && $key === 'of' && isset($call['shown'])) {
                $isRight = Arr::first($wanted, fn (string $one) => str_contains(Words::plain($call['shown']), Words::plain($one))) !== null;
            }
            // "end_date" for the last day of a coupon: the card says it in words.
            if (! $isRight && $wanted !== null && isset($call['shown'])) {
                $isRight = Arr::first($wanted, fn (string $one) => preg_match('/^\d{4}-\d{2}-\d{2}$/', Day::resolve($one)) === 1 && str_contains($call['shown'], CarbonImmutable::parse(Day::resolve($one))->locale('ar')->isoFormat('dddd D MMMM YYYY'))) !== null;
            }
            // "inactive" for a project that is to be stopped, or for a brand: the card says what it became.
            if (! $isRight && $wanted !== null && in_array($key, ['status', 'active'], true) && isset($call['shown'])) {
                $label = fn (string $one) => __(['true' => 'assistant_records.yes', 'false' => 'assistant_records.no'][$one] ?? "assistant_records.option.{$one}", locale: 'ar');
                $isRight = Arr::first($wanted, fn (string $one) => str_ends_with(trim($call['shown']), $label($one))) !== null;
            }
            if (! $isRight) {
                return "{$key} is «{$text}»".($wanted === null ? '' : ' and not «'.implode('/', $wanted).'»');
            }
        }

        return null;
    }

    private static function isSame(string $wanted, string $given): bool
    {
        if ($wanted === '!') {
            return $given === '';
        }
        $day = Day::resolve($wanted);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
            return Day::resolve(Values::flat($given)) === $day;
        }
        if (preg_match('/^0?5\d{8}$/', $wanted)) {
            return substr(preg_replace('/\D/', '', Values::tidy($given)), -9) === substr($wanted, -9);
        }
        if (is_numeric($wanted) || in_array($wanted, ['true', 'false'], true)) {
            return is_numeric($wanted) && is_numeric($given) ? (float) $wanted === (float) $given : in_array($given, $wanted === 'true' ? ['true', '1'] : ['false', '0', $wanted], true);
        }
        [$wanted, $given] = array_map(fn (string $text) => preg_replace('/[^\p{L}\p{N}]+/u', ' ', Values::flat($text)), [$wanted, $given]);

        [$wanted, $given] = array_map(fn (string $text) => implode(' ', array_map(Words::bare(...), explode(' ', trim($text)))), [$wanted, $given]);

        // "الياسمين" will do for "مجمع الياسمين": the server finds the one they mean.
        // So it does without the "and" in "and Layla".
        return $given !== '' && (Str::contains(" {$given} ", " {$wanted} ") || str_contains(" {$wanted} ", " {$given} ") || Words::withoutAnd($given) === $wanted);
    }
}

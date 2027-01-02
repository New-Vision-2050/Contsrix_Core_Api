<?php

declare(strict_types=1);

namespace Modules\Assistant\Support;

use Illuminate\Support\Collection;

/** Finds the record a person means by its name. It never guesses between two. */
final class Picker
{
    public const SHOWN = 12;

    /**
     * @param  Collection<int|string, string|null>  $names  id => name
     * @param  list<string>  $needs  gets a sentence when the name is missing, unknown or unclear
     */
    public static function pick(Collection $names, ?string $wanted, string $label, array &$needs): int|string|null
    {
        $names = $names->filter(filled(...));
        $matches = self::matches($names, $wanted);
        // "The coupon Summer" is the one that is called "Summer", and "and Summer" is too.
        foreach ([Words::withoutKind($wanted, $label), Words::withoutAnd($wanted), Words::withoutVerb($wanted)] as $short) {
            if ($matches->isEmpty() && filled($short) && ($found = self::matches($names, $short))->isNotEmpty()) {
                [$wanted, $matches] = [$short, $found];
            }
        }
        if ($matches->isEmpty()) {
            // A woman is "مهندسة موقع", and the job title is there as "مهندس موقع". Only the same words will do.
            $matches = $names->filter(fn (string $name) => filled($wanted) && self::ofWork($name) === self::ofWork($wanted));
            $wanted = $matches->count() === 1 ? $matches->first() : $wanted;
        }
        $matches = $matches->isEmpty() ? Sounds::like($names, $wanted) : $matches;
        if ($matches->isEmpty()) {
            // "رائد السالم فيفيق": the whole name is there, and a word that was written wrong is stuck to it.
            $matches = $names->filter(fn (string $name) => str_contains(trim(Words::plain($name)), ' ') && str_starts_with(Words::plain($wanted).' ', trim(Words::plain($name)).' '));
            $wanted = $matches->count() === 1 ? $matches->first() : $wanted;
        }
        $exact = $matches->filter(fn (string $name) => Words::plain($name) === Words::plain($wanted));
        if ($exact->count() === 1 || $matches->count() === 1) {
            return ($exact->count() === 1 ? $exact : $matches)->keys()->first();
        }

        if ($names->isEmpty()) {
            $needs[] = __('assistant.need.none_yet', ['label' => $label]);

            return null;
        }

        $choices = $matches->isEmpty() ? $names : $matches;
        $needs[] = __('assistant.need.'.match (true) {
            blank($wanted) => 'choose',
            $matches->isEmpty() => 'unknown',
            $matches->unique()->count() === 1 => 'same_name',
            default => 'several',
        }, [
            'label' => $label,
            'wanted' => $wanted,
            'choices' => Words::join($choices->unique()->take(self::SHOWN)->all()).($choices->count() > self::SHOWN ? '…' : ''),
        ]);

        return null;
    }

    private static function ofWork(string $name): string
    {
        return preg_replace('/(?<=\p{L}{3})ه(?=\s|$)/u', '', implode(' ', array_map(Words::bare(...), preg_split('/\s+/u', trim($name)))));
    }

    /**
     * @param  Collection<int|string, string>  $names
     * @return Collection<int|string, string> those with every word of it
     */
    public static function matches(Collection $names, ?string $wanted): Collection
    {
        $words = preg_split('/\s+/u', Words::plain($wanted), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $with = fn (array $words) => $names->filter(fn (string $name) => collect($words)->every(fn (string $word) => str_contains(Words::plain($name), $word)));
        $found = $with($words);

        // "الشاشة الذكية" is the one called "شاشة ذكية".
        return $found->isEmpty() ? $with(array_map(Words::bare(...), $words)) : $found;
    }
}

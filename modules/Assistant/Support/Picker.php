<?php

declare(strict_types=1);

namespace Modules\Assistant\Support;

use Illuminate\Support\Collection;

/** Finds the record a person means by its name. It never guesses between two. */
final class Picker
{
    private const SHOWN = 12;

    /**
     * @param  Collection<int|string, string|null>  $names  id => name
     * @param  list<string>  $needs  gets a sentence when the name is missing, unknown or unclear
     */
    public static function pick(Collection $names, ?string $wanted, string $label, array &$needs): int|string|null
    {
        $names = $names->filter(filled(...));
        $words = preg_split('/\s+/u', Words::plain($wanted), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $matches = $words === [] ? $names : $names->filter(
            fn (string $name) => collect($words)->every(fn (string $word) => str_contains(Words::plain($name), $word)),
        );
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
            $words === [] => 'choose',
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
}

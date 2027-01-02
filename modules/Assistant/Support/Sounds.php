<?php

declare(strict_types=1);

namespace Modules\Assistant\Support;

use Illuminate\Support\Collection;

/**
 * Names that are written another way than they are saved: "youssef haddad" for "يوسف حداد", "philips" for
 * "فيليبس", or one letter wrong. It is asked only when nothing has the name as it is written.
 */
final class Sounds
{
    /** What an Arabic letter sounds like. Vowels, which Latin letters write as they please, are left out. */
    private const ARABIC = [
        'ب' => 'b', 'پ' => 'b', 'ت' => 't', 'ط' => 't', 'ث' => 's', 'ج' => 'g', 'ح' => 'h', 'خ' => 'x', 'د' => 'd', 'ض' => 'd', 'ذ' => 'z', 'ر' => 'r', 'ز' => 'z', 'ظ' => 'z',
        'س' => 's', 'ص' => 's', 'ش' => 'c', 'غ' => 'j', 'ف' => 'f', 'ڤ' => 'f', 'ق' => 'k', 'ك' => 'k', 'گ' => 'g', 'ل' => 'l', 'م' => 'm', 'ن' => 'n', 'ه' => 'h',
    ];

    private const LATIN = [
        'tch' => 'c', 'sch' => 'c', "3'" => 'j', 'sh' => 'c', 'ch' => 'c', 'kh' => 'x', 'gh' => 'j', 'th' => 's', 'dh' => 'z', 'ph' => 'f', 'ck' => 'k',
        '5' => 'x', '7' => 'h', '8' => 'j', '9' => 's', '6' => 't', '4' => 'c', 'j' => 'g', 'p' => 'b', 'v' => 'f', 'q' => 'k', 'c' => 'k', 'x' => 'ks',
    ];

    /** Shorter than this a wrong letter makes another name. */
    private const LONG = 5;

    /**
     * @param  Collection<int|string, string>  $names
     * @return Collection<int|string, string> those that every word of it may stand for
     */
    public static function like(Collection $names, ?string $wanted): Collection
    {
        $words = self::words($wanted);
        if ($words === []) {
            return collect();
        }

        return $names->filter(function (?string $name) use ($words) {
            $own = self::words($name);
            foreach ($words as $word) {
                $found = array_filter($own, fn (string $one) => self::isAlike($word, $one));
                if ($found === []) {
                    return false;
                }
                unset($own[array_key_first($found)]);
            }

            return true;
        });
    }

    private static function isAlike(string $one, string $other): bool
    {
        $inLatin = fn (string $word) => preg_match('/[a-z]/', $word) === 1;
        if ($inLatin($one) !== $inLatin($other)) {
            $sound = self::of($one);

            return strlen($sound) > 1 && $sound === self::of($other);
        }
        $letters = [mb_str_split($one), mb_str_split($other)];

        return $one === $other || (min(array_map(count(...), $letters)) >= self::LONG && self::isOneLetterOff(...$letters));
    }

    /**
     * One letter more, less, other, or two that changed places.
     *
     * @param  list<string>  $one
     * @param  list<string>  $other
     */
    private static function isOneLetterOff(array $one, array $other): bool
    {
        if (abs(count($one) - count($other)) > 1) {
            return false;
        }
        for ($start = 0; isset($one[$start], $other[$start]) && $one[$start] === $other[$start]; $start++);
        [$one, $other] = [array_slice($one, $start), array_slice($other, $start)];
        while ($one !== [] && $other !== [] && end($one) === end($other)) {
            array_pop($one);
            array_pop($other);
        }

        return max(count($one), count($other)) < 2 || (count($one) === 2 && $one === array_reverse($other));
    }

    private static function of(string $word): string
    {
        $word = preg_replace('/(.)\1+/u', '$1', $word);
        $sound = preg_match('/[a-z]/', $word)
            // At the end of a word it only says "a": "sara" and "sarah".
            ? preg_replace('/[^b-df-hj-np-tv-xz]|w|y/', '', strtr(preg_replace('/(?<=a)h$/', '', $word), self::LATIN))
            : implode('', array_map(fn (string $letter) => self::ARABIC[$letter] ?? '', mb_str_split(preg_replace('/ه$/u', '', $word))));

        return $sound;
    }

    /** @return list<string> */
    private static function words(?string $text): array
    {
        $words = preg_split("/[^\p{L}\p{N}']+/u", Words::plain($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_map(fn (string $word) => preg_replace('/^(?:el|al|il)(?=[a-z0-9]{3})/', '', Words::bare($word)), $words);

        return array_values(array_filter($words, fn (string $word) => ! in_array($word, ['', 'el', 'al', 'il', 'l', 'the'], true)));
    }
}

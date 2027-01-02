<?php

declare(strict_types=1);

namespace Modules\Assistant\Support;

/** Numbers that were said or written as words: "الف ومية" is 1100. Small models get these wrong. */
final class Spoken
{
    private const DIGITS = [
        'صفر' => 0, 'واحد' => 1, 'واحده' => 1, 'اتنين' => 2, 'اثنين' => 2, 'اثنان' => 2, 'تنين' => 2, 'تلاته' => 3, 'تلات' => 3, 'ثلاثه' => 3, 'ثلاث' => 3,
        'اربعه' => 4, 'اربع' => 4, 'خمسه' => 5, 'خمس' => 5, 'سته' => 6, 'سبعه' => 7, 'سبع' => 7, 'تمانيه' => 8, 'تمنيه' => 8, 'تمان' => 8, 'تمن' => 8, 'ثمانيه' => 8, 'ثمان' => 8, 'ثماني' => 8,
        'تسعه' => 9, 'تسع' => 9,
    ];

    private const NUMBERS = self::DIGITS + [
        'عشره' => 10, 'عشر' => 10, 'حداشر' => 11, 'اتناشر' => 12, 'تلتاشر' => 13, 'اربعتاشر' => 14, 'خمستاشر' => 15, 'ستاشر' => 16, 'سبعتاشر' => 17, 'تمنتاشر' => 18, 'تسعتاشر' => 19,
        'عشرين' => 20, 'عشرون' => 20, 'تلاتين' => 30, 'ثلاثين' => 30, 'ثلاثون' => 30, 'اربعين' => 40, 'اربعون' => 40, 'خمسين' => 50, 'خمسون' => 50, 'ستين' => 60, 'ستون' => 60,
        'سبعين' => 70, 'سبعون' => 70, 'تمانين' => 80, 'ثمانين' => 80, 'ثمانون' => 80, 'تسعين' => 90, 'تسعون' => 90,
        'ميه' => 100, 'مايه' => 100, 'مائه' => 100, 'مئه' => 100, 'ميتين' => 200, 'متين' => 200, 'ميتان' => 200, 'مئتين' => 200, 'مائتين' => 200,
    ];

    /** "تلتمية", "ثلاثمائة": how each hundred starts when it is one word. */
    private const HUNDREDS = '/^(تلت|تلات|ثلاث|ربع|اربع|خمس|ست|سبع|تمن|تمان|ثمان|تسع)(ميه|مايه|مائه|مئه)$/u';

    private const SCALES = ['الف' => 1000, 'الفين' => 2000, 'الاف' => 1000, 'تلاف' => 1000, 'مليون' => 1000000, 'مليونين' => 2000000, 'ملايين' => 1000000];

    /** Too common as words to say that a number is meant. */
    private const ALSO_WORDS = ['واحد', 'واحده', 'اتنين', 'اثنين', 'تنين'];

    /** @return array<string, string> as it was written => the number. Digits read out one by one stay as they are, as in a phone number. */
    public static function numbers(string $text): array
    {
        $numbers = [];
        // "Half a million".
        $words = preg_replace_callback('/(?<!\p{L})(نص|نصف|ربع) (مليون|الف)(?!\p{L})/u', function (array $found) use (&$numbers) {
            $numbers[$found[0]] = (string) (self::SCALES[$found[2]] / ($found[1] === 'ربع' ? 4 : 2));

            return '-';
        }, preg_replace('/[^\p{L}\p{N}]+/u', ' ', Words::plain($text)));
        foreach (self::runs(preg_split('/\s+/u', $words, -1, PREG_SPLIT_NO_EMPTY)) as $run) {
            $written = implode(' ', $run);
            $digits = array_map(fn (string $word) => self::DIGITS[$word] ?? null, $run);
            if (count($run) >= 4 && ! in_array(null, $digits, true)) {
                $numbers[$written] = implode('', $digits);
            } elseif (! in_array(preg_replace('/^و(?=واحد|اتن|اثن|تن)/u', '', $written), self::ALSO_WORDS, true) && ($value = self::value($run)) !== null) {
                $numbers[$written] = (string) $value;
            }
        }

        return $numbers;
    }

    /**
     * @param  list<string>  $words
     * @return list<list<string>> number words that stand next to each other
     */
    private static function runs(array $words): array
    {
        $runs = [[]];
        foreach ($words as $word) {
            if (self::read($word) !== null || (self::isHalf($word) && end($runs) !== [])) {
                $runs[array_key_last($runs)][] = $word;
            } elseif (end($runs) !== []) {
                $runs[] = [];
            }
        }

        return array_values(array_filter($runs));
    }

    /** @param  list<string>  $run */
    private static function value(array $run): int|float|null
    {
        $total = $part = $scale = 0;
        foreach ($run as $index => $word) {
            if (self::isHalf($word)) {
                $total += ($part === 0 ? $scale : 1) / 2;

                continue;
            }
            [$value, $isScale, $isJoined] = self::read($word);
            if ($isScale) {
                $total += max($part, 1) * $value;
                [$part, $scale] = [0, $value];
            } elseif ($value === 100 && $part > 0 && $part < 10 && ! $isJoined) {
                $part *= 100;
            } elseif ($index > 0 && ! $isJoined) {
                // "Five six" is not one number.
                return null;
            } else {
                $part += $value;
            }
        }

        return $total + $part;
    }

    /** @return array{int, bool, bool}|null the value, if it multiplies what is before it, and if it came with an "and" */
    private static function read(string $word): ?array
    {
        foreach ([[$word, false], [preg_replace('/^و/u', '', $word), true]] as [$bare, $isJoined]) {
            if (isset(self::SCALES[$bare])) {
                return [self::SCALES[$bare], true, $isJoined];
            }
            if (isset(self::NUMBERS[$bare])) {
                return [self::NUMBERS[$bare], false, $isJoined];
            }
            if (preg_match(self::HUNDREDS, $bare, $found)) {
                return [100 * (['تلت' => 3, 'ربع' => 4, 'ست' => 6][$found[1]] ?? self::DIGITS[$found[1]]), false, $isJoined];
            }
        }

        return null;
    }

    private static function isHalf(string $word): bool
    {
        return in_array($word, ['ونص', 'ونصف'], true);
    }
}

<?php

declare(strict_types=1);

namespace Modules\Assistant\Support;

use Illuminate\Support\Str;

/** Names as the model writes them. */
final class Words
{
    public static function meanTheUser(?string $name): bool
    {
        return in_array(self::plain($name), ['me', 'my', 'mine', 'myself', 'انا', 'عندي', 'عليا', 'علي انا', 'ورايا', 'وراي', 'لي', 'ليا', 'بتاعتي', 'بتاعي', 'نفسي'], true);
    }

    /** @param  array<int|string, string|null>  $parts */
    public static function join(array $parts): string
    {
        return implode(app()->getLocale() === 'ar' ? '، ' : ', ', array_filter($parts, filled(...)));
    }

    /** Spellings that people mix up become one, and Arabic digits become 0-9. */
    public static function plain(?string $text): string
    {
        $text = preg_replace('/[\x{064B}-\x{0652}]/u', '', mb_strtolower(trim((string) $text)));
        // "امسححح": nobody writes three of one letter for its own sake.
        $text = preg_replace('/(?!\p{N})(\p{Arabic})\1{2,}/u', '$1', $text);
        $text = strtr($text, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ة' => 'ه', 'ى' => 'ي', 'ـ' => '']);

        return strtr($text, array_combine(mb_str_split('٠١٢٣٤٥٦٧٨٩'), range(0, 9)));
    }

    /** "كوبون خصم الصيف" without the word for what it is. Null when it doesn't start with that. */
    public static function withoutKind(?string $name, string $kind): ?string
    {
        [$first, $rest] = [...preg_split('/\s+/u', trim((string) $name), 2), ''];

        return $rest !== '' && self::bare($first) === self::bare(Str::before($kind, ' ')) ? $rest : null;
    }

    /** The user's own spelling of words that were found in the plain form of what they wrote. */
    public static function original(string $plain, string $said): string
    {
        // Not trim(): it goes by bytes, and would cut Arabic letters in half.
        $bare = fn (string $text) => preg_replace('/^[\s،,.؛:؟?!]+|[\s،,.؛:؟?!]+$/u', '', $text);
        $words = preg_split('/\s+/u', trim($said), -1, PREG_SPLIT_NO_EMPTY);
        $length = count(explode(' ', trim($plain)));
        for ($at = count($words) - $length; $at >= 0; $at--) {
            $written = $bare(implode(' ', array_slice($words, $at, $length)));
            if (self::plain($written) === $bare($plain)) {
                return $written;
            }
        }

        return $plain;
    }

    /** "ضم بدر العنزي" without the verb. Null when it doesn't start with one. */
    public static function withoutVerb(?string $name): ?string
    {
        return preg_match('/^(?:ضم|زيد|زود|ضيف|حط|دخل|انقل|نقل|عين|وقف|شيل|امسح|احذف|رجع|خلي|اخفاء|إخفاء|ايقاف|إيقاف|تعطيل|تفعيل|حذف|تعديل)\s+(\S{2}.*)$/us', trim((string) $name), $found) ? $found[1] : null;
    }

    /** "وليلى الشهري" without the "and". Null when it doesn't start with one. */
    public static function withoutAnd(?string $name): ?string
    {
        return preg_match('/^و(..+)/us', trim((string) $name), $found) ? $found[1] : null;
    }

    /** One word, plain and without "the". */
    public static function bare(string $word): string
    {
        return preg_replace('/^ال(?=..)/u', '', self::plain($word));
    }

    /** Without the hamza. */
    private static function loose(string $text): string
    {
        return strtr(self::plain($text), ['ئ' => 'ي', 'ؤ' => 'و', 'ء' => '']);
    }

    /** "وايل سمير" as the user wrote it, "وائل سمير": the model mixes up the seats of the hamza. */
    public static function asWritten(string $text, string $said): string
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', $said, -1, PREG_SPLIT_NO_EMPTY);
        $length = count(preg_split('/\s+/u', trim($text)));
        $wanted = self::loose($text);
        if (str_contains(self::plain($said), self::plain($text)) || ! preg_match('/\p{Arabic}/u', $text)) {
            return $text;
        }

        for ($at = 0; $at + $length <= count($words); $at++) {
            $written = implode(' ', array_slice($words, $at, $length));
            if (self::loose($written) === $wanted) {
                return $written;
            }
        }

        return $text;
    }

    /** The language to answer in: the one of the question. */
    public static function languageOf(string $text): string
    {
        return preg_match('/\p{Arabic}/u', $text) || Franco::read($text) !== null ? 'ar' : 'en';
    }

    /**
     * Each word on its own: "سامي الحربي" also finds "سامي محمد الحربي".
     *
     * @return list<string> LIKE patterns
     */
    public static function patterns(?string $text): array
    {
        $words = preg_split('/\s+/u', trim((string) $text), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_map(fn (string $word) => '%'.addcslashes(preg_replace('/^ال(?=..)/u', '', $word), '%_\\').'%', $words);
    }
}

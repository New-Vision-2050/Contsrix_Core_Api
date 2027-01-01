<?php

declare(strict_types=1);

namespace Modules\Assistant\Support;

/** Names as the model writes them. */
final class Words
{
    public static function meanTheUser(?string $name): bool
    {
        return in_array(trim((string) $name), ['me', 'أنا', 'انا'], true);
    }

    /** @param  array<int|string, string|null>  $parts */
    public static function join(array $parts): string
    {
        return implode(app()->getLocale() === 'ar' ? '، ' : ', ', array_filter($parts, filled(...)));
    }

    /** The language to answer in: the one of the question. */
    public static function languageOf(string $text): string
    {
        return preg_match('/\p{Arabic}/u', $text) ? 'ar' : 'en';
    }

    /**
     * Each word on its own: "سامي الحربي" also finds "سامي محمد الحربي".
     *
     * @return list<string> LIKE patterns
     */
    public static function patterns(?string $text): array
    {
        $words = preg_split('/\s+/u', trim((string) $text), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_map(fn (string $word) => '%'.addcslashes($word, '%_\\').'%', $words);
    }
}

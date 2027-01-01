<?php

declare(strict_types=1);

namespace Modules\Assistant\Profiles;

use IntlCalendar;
use Locale;
use Modules\Assistant\Support\Words;
use Modules\Country\Models\Country;

/** What people write in a file, as the screens take it. Anything that could mean two things stays as it is, and is asked about. */
final class Values
{
    private const MONTHS = [
        ['january', 'jan', 'يناير', 'كانون الثاني'], ['february', 'feb', 'فبراير', 'شباط'], ['march', 'mar', 'مارس', 'اذار'],
        ['april', 'apr', 'ابريل', 'نيسان'], ['may', 'مايو', 'ايار'], ['june', 'jun', 'يونيو', 'يونيه', 'حزيران'],
        ['july', 'jul', 'يوليو', 'يوليه', 'تموز'], ['august', 'aug', 'اغسطس', 'اب'], ['september', 'sep', 'sept', 'سبتمبر', 'ايلول'],
        ['october', 'oct', 'اكتوبر', 'تشرين الاول'], ['november', 'nov', 'نوفمبر', 'تشرين الثاني'], ['december', 'dec', 'ديسمبر', 'كانون الاول'],
    ];

    private const HIJRI_MONTHS = ['محرم', 'صفر', 'ربيع الاول', 'ربيع الاخر', 'جمادي الاولي', 'جمادي الاخره', 'رجب', 'شعبان', 'رمضان', 'شوال', 'ذو القعده', 'ذو الحجه'];

    /** Without "ي" and "يه" at the end: سعودي, سعودية. In English the countries table has them. */
    private const NATIONALITIES = [
        'سعود' => 'SA', 'مصر' => 'EG', 'سودان' => 'SD', 'يمن' => 'YE', 'سور' => 'SY', 'اردن' => 'JO', 'لبنان' => 'LB', 'فلسطين' => 'PS',
        'عراق' => 'IQ', 'كويت' => 'KW', 'امارات' => 'AE', 'قطر' => 'QA', 'بحرين' => 'BH', 'عمان' => 'OM', 'مغرب' => 'MA', 'تونس' => 'TN',
        'جزائر' => 'DZ', 'ليب' => 'LY', 'موريتان' => 'MR', 'صومال' => 'SO', 'جيبوت' => 'DJ', 'هند' => 'IN', 'باكستان' => 'PK',
        'بنجلاديش' => 'BD', 'بنغلاديش' => 'BD', 'بنغال' => 'BD', 'فلبين' => 'PH', 'اندونيس' => 'ID', 'نيبال' => 'NP', 'سريلانك' => 'LK',
        'اثيوب' => 'ET', 'ارتير' => 'ER', 'كين' => 'KE', 'اوغند' => 'UG', 'نيجير' => 'NG', 'تشاد' => 'TD', 'افغان' => 'AF',
        'ترك' => 'TR', 'ايران' => 'IR', 'بريطان' => 'GB', 'امريك' => 'US', 'كند' => 'CA', 'فرنس' => 'FR', 'المان' => 'DE', 'ايطال' => 'IT',
        'صين' => 'CN', 'ماليز' => 'MY', 'تايلاند' => 'TH',
    ];

    private const UNITS = [
        'day' => ['يوم', 'ايام', 'يوما', 'day', 'days'],
        'month' => ['شهر', 'شهور', 'اشهر', 'شهرا', 'شهرين', 'شهران', 'month', 'months'],
        'year' => ['سنه', 'سنوات', 'سنين', 'سنتين', 'سنتان', 'عام', 'عامين', 'عامان', 'اعوام', 'year', 'years'],
    ];

    /** @return array{0: string, 1: string}|null "بكالوريوس هندسة مدنية" => the degree and what it is in */
    public static function degree(string $text): ?array
    {
        $is = preg_match('/^(بكالوريوس|بكالريوس|ليسانس|ماجستير|دكتوراه|دبلوم|bachelor(?:\'?s)?(?: degree)?|master(?:\'?s)?(?: degree)?|ph\.?d|diploma|b\.?sc|m\.?sc)\s+(?:(?:في|of|in)\s+)?(.{3,})$/iu', self::tidy($text), $found) === 1;

        return $is ? [$found[1], $found[2]] : null;
    }

    /** Its first digits are a sum of the others, so a wrong one shows. */
    public static function iban(string $text): ?string
    {
        $iban = strtoupper(preg_replace('/[\s-]+/', '', self::tidy($text)));
        if (preg_match('/^[A-Z]{2}\d{2}[A-Z\d]{11,30}$/', $iban) !== 1) {
            return null;
        }
        $sum = 0;
        foreach (str_split(substr($iban, 4).substr($iban, 0, 4)) as $letter) {
            $value = base_convert($letter, 36, 10);
            $sum = ($sum * 10 ** strlen($value) + (int) $value) % 97;
        }

        return $sum === 1 ? $iban : null;
    }

    public static function isEmpty(mixed $value): bool
    {
        return ! is_scalar($value) || in_array(self::flat((string) $value), ['', '-', '--', '—', '/', 'na', 'n/a', 'none', 'null', 'nil', 'لا يوجد', 'لايوجد', 'غير محدد', 'غير متوفر', '0000-00-00'], true);
    }

    /** One line, with plain digits, without the marks for writing direction that copied Arabic text carries. */
    public static function tidy(string $text): string
    {
        $text = preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '', $text) ?? '';
        $text = strtr($text, array_combine(mb_str_split('٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹'), [...range(0, 9), ...range(0, 9)]));

        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    /** The same for a text of many lines. */
    public static function tidyLines(string $text): string
    {
        // Arabic letters of some PDF files are drawn shapes. NFKC makes them letters again.
        $text = \Normalizer::normalize(mb_scrub($text), \Normalizer::FORM_KC) ?: $text;

        return implode("\n", array_filter(array_map(self::tidy(...), preg_split('/\R/u', $text) ?: [])));
    }

    /**
     * Day first, as people write it here. A hijri date becomes the same day of our calendar.
     *
     * @param  bool  $isEnd  "2021" ends on its last day
     * @return array{0: string, 1: bool}|null the day, and whether the file gave all of it
     */
    public static function date(string $text, bool $isEnd = false): ?array
    {
        $text = self::flat($text);
        $text = trim(preg_replace('/(?<=\d)\s*(هـ|ه|م|ad|ah)\.?$|^(السبت|الاحد|الاثنين|الثلاثاء|الاربعاء|الخميس|الجمعه)\s*،?/u', '', $text));
        $text = preg_replace('/(?<=\d)(st|nd|rd|th)\b|\s\d{1,2}:\d{2}(:\d{2})?.*$/u', '', $text);

        [$year, $month, $day] = match (true) {
            preg_match('#^(\d{4})[-/. ](\d{1,2})[-/. ](\d{1,2})$#', $text, $found) === 1 => [$found[1], $found[2], $found[3]],
            preg_match('#^(\d{1,2})[-/. ](\d{1,2})[-/. ](\d{4})$#', $text, $found) === 1 => (int) $found[2] > 12
                ? [$found[3], $found[1], $found[2]]
                : [$found[3], $found[2], $found[1]],
            preg_match('#^(\d{4})[-/. ](\d{1,2})$#', $text, $found) === 1 => [$found[1], $found[2], null],
            preg_match('#^(\d{1,2})[-/. ](\d{4})$#', $text, $found) === 1 => [$found[2], $found[1], null],
            preg_match('#^\d{4}$#', $text) === 1 => [$text, null, null],
            preg_match('#^(?:(\d{1,2})[\s\-/]+)?([^\d,،]+?)[\s\-/,،]+(?:(\d{1,2})[\s,،]+)?(\d{4})$#u', $text, $found) === 1 => [
                $found[4], self::month($found[2], (int) $found[4] < 1700), $found[1] ?: ($found[3] ?: null),
            ],
            default => [null, null, null],
        };
        if ($year === null || ($month === null && ! preg_match('#^\d{4}$#', $text))) {
            return null;
        }

        $isWhole = $day !== null;
        [$year, $month, $day] = [(int) $year, (int) ($month ?? ($isEnd ? 12 : 1)), $day === null ? null : (int) $day];
        if ($year >= 1300 && $year <= 1500) {
            $date = self::fromHijri($year, $month, $day ?? ($isEnd ? 29 : 1));

            return $date === null ? null : [$date, $isWhole];
        }
        if ($year < 1900 || $year > 2100 || $month < 1 || $month > 12) {
            return null;
        }
        $day ??= $isEnd ? cal_days_in_month(CAL_GREGORIAN, $month, $year) : 1;

        return checkdate($month, $day, $year) ? [sprintf('%04d-%02d-%02d', $year, $month, $day), $isWhole] : null;
    }

    /** As the screen writes it beside a birth date. */
    public static function hijri(?string $date): ?string
    {
        if (blank($date)) {
            return null;
        }
        $calendar = IntlCalendar::createInstance('UTC', 'en@calendar=islamic-umalqura');
        $calendar->setTime(strtotime("{$date} 12:00 UTC") * 1000);
        $text = sprintf('%04d/%02d/%02d', $calendar->get(IntlCalendar::FIELD_YEAR), $calendar->get(IntlCalendar::FIELD_MONTH) + 1, $calendar->get(IntlCalendar::FIELD_DAY_OF_MONTH));

        return strtr($text, mb_str_split('٠١٢٣٤٥٦٧٨٩'));
    }

    /** "5,000.00 ريال" and the 5000.00 of a table are both "5000". */
    public static function amount(mixed $text): ?string
    {
        $text = preg_replace('/(?<=\d)[,٬\s](?=\d{3})/u', '', strtr(self::tidy((string) $text), ['٫' => '.']));
        $isOne = preg_match_all('/\d+(?:\.\d+)?/', $text, $found) === 1;

        return $isOne && ! str_contains($text, '-') ? (string) ($found[0][0] + 0) : null;
    }

    /** "85%", "3.5 من 4" and "3.5/4" as the percentage that the screen wants. */
    public static function grade(string $text): ?string
    {
        $text = self::tidy($text);
        if (preg_match('#^(?:gpa:?\s*)?(\d+(?:\.\d+)?)\s*(?:/|من|out of|of)\s*(\d+(?:\.\d+)?)$#iu', $text, $found) && $found[2] > 0) {
            return (string) round($found[1] / $found[2] * 100);
        }

        // 3.5 alone can be out of 4 or out of 5.
        return preg_match('/^(\d{2,3}(?:\.\d+)?)\s*%?$|^(\d+(?:\.\d+)?)\s*%$/', $text, $found) ? ($found[1] ?: $found[2]) : null;
    }

    /** @return array{0: string, 1: string|null}|null "سنتين" => 2 and the name of the unit */
    public static function length(string $text, string $around = ''): ?array
    {
        $text = self::flat($text);
        $unitIn = function (string $text): ?string {
            foreach (self::UNITS as $unit => $words) {
                if (array_intersect(preg_split('/[^\p{L}]+/u', self::flat($text)), $words) !== []) {
                    return $unit;
                }
            }

            return null;
        };
        $unit = $unitIn($text) ?? $unitIn($around);
        $number = match (true) {
            preg_match('/\d+/', $text, $found) === 1 => $found[0],
            preg_match('/شهر(ين|ان)|سنت(ين|ان)|عام(ين|ان)/u', $text) === 1 => '2',
            $unit !== null && $unitIn($text) !== null => '1',
            default => null,
        };

        return $number === null ? null : [$number, $unit === null ? null : __("assistant_profile.unit.{$unit}")];
    }

    /** "سعودي", "Saudi", "SAU" or the name of the country: the country, by the name that the lists show. */
    public static function country(string $text): ?string
    {
        $iso = self::countryCode($text);

        return $iso === null ? null : Locale::getDisplayRegion("-{$iso}", app()->getLocale());
    }

    public static function countryCode(string $text): ?string
    {
        $wanted = self::flat($text);
        $root = preg_replace('/^ال|(يه|ي|يا|ا)$/u', '', $wanted);
        $iso = self::NATIONALITIES[$root] ?? null;
        if ($iso === null) {
            $country = Country::query()->whereNotNull('iso2')->get(['iso2', 'iso3', 'name', 'nationality'])->first(fn (Country $country) => in_array($wanted, array_map(self::flat(...), [
                $country->iso2, (string) $country->iso3, (string) $country->name,
                Locale::getDisplayRegion("-{$country->iso2}", 'ar'), Locale::getDisplayRegion("-{$country->iso2}", 'en'),
                ...explode(',', (string) $country->nationality),
            ]), true));
            $iso = $country?->iso2;
        }

        return $iso;
    }

    public static function sex(string $text): ?string
    {
        return match (self::flat($text)) {
            'male', 'm', 'ذكر', 'رجل' => 'male',
            'female', 'f', 'انثي', 'انثى', 'امراه' => 'female',
            default => null,
        };
    }

    /** Spelling apart, for comparing. */
    public static function flat(string $text): string
    {
        return trim(Words::plain(self::tidy($text)));
    }

    private static function month(string $name, bool $isHijri): ?int
    {
        $name = trim($name, " .\t");
        if ($isHijri) {
            $at = array_search($name, self::HIJRI_MONTHS, true);

            return $at === false ? null : $at + 1;
        }
        foreach (self::MONTHS as $at => $names) {
            if (in_array($name, $names, true)) {
                return $at + 1;
            }
        }

        return null;
    }

    private static function fromHijri(int $year, int $month, int $day): ?string
    {
        if ($month < 1 || $month > 12 || $day < 1 || $day > 30) {
            return null;
        }
        $calendar = IntlCalendar::createInstance('UTC', 'en@calendar=islamic-umalqura');
        $calendar->clear();
        $calendar->set(IntlCalendar::FIELD_YEAR, $year);
        $calendar->set(IntlCalendar::FIELD_MONTH, $month - 1);
        $calendar->set(IntlCalendar::FIELD_DAY_OF_MONTH, $day);

        return gmdate('Y-m-d', (int) ($calendar->getTime() / 1000));
    }
}

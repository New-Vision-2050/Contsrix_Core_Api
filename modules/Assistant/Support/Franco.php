<?php

declare(strict_types=1);

namespace Modules\Assistant\Support;

/**
 * Arabic written in Latin letters, such as "3ayez agaza bokra". The small model reads it badly, so the words
 * that requests are made of are written out for it. Names and anything unknown stay as they were typed.
 */
class Franco
{
    /** How a word may be typed => the word. */
    private const WORDS = [
        '[3a]?ayi?e?[zs]h?a?|3awe?za?|3awi?z' => 'عايز', 'me?7ta[gj]a?|mehtaga?' => 'محتاج', 'mi+n|mee+n' => 'مين', 'e+h|a+h?e+h' => 'ايه',
        'ka+m' => 'كام', 'fe+n|fein' => 'فين', 'emta|imta' => 'امتى', 'e?za+y' => 'ازاي', 'le+h' => 'ليه',
        'e?l+[iy]|illi' => 'اللي', 'e?smo?h?|ismo?h?|esmaha|ismaha' => 'اسمه', 'f[iy]+' => 'في', 'men|min' => 'من', 'we?' => 'و', 'be?ta+3' => 'بتاع',
        'le' => 'لـ', '3ala|3la' => 'على', '3and[iy]' => 'عندي', '3and[ie]?na' => 'عندنا', '3ando' => 'عنده', 'da|dah' => 'ده', 'di+|dee' => 'دي',
        'agaza|aga+za|ejaza|ijaza|2agaza' => 'اجازة', 'agaza+t|ejazat|ijazat' => 'اجازات', 'talaba?t|6alabat' => 'طلبات', 'talab|6alab' => 'طلب', 'mo?3al+a[2qk]a?h?' => 'معلقة',
        'bo?kra|bukra' => 'بكرة', 'e?l?na?har?da|e?nn?a?h?arda|elnaharda|enaharda|naharda|innaharda' => 'النهاردة', 'e?mbare+[7h]|imbare+[7h]' => 'امبارح', 'delwa2ti|dlw2ty|delwa[2q]ty' => 'دلوقتي',
        'gha+ye?b|3\'ayeb|ghayb' => 'غايب', 'ghaybi+n|ghaybeen|gha+b' => 'غايبين', '7a+de?r|hader' => 'حاضر', '7adri+n|7adreen' => 'حاضرين',
        '(?:me|et|it|m)2?a?t?[2a]?khe?ri+n|met2akhreen' => 'متأخرين', 'met2akhe?r|mit2akhe?r|metakhe?r' => 'متأخر', 'e?t2akha?r|et2a5ar|etakha?r' => 'اتأخر',
        'mo?wa[zd]+[ae]?f' => 'موظف', 'mo?wa[zd]+[ae]?fi+n|mo?wa[zd]+[ae]?feen' => 'موظفين', '3ami+l|3ameel' => 'عميل', '3omala2?|3omla2?' => 'عملاء', 'mo2awel|m2awel|moqawel' => 'مقاول', 'mo2awli+n|m2awleen|mo2awleen|moqawleen' => 'مقاولين',
        'mashroo?3|mashru3' => 'مشروع', 'mashare+3|mashari3' => 'مشاريع', 'mashare+3na|mashari3na' => 'مشاريعنا', 'far3' => 'فرع', 'foroo?3|furu3' => 'فروع', 'foroo?3na' => 'فروعنا', 'edara' => 'ادارة', 'edara+t' => 'ادارات',
        'maha+m|mahamm' => 'مهام', 'maha+m[iy]|mahammy' => 'مهامي', 'mohem+a' => 'مهمة', 'montag' => 'منتج', 'montaga+t' => 'منتجات', 'kopo+n|coupon' => 'كوبون', 'ma5zan|makhzan' => 'مخزن',
        'ra2a?m|raqam|rakam|rkm' => 'رقم', 'ra2amo|rakamo|raqamo' => 'رقمه', 'mobile|mobail|mobayel' => 'موبايل', 'se3r' => 'سعر', 'se3ro' => 'سعره',
        'd[ei]+f|adi+f|adeef|e?di+f|deefli|deefly' => 'ضيف', 'e?3mel|i3mel|a3mel' => 'اعمل', 'e?3melli|e?3mell?y' => 'اعملي', 'sagg?el|segg?el' => 'سجل', 'ghay+ar|ghay+er|3\'ayar|8ayar' => 'غير', '3addel|3adel' => 'عدل',
        'emsa[7h]|imsa[7h]|msa[7h]' => 'امسح', 'e[7h]zef|i[7h]zef' => 'احذف', 'shi+l|sheel' => 'شيل', 'wa[2q]+[ae]f' => 'وقف', 'sha3[3\']?[ae]l|shagh+al' => 'شغل', 'en2el|in2el|an2el|on2ol' => 'انقل', 'khal+i+|5al+i+|khal+y' => 'خلي', 'khal+[iey]+h|5al+[iey]+h' => 'خليه', 'khal+[iey]+ha|5al+[iey]+ha' => 'خليها',
        'ware+ni+|wari+ni+|wareeny|wareni|warini' => 'وريني', 'ha+t|hatli|hatly' => 'هات', '2ol+i|2oly|olly|oly' => 'قولي', 'kol+o?ho?m|kolohom' => 'كلهم', 'kol' => 'كل', 'ba3d' => 'بعد', 'abl|2abl' => 'قبل',
        'gedi+d|gdi+d|gedeed|gidid|gededa|gedida' => 'جديد', 'yo+m|youm' => 'يوم', 'shahr' => 'شهر', 'esbo+3|osbo+3' => 'اسبوع', '3ashan|3shan' => 'عشان', 'mesh|msh|mosh' => 'مش', 'ma+she?y' => 'ماشي',
        'sabt' => 'السبت', '7a+d' => 'الاحد', 'etne+n|itnein|etnein' => 'الاتنين', 'tala+t' => 'الثلاثاء', 'arba3|2arba3' => 'الاربعاء', 'khami+s|5ami+s' => 'الخميس', 'gom3a' => 'الجمعة',
        'malaf|mlf' => 'ملف', 'folder' => 'folder', 'brand' => 'brand', 'mored' => 'مورد', 'wasi+t|waseet' => 'وسيط', 'zya+ra|zeyara' => 'زيارة', 'mora+teb|morattab|rateb' => 'راتب',
        'nemre?t|nimre?t|nemra|nimra' => 'رقم', 'tele?(?:ph|f)one?|tilifo+n|telefo+n|phone' => 'تليفون', 'e?mail|imail' => 'ايميل', '3en?wan|3nwa+n|3enwa+n' => 'عنوان', '7esa+b|hesa+b|account' => 'حساب',
        'b[ei]?ka+m' => 'بكام', 'maga+sh|magoo?sh|mageesh|ma7adarsh' => 'ما جاش', '[2ea]?[e2]fe?l|ekfel' => 'اقفل', 'wa[2q][ei]?f[ae]h?' => 'واقفة', 'wa[2q]fi+n|wa[2q]feen' => 'واقفين', 'efta[7h]|ifta[7h]' => 'افتح',
        'mo?di+r|moder|mudeer' => 'مدير', 'mas2oo?l|mas2ul' => 'مسؤول', 'sho[g8]h?l' => 'شغل', 'zaw+e?d|zaw+id' => 'زود', 'ba2a|b2a' => 'بقى', 'ye?b2a|yeb2a' => 'يبقى', 'le7ad|l7ad' => 'لحد', 'tan[iy]' => 'تاني',
        'e[s]m|ism' => 'اسم', 'b' => 'بـ', 'ya' => 'يا', 'law' => 'لو', 'sama7t[iy]?' => 'سمحت', 'basha' => 'باشا', 'howa|hwa' => 'هو', 'heya|hya' => 'هي', 'ke?da' => 'كده', 'fi+h|feeh' => 'فيه',
        'shasha' => 'شاشة', 'zak[ie]?y+ah?|zakia' => 'ذكية', 'tas[k]a+t' => 'تاسكات', 'mawgoo?d' => 'موجود', 'mawgoo?di+n|mawgoo?deen' => 'موجودين', '7odoo?r|hodoo?r' => 'حضور', 'ghe?ya+b' => 'غياب',
        'ezay+a?k|ezzayak' => 'ازيك', '3a+mel' => 'عامل', 'shokran' => 'شكرا', 'sala+m' => 'سلام',
    ];

    /** Words that are English too say nothing about the language. */
    private const ENGLISH_TOO = ['men', 'we', 'le', 'da', 'di', 'mobile', 'coupon', 'folder', 'brand', 'hat', 'adel', 'fi', 'fy', 'min', 'kol', 'dee', 'mesh', 'phone', 'telephone', 'telefon', 'email', 'mail', 'account', 'b', 'ya', 'law', 'ism', 'basha'];

    /** The message in Arabic letters, or null when it is not Arabic in Latin ones. */
    public static function read(string $text): ?string
    {
        if (preg_match('/\p{Arabic}/u', $text)) {
            return null;
        }

        $known = 0;
        $read = preg_replace_callback("/(?<![\\w@.])(?:(el|il|al|l)[ -])?([a-z0-9']*[a-z][a-z0-9']*)(?![\\w@])/i", function (array $found) use (&$known): string {
            $word = mb_strtolower($found[2]);
            $arabic = self::word($word) ?? (preg_match('/^(?:el|il)(.{3,})$/', $word, $bare) ? self::word($bare[1]) : null);
            if ($arabic === null) {
                return $found[0];
            }
            $known += in_array($word, self::ENGLISH_TOO, true) ? 0 : 1;
            $hasThe = $found[1] !== '' || isset($bare[1]);

            return ($hasThe && ! str_starts_with($arabic, 'ال') ? 'ال' : '').$arabic;
        }, $text);

        // One word alone may be a name. Two, or a digit inside a word, are not by chance.
        $hasDigit = preg_match('/\b(?=[a-z0-9]*[a-z]{2})[a-z]*[23578][a-z0-9]*\b/i', $text) === 1;

        return $known >= ($hasDigit ? 1 : 2) ? $read : null;
    }

    private static function word(string $word): ?string
    {
        foreach (self::WORDS as $like => $arabic) {
            if (preg_match("/^(?:{$like})$/", $word)) {
                return $arabic;
            }
        }

        return null;
    }
}

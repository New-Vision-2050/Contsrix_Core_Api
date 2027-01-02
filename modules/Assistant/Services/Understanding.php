<?php

declare(strict_types=1);

namespace Modules\Assistant\Services;

use Illuminate\Support\Str;
use Modules\Assistant\Support\Franco;
use Modules\Assistant\Support\Words;
use Modules\Assistant\Tools\ChangeRecordTool;

/**
 * What a message asks for, in the model's own words, before anything is done. A small model loses the one
 * request inside a long story, and the second of two. It decides nothing: every request goes on to the same
 * tools, with the same permissions and the same card.
 */
class Understanding
{
    private const DOES = ['show', 'add', 'edit', 'delete', 'leave', 'none'];

    private const MOST = 4;

    /** So many words are more than a request needs. */
    private const LONG = 15;

    /** What ties two requests together. */
    private const JOINS = '/\s(وكمان|كمان|وبعدين|وبعد كده|وبعدها|وبالمره|بالمره|وبرضه|وبردو|وايضا|ايضا|وفي نفس الوقت|ثم|ثانيا|تانيا|بالاضافه|ولو سمحت كمان|and also|also|and then|then|plus|as well as|secondly)\s|\s[+&]\s|\n/u';

    /** A question says so, and then showing something is what it wants. */
    private const IS_QUESTION = '/[؟?]|\s(مين|منو|منهو|كام|كم|ايه|ايش|وش|شو|شنو|فين|وين|امتي|متي|هل|ليه|هات|عطني|عطيني|اعطني|اعطيني|اعرض|وريني|ورني|طلعلي|دور|ابحث|كشف|عدد|قايمه|قائمه|who|what|how|when|where|which|show|list|find|is|are|did|does)\s/u';

    /** A greeting, thanks, or a word about the card that is showing. */
    private const IS_TALK = '/^\s(يا )?(هلا|هاي|اهلا|مرحبا|السلام|سلام|صباح|مساء|ازيك|عامل ايه|كيفك|كيف حالك|شلونك|شكرا|تسلم|مشكور|تمام|ماشي|حلو|ممتاز|اوك|اوكي|موافق|اكد|اكيد|نعم|اه|ايوه|لا|خلاص|باي|hi|hello|hey|thanks|thank you|ok|okay|yes|no|bye|good (morning|evening))\s([\p{L}]+\s){0,2}$/u';

    private const DELETES = '/(?<! غير)(?<! ل)\s[وفب]?[اتن]?(مسح|امسح|حذف|احذف|delete|remove|erase)(ي|لي|ه|ها|هم|وه|وها)?\s/u';

    /** On and off, or out of sight: the record stays. */
    private const SWITCHES = '/\s[وفب]?[اتن]?((خبي|خفي|اخفي|نيم|جمد|علق|فعل|hide|pause|freeze|suspend|disable|enable|activate)(ي|لي|ه|ها|هم|وه|وها)?|(عطل|(?<!امر )شغل)(ي|لي)?)\s/u';

    /** "Issue a work order", and not "take him out of the project". */
    private const ISSUES = '/\s[وف]?(طلع|اصدر|issue)(ي|لي)?\s(?!.*\sمن\s)/u';

    /** "The record of Layla's leaves", and not "record"; "did he come down to work". */
    private const SHOWS = '/\s(سجل (ال)?(اجازات|اجازه|حضور|غياب|مهام)|نزل(ت|و|وا)? (ال)?(شغل|دوام))\s/u';

    private const ABOUT_ATTENDANCE = '/\s(بصم|بصمت|حضر|حضرت|داوم|داومت|غايب|غايبه|غاب|متاخر|متاخره|تاخر|اتاخر|وصل|وصلت|جه|جت|اجا)\s/u';

    private const ASKS_HOW = '/^\s(\S+\s)?(ازاي|كيف|شلون|how (do|can|to))\s/u';

    /** Goes at the end of the rules that all questions share, so the model server reads it once. */
    public const RULES = <<<'PROMPT'
        وضع الفهم: لو جاءت الرسالة بين «» وبعدها [افهم] فلا تنفذ ولا تستدعِ أي أداة. اكتب فقط ما يطلبه المستخدم من النظام: سطر لكل طلب مستقل، فيه النوع ثم نقطتان ثم الطلب.
        النوع واحد من:
        add: يسجل واحداً جديداً (ضيف، سجل، افتح، اعمل، انشر، عندنا ... جديد).
        edit: يغير واحداً موجوداً. اسم وبعده رقم أو قيمة جديدة هو edit دائماً، وكذلك وقف، جمد، نيم، فعّل، رجّع، انقل، عزل، بقى، خليه.
        delete: يحذفه أو يخرجه من مشروع (امسح، شيل، الغي، طلّع).
        leave: يريد إجازة لنفسه (اجازة بكرة، تعبان ومش جاي).
        show: يسأل أو يريد أن يرى، ولا يوجد في كلامه تغيير.
        none: كلام أو تحية أو شيء ليس من بيانات الشركة. لو في الرسالة أي طلب فليست none.
        الطلب: جملة قصيرة بكلماته هو، وفيها كل الأسماء والأرقام والقيم والتواريخ التي تخص الطلب كما كتبها بالضبط. اترك القصة والمجاملات وما انتهى من قبل، وصحّح الإملاء الواضح. لو غيّر كلامه في آخر الرسالة اكتب ما استقر عليه فقط. الضمير (رقمه، احذفه) اكتب مكانه الاسم المقصود من المحادثة.
        «الجو حر والمدير مستعجل، المهم سعر الساعة الذهبية بقى 90 وشكرا» ⇐ edit: سعر الساعة الذهبية بقى 90
        «عندنا براند كاسيو؟ وكمان هاني الزهراني انقله فرع مكة» ⇐ show: عندنا براند كاسيو؟ (سطر جديد) edit: انقل هاني الزهراني فرع مكة
        «دخلنا براند اسمه كاسيو» ⇐ add: دخلنا براند اسمه كاسيو
        «الطابعة عطلانة والميعاد اتأجل، من الآخر رقم هاني الزهراني 0501112222» ⇐ edit: رقم هاني الزهراني 0501112222
        «كلمت هاني وكنا بنراجع مشروع الواحة وخلصناه، اللي عايزه المقاولين اللي فيه» ⇐ show: المقاولين في مشروع الواحة
        «رقم هاني» ⇐ show: رقم هاني
        «خرج هاني من فريق الواحة» ⇐ delete: خرج هاني من فريق مشروع الواحة
        PROMPT;

    private const GRAMMAR = 'root ::= item ("\n" item){0,3}'."\n".'item ::= ("show" | "add" | "edit" | "delete" | "leave" | "none") ": " [^\n]{2,220}';

    /**
     * What to ask the model about a message, and when: "first", or for a short question only when its first
     * answer does nothing ("unsure").
     *
     * @param  list<string>  $before  what the user wrote before it
     * @return array{when: string, looks: bool, user: string, grammar: string, max_tokens: int}|null
     */
    public function ask(string $question, array $before): ?array
    {
        $said = ' '.preg_replace('/[^\p{L}\p{N}+&\n؟?]+/u', ' ', Words::plain($question)).' ';
        $words = preg_match_all('/[\p{L}\p{N}]+/u', $question);
        if ($words === 0 || ($words === 1 && $before === []) || ($words < 6 && preg_match(self::IS_TALK, $said)) || preg_match(self::ASKS_HOW, $said)) {
            return null;
        }
        // "رقم ليلى" is a question without a question mark, and so is anything short with "who" in it.
        $looks = $words > 2 && ! preg_match(self::IS_QUESTION, $said);

        return [
            'when' => $looks || $words >= self::LONG || ($words > 5 && preg_match(self::JOINS, $said)) ? 'first' : 'unsure',
            'looks' => $looks,
            'user' => "«{$question}»\n[افهم]",
            'grammar' => self::GRAMMAR,
            'max_tokens' => 300,
        ];
    }

    /**
     * What it understood, as far as the user wrote it. A number that they did not write makes all of it worthless.
     *
     * @param  list<string>  $before
     * @return list<array{do: string, ask: string}> empty when there is nothing to go by
     */
    public function read(mixed $answer, string $question, array $before): array
    {
        $asks = collect(explode("\n", is_string($answer) ? $answer : ''))
            ->map(fn (string $line) => array_map(trim(...), explode(':', $line, 2)))
            ->filter(fn (array $line) => in_array($line[0], self::DOES, true) && ($line[1] ?? '') !== '')
            ->map(fn (array $line) => ['do' => $line[0], 'ask' => Str::limit($line[1], 500, '')])
            ->unique('ask')->take(self::MOST)->values();
        $written = Words::plain(implode(' ', [...$before, $question]));
        $digits = fn (string $text) => preg_match_all('/\d+/', Words::plain($text), $found) ? $found[0] : [];

        if (array_diff($asks->flatMap(fn (array $one) => $digits($one['ask']))->all(), $digits($written)) !== []
            || $asks->every(fn (array $one) => $one['do'] === 'none')) {
            return [];
        }

        // Its summary of a short message may leave out a word that matters: "the leaves that were refused".
        if ($asks->count() === 1 && $this->isShort($question)) {
            return [[...$asks->first(), 'ask' => $question]];
        }

        return $asks->reject(fn (array $one) => $one['do'] === 'none')
            // Arabic in Latin letters comes back in Arabic ones at times, and both are fine.
            ->filter(fn (array $one) => $this->isFrom($one['ask'], $written))
            ->values()->all();
    }

    public function isShort(string $question): bool
    {
        return preg_match_all('/[\p{L}\p{N}]+/u', $question) < self::LONG;
    }

    /** Half of the words, at least, are the user's own. In another script none can be compared. */
    private function isFrom(string $ask, string $written): bool
    {
        $words = array_filter(preg_split('/[^\p{L}\p{N}]+/u', Words::plain($ask)), fn (string $word) => mb_strlen($word) > 2);
        $written .= ' '.Words::plain((string) Franco::read($written));
        $own = array_filter($words, fn (string $word) => str_contains($written, mb_substr(Words::bare($word), 0, 4)));

        return $words === [] || ! preg_match('/\p{Arabic}/u', $written) || count($own) * 2 >= count($words);
    }

    /**
     * What the words themselves say, where the model mixes it up: "the phone of Layla 0550000000" is no
     * question, and "hide the watch from the shop" deletes nothing.
     */
    public function settle(string $do, string $ask, bool $isOrder): string
    {
        $words = ' '.preg_replace('/[^\p{L}\p{N}]+/u', ' ', preg_replace('/\s(اسمه|اسمها|باسم|called|named)\s.*$/u', '', Words::plain(Franco::read($ask) ?? $ask))).' ';
        $isChange = in_array($do, ['add', 'edit', 'delete'], true);

        return match (true) {
            $isChange && ! $isOrder && preg_match(self::ABOUT_ATTENDANCE, $words) === 1 => 'show',
            preg_match(self::SHOWS, $words) === 1 => 'show',
            // "Delete it, no only stop it": the model knows what was settled on.
            ! $isChange && ! $isOrder, $do === 'leave', $isChange && preg_match('/[،,.]\s*لا\s/u', $ask) === 1 => $do,
            preg_match(self::DELETES, $words) === 1 => 'delete',
            preg_match(self::SWITCHES, $words) === 1 => 'edit',
            preg_match(self::ISSUES, $words) === 1 => 'add',
            $isChange => $do,
            preg_match(ChangeRecordTool::TAKES_AWAY, $words) === 1 => 'delete',
            preg_match(ChangeRecordTool::ADDS, $words) === 1 => 'add',
            default => 'edit',
        };
    }

    public static function isQuestion(string $ask): bool
    {
        return preg_match(self::IS_QUESTION, ' '.preg_replace('/[^\p{L}\p{N}؟?]+/u', ' ', Words::plain($ask)).' ') === 1;
    }

    /** Said next to the request, where a small model follows it. */
    public function hint(string $do): ?string
    {
        $writes = config('assistant.writes');
        $may = fn (string $tool) => array_intersect(['*', $tool], $writes) !== [];

        return match (true) {
            $do === 'leave' => $may('request_leave') ? 'يطلب إجازة لنفسه: استدعِ request_leave بما كتبه ولا تسأله أنت' : null,
            $do === 'show' => 'يريد أن يرى بيانات: استدعِ أداة البحث أو العرض المناسبة، ولا تكتب معلومة من عندك',
            ! $may('change_record') => null,
            $do === 'add' => 'يريد تسجيل واحد جديد: استدعِ change_record بـ add وبما كتبه، ولا تبحث ولا تسأله أنت. ولو ليس من الأنواع المكتوبة في type اكتب النوع none',
            $do === 'edit' => 'يريد تغيير سجل موجود: استدعِ change_record بـ edit، الاسم الحالي في name والقيمة الجديدة في values، ولا تبحث ولا تسأله أنت. ولو ليس من الأنواع المكتوبة في type اكتب النوع none',
            $do === 'delete' => 'يريد حذف سجل موجود أو إخراجه: استدعِ change_record بـ delete وباسمه، ولا تبحث ولا تسأله أنت. ولو ليس من الأنواع المكتوبة في type اكتب النوع none',
            default => null,
        };
    }
}

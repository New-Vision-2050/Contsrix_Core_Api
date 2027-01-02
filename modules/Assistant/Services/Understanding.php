<?php

declare(strict_types=1);

namespace Modules\Assistant\Services;

use Illuminate\Support\Str;
use Modules\Assistant\Support\Franco;
use Modules\Assistant\Support\Words;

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

    /** So many user messages from before, for "and his number?". */
    private const BEFORE = 3;

    /** What ties two requests together. */
    private const JOINS = '/\s(وكمان|كمان|وبعدين|وبعد كده|وبعدها|وبالمره|بالمره|وبرضه|وبردو|وايضا|ايضا|وفي نفس الوقت|ثم|ثانيا|تانيا|بالاضافه|ولو سمحت كمان|and also|also|and then|then|plus|as well as|secondly)\s|\s[+&]\s|\n/u';

    /** A question says so, and then showing something is what it wants. */
    private const IS_QUESTION = '/[؟?]|\s(مين|منو|منهو|كام|كم|ايه|ايش|وش|شو|شنو|فين|وين|امتي|متي|هل|ليه|هات|اعرض|وريني|ورني|طلعلي|دور|ابحث|كشف|عدد|قايمه|قائمه|who|what|how|when|where|which|show|list|find|is|are|did|does)\s/u';

    /** A greeting, thanks, or a word about the card that is showing. */
    private const IS_TALK = '/^\s(يا )?(هلا|هاي|اهلا|مرحبا|السلام|سلام|صباح|مساء|ازيك|عامل ايه|كيفك|كيف حالك|شلونك|شكرا|تسلم|مشكور|تمام|ماشي|حلو|ممتاز|اوك|اوكي|موافق|اكد|اكيد|نعم|اه|ايوه|لا|خلاص|باي|hi|hello|hey|thanks|thank you|ok|okay|yes|no|bye|good (morning|evening))\s([\p{L}]+\s){0,2}$/u';

    private const ASKS_HOW = '/^\s(\S+\s)?(ازاي|كيف|شلون|how (do|can|to))\s/u';

    private const SYSTEM = <<<'PROMPT'
        أنت تقرأ رسالة كتبها مستخدم لمساعد لوحة تحكم شركة (موظفون، حضور، إجازات، مهام، عملاء، وسطاء، مشاريع وما بداخلها، فروع، متجر، كوبونات، موقع، ملتقيات، مجلدات) وتكتب ما يطلبه من النظام. اكتب JSON فقط: قائمة، عنصر لكل طلب مستقل.
        - do: show لو يسأل أو يريد أن يرى بيانات، add لو يريد تسجيل شيء جديد، edit لو يريد تغيير شيء موجود أو كتب قيمة جديدة له أو يوقفه أو ينقله، delete لو يريد حذفه أو إخراجه من مشروع، leave لو يطلب إجازة لنفسه، none لو مجرد كلام أو تحية أو شيء ليس من بيانات الشركة.
        - ask: الطلب وحده في جملة قصيرة واضحة بكلماته، والأسماء والأرقام والتواريخ كما كتبها بالضبط. اترك القصة والمجاملات، وصحّح الإملاء الواضح. الضمير (رقمه، احذفه) اكتب مكانه الاسم المقصود من كلامه السابق.
        لو غيّر كلامه في آخر الرسالة اكتب ما استقر عليه فقط.
        أمثلة:
        «الجو حر والمدير مستعجل، المهم سعر الساعة الذهبية بقى 90 وشكرا» ⇐ [{"do":"edit","ask":"سعر الساعة الذهبية بقى 90"}]
        «عندنا براند اسمه كاسيو؟ وهاني الزهراني انقله فرع مكة» ⇐ [{"do":"show","ask":"عندنا براند اسمه كاسيو؟"},{"do":"edit","ask":"انقل هاني الزهراني فرع مكة"}]
        «دخلنا براند اسمه كاسيو» ⇐ [{"do":"add","ask":"ضيف براند اسمه كاسيو"}]
        «مين غايب» ⇐ [{"do":"show","ask":"مين غايب"}]
        PROMPT;

    /**
     * What to ask the model about a message, and when: "first", or only "unsure", when its first answer
     * does nothing or only looks something up.
     *
     * @param  list<string>  $before  what the user wrote before it
     * @return array{when: string, looks: bool, id: string, system: string, user: string, schema: array<string, mixed>, max_tokens: int}|null
     */
    public function ask(string $question, array $before): ?array
    {
        $said = ' '.preg_replace('/[^\p{L}\p{N}+&\n؟?]+/u', ' ', Words::plain($question)).' ';
        $words = preg_match_all('/[\p{L}\p{N}]+/u', $question);
        if ($words === 0 || ($words === 1 && $before === []) || ($words < 6 && preg_match(self::IS_TALK, $said)) || preg_match(self::ASKS_HOW, $said)) {
            return null;
        }
        $before = array_slice($before, -self::BEFORE);

        return [
            'when' => $words >= self::LONG || ($words > 5 && preg_match(self::JOINS, $said)) ? 'first' : 'unsure',
            // "رقم ليلى" is a question without a question mark, and so is anything short with "who" in it.
            'looks' => $words > 2 && ! preg_match(self::IS_QUESTION, $said),
            'id' => 'understand',
            'system' => self::SYSTEM,
            'user' => ($before === [] ? '' : 'قال من قبل: '.implode(' / ', array_map(fn (string $text) => '«'.Str::limit($text, 200).'»', $before))."\nالرسالة: ")."«{$question}»",
            'schema' => [
                'type' => 'array', 'minItems' => 1, 'maxItems' => self::MOST,
                'items' => [
                    'type' => 'object',
                    'properties' => ['do' => ['enum' => self::DOES], 'ask' => ['type' => 'string']],
                    'required' => ['do', 'ask'],
                    'additionalProperties' => false,
                ],
            ],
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
        $asks = collect(is_array($answer) ? $answer : [])
            ->filter(fn ($one) => is_array($one) && in_array($one['do'] ?? null, self::DOES, true) && is_string($one['ask'] ?? null) && trim($one['ask']) !== '')
            ->map(fn (array $one) => ['do' => $one['do'], 'ask' => Str::limit(trim($one['ask']), 500, '')])
            ->unique('ask')->take(self::MOST)->values();
        $written = Words::plain(implode(' ', [...$before, $question]));
        $digits = fn (string $text) => preg_match_all('/\d+/', Words::plain($text), $found) ? $found[0] : [];

        if (array_diff($asks->flatMap(fn (array $one) => $digits($one['ask']))->all(), $digits($written)) !== []
            || $asks->every(fn (array $one) => $one['do'] === 'none')) {
            return [];
        }

        return $asks->reject(fn (array $one) => $one['do'] === 'none')
            // Arabic in Latin letters comes back in Arabic ones at times, and both are fine.
            ->filter(fn (array $one) => $this->isFrom($one['ask'], $written))
            ->values()->all();
    }

    /** Half of the words, at least, are the user's own. In another script none can be compared. */
    private function isFrom(string $ask, string $written): bool
    {
        $words = array_filter(preg_split('/[^\p{L}\p{N}]+/u', Words::plain($ask)), fn (string $word) => mb_strlen($word) > 2);
        $written .= ' '.Words::plain((string) Franco::read($written));
        $own = array_filter($words, fn (string $word) => str_contains($written, mb_substr(Words::bare($word), 0, 4)));

        return $words === [] || ! preg_match('/\p{Arabic}/u', $written) || count($own) * 2 >= count($words);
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
            $do === 'add' => 'يريد تسجيل واحد جديد: استدعِ change_record بـ add وبما كتبه، ولا تبحث ولا تسأله أنت',
            $do === 'edit' => 'يريد تغيير سجل موجود: استدعِ change_record بـ edit، الاسم الحالي في name والقيمة الجديدة في values، ولا تبحث ولا تسأله أنت',
            $do === 'delete' => 'يريد حذف سجل موجود أو إخراجه: استدعِ change_record بـ delete وباسمه، ولا تبحث ولا تسأله أنت',
            default => null,
        };
    }
}

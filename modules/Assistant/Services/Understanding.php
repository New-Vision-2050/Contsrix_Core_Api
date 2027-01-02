<?php

declare(strict_types=1);

namespace Modules\Assistant\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Modules\Assistant\Support\Franco;
use Modules\Assistant\Support\Words;
use Modules\Assistant\Tools\ChangeRecordTool;
use Modules\Assistant\Tools\GetLeavesTool;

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

    /** Words before the point that are a story, and no part of the request. */
    private const STORY = 5;

    /** What ties two requests together. */
    private const JOINS = '/\s(وكمان|كمان|وبعدين|وبعد كده|وبعدها|وبالمر[هة]|بالمر[هة]|وبرض[هو]|وبردو|و[اأ]يضا|[اأ]يضا|وفي نفس الوقت|ثم|ثانيا|تانيا|ب[اإ]لاضاف[هة]|ولو سمحت كمان|and also|also|and then|then|plus|as well as|secondly)\s|\s[+&]\s|\n/u';

    /** "Anyway, what I need is ...": the story ends there. */
    private const TO_THE_POINT = '/^.*(?<!\p{L})(?:المهم(?: يعني)?|من ال[آا]خر|الخلاص[ةه]|الزبد[ةه]|باختصار|نرجع لموضوعنا|(?:و|ف)?طلبي(?: هو)?|(?:ف)?المطلوب(?: هو)?|(?:ف)?اللي (?:عايزه|عاوزه|محتاجه|[أا]بغاه|[أا]بيه)(?: هو| منك)?|anyway|long story short|bottom line|what i need is)(?!\p{L})[\s،,:]*(.+)$/usi';

    /** A question says so, and then showing something is what it wants. */
    private const IS_QUESTION = '/[؟?]|\s(مين|منو|منهو|كام|كم|ايه|ايش|وش|شو|شنو|فين|وين|امتي|متي|هل|ليه|هات|عطني|عطيني|اعطني|اعطيني|اعرض|وريني|ورني|طلعلي|دور|ابحث|كشف|عدد|قايمه|قائمه|who|what|how|when|where|which|show|list|find|is|are|did|does)\s/u';

    /** A greeting, thanks, or a word about the card that is showing. */
    private const IS_TALK = '/^\s(يا )?(هلا|هاي|اهلا|مرحبا|السلام|سلام|صباح|مساء|ازيك|عامل ايه|كيفك|كيف حالك|شلونك|شكرا|تسلم|مشكور|تمام|ماشي|حلو|ممتاز|اوك|اوكي|موافق|اكد|اكيد|نعم|اه|ايوه|لا|خلاص|باي|hi|hello|hey|thanks|thank you|ok|okay|yes|no|bye|good (morning|evening))\s([\p{L}]+\s){0,2}$/u';

    private const DELETES = '/(?<! غير)(?<! ل)\s[وفب]?[اتن]?(مسح|امسح|حذف|احذف|delete|remove|erase)(ي|لي|ه|ها|هم|وه|وها)?\s/u';

    /** On and off, or out of sight: the record stays. */
    private const SWITCHES = '/\s[وفب]?[اتن]?((خبي|خفي|اخفي|نيم|جمد|علق|فعل|hide|pause|freeze|suspend|disable|enable|activate)(ي|لي|ه|ها|هم|وه|وها)?|(عطل|(?<!امر )شغل)(ي|لي)?|اخفاء|ايقاف|تعطيل|تفعيل|تجميد)\s|\s[وفب]?[اتن]?(قفل|سكر|وقف)(ي|لي)?\s(ال)?حساب|^(?!.*(رسمي|اجاز|ضيف|سجل|جديد)).*\sعطله\s$/u';

    /** "Call the project X": it has a name already. "Make a folder and call it X" has not. */
    private const RENAMES = '/\s[وف]?([نت]?سمي|سميه|سميها|rename|(غير|عدل|بدل)(ي|لي)? (ال)?اسم(ه|ها|هم)?|change the name|غير(ه|ها) ل)\s/u';

    /** What is called something, or is here now, may be new without a word that says so. */
    private const MAY_BE_NEW = '/\s[وفب]?[نيت]?(اسمه|اسمها|باسم|عنوانه|عنوانها|سميت\p{L}*|عندنا|جالنا|جانا|حط|حطي|انشر|انشري|زيد|called|named)\s|:|\sعلي (ال)?مشروع\s/u';

    /** "A leave category called Branches", and not "the manager is called Sami". */
    private const NEW_ONE = '/^\sعرض سريع\s\S.*\sعلي\s|^\s(?!ال|مدير|مس[وؤ]*ل|مهندس|مقاول|استشاري|ممثل)((?!اللي|في)\S+\s){1,3}(اسمه|اسمها|باسم)\s|^\s(مجموعه|جروب|فولدر|مجلد|قسم|بند|مرحله|محتاج|محتاجين|عايز|عايزين|عاوزين|ناقصنا|نبغي|نبي)\s.*\s(اسمه|اسمها|باسم)\s/u';

    /** "Make Theqa the broker of Mahmoud", "and his broker is Theqa". */
    private const GIVES_A_ROLE = '/\sهو (ال)?(وسيط|مدير|مس[وؤ]*ل)\s|^\sو?(ال)?(وسيط|مدير)\s(بتاعه|بتاعها)\s|^\sو?(وسيطه|وسيطها|مديره|مديرها)\s/u';

    private const NUMBER_OF = '/\s(رقم|نمره|موبايل|جوال|ميل|سعر|price?|phone|number)\s(?!.*\d{2})/u';

    /** "The districts of Palm Tower", "the phone of Badr": to be seen. */
    private const NAMES_MANY = '/^\s(ال)(\p{L}+(ات|ين|ون)|احياء|فروع|مشاريع|بنود|عملاء|وسطاء|اقسام|طلبيات)\s(?!.*\d{2})|^\s(طلبات|اوامر|مهام|عملاء|مشاريع|فروع|اجازات|موظفين|مقاولين|منتجات|كوبونات|بنود|احياء)\s(?!.*\d{2})|^(?!.*\d{2}).*\sاللي (عندنا|شغالين|موجودين|موجوده)\s|^\s(رقم|نمره|موبايل|جوال|ايميل|عنوان)\s(?!.*\d{3})/u';

    /** "Issue a work order", and not "take him out of the project". */
    private const ISSUES = '/\s[وف]?(طلع|اصدر|issue)(ي|لي)?\s(?!.*\sمن\s)|\s(حدد|رتب)(ي|لي)?\s(زياره|موعد|ميعاد|اجتماع)\s/u';

    /** "The record of Layla's leaves", and not "record"; "did he come down to work". */
    private const SHOWS = '/\s(سجل (ال)?(ا+جا?ز(ات|ه)|حضور|غياب|مهام)|نزل(ت|و|وا)? (ال)?(شغل|دوام))\s/u';

    private const ABOUT_ATTENDANCE = '/\s(بصم|بصمت|حضر|حضرت|داوم|داومت|غايب|غايبه|غاب|متاخر|متاخره|تاخر|اتاخر|وصل|وصلت|جه|جت|اجا)\s/u';

    /** "Who will not be there": nobody is called "who". */
    private const STARTS_AS_QUESTION = '/^\s[وف]?(مين|منو|منهو|كام|كم|فين|وين|ايه|ايش|شو|who|where|which|when|how)\s/u';

    /** "Delete it, no don't delete it, only stop it". */
    private const ONLY_STOPS = '/[،,.]\s*لا\s+(?:(?:ما |لا )?م?ت\p{L}+\s+)?[وف]?(وقف|نيم|عطل|جمد|خبي|خفي|اخفي)(ه|ها|ي|يه|يها)?(\s|$)/u';

    /** "Make an update of her phone". */
    private const MAKES_A_CHANGE = '/\s[وف]?[انت]?(عمل|سوي?)(ي|لي)?\s(ال)?(update|edit|change|deactivate|activate|disable|enable|تعديل|تحديث|تغيير)\s/u';

    /** "Is it running or stopped". */
    private const EITHER = '/\s(شغال|شغاله|ماشي|نشط|فعال|موجود|موجوده)\s(ولا|او|or)\s/u';

    /** "Tasks of 14 February", "the work orders of the bridge". */
    private const IS_LIST = '/^\s(ال)?(تاسكات|مهام|مهمات|طلبات|اكواد|اعلانات|بانرات|مقاولين|اوامر|اجازات|عملاء|مشاريع|فروع|موظفين|منتجات|كوبونات|بنود|احياء|مخازن|زيارات)\s/u';

    /** "The district Roses, its right name is Nozha". */
    private const HAS_NEW_NAME = '/\s(اسمه|اسمها)\s(الصح|الصحيح|المظبوط|الجديد|بقي)\s/u';

    /** "The contractors in it": what "it" is was said in the story. */
    private const SPEAKS_OF_THE_STORY = '/\s(فيه|فيها|منه|منها|ليه|ليها|عنه|عنها|عليه|عليها|بتاعه|بتاعها|بتاعهم|عنده|عندها)\s|\s[وف]?\p{L}{2,}(رقمه|رقمها|امسحه|احذفه|وقفه|وقفها|شيله|شيلها)\s/u';

    private const GIVES_ONE = '/\s(خلي|خلو|غير|عدل|ضيف|زود|شيل|امسح|احذف|فعل|وقف|اقفل|انقل|حط)\p{L}{0,2}\s/u';

    /** "I'll let you rest after that", "you are the best": nothing to be done. */
    public const ASKS_NOTHING = '/^\s(و?بعدها |و?بعد كده )?ه?سيبك\s|^\s(انت|انتي|you are|you re)\s(the )?(احسن|اشطر|اذكي|افضل|اسوا|اغبي|غبي|حمار|شاطر|جامد|رائع|ممتاز|best|worst|stupid|great)\s|\s(ال)?(طقس|نكته|قصيده|ماتش|مضاد حيوي|باراسيتامول|دولار|weather|joke|poem)\s/u';

    /** "I forgot the phone of Badr": to be told. */
    private const FORGOT = '/\s(نسيت|ناسي|ناسيه|مش فاكر|مش فاكره|مش لاقي|مش لاقيه|ضاع مني)\s/u';

    /** "Details of the Dammam branch", "mail of Badr". */
    private const TELLS_OF = '/^\s(بيانات|تفاصيل|معلومات|ميل|رقم|موبايل|جوال|ايميل|details of|info of)\s(?!.*(\d{2}|@|جديد|بقي|يبقي|خلي|غير|عدل))/u';

    /** "Wireless headset 2052 riyals". */
    private const IS_PRICED = '/^\s(?!رقم|كوبون|سياس|امر|طلب)(\p{L}{3,}\s){1,4}\d{1,7}(\s(ريال|جنيه|درهم|دينار|sar|egp))?\s$/u';

    private const ENDS = '/\s[وفب]?[اتن]?(الغي|لغي|انهي|كنسل|فصل|تخلص|خلصنا|خلصت|فنش|فضيها|نحي|نحيو|فسخ|cancel|drop|get rid|take off|throw|kick|fire|sack)|مش (عايز|عاوز|محتاج)|م(ش )?بق\p{L}*ش|ما ?عاد|مالهاش لازمه|ملهاش لازمه|مش لازم|ملوش لازمه|معادش|استقال|مشي|ازال|شطب|محي|امحي|امحو|حذف|مسح|supprim|effac|elimin|borr|sil\s/u';

    private const STOPS = '/\s[وف]?[اتن]?((وقف|نيم|جمد|علق|قفل|سكر|stop|pause|disable|freeze)(ي|لي|ه|ها)?|عطل(ي|لي)?)\s/u';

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
        «عندنا براند كاسيو؟ وكمان هاني الزهراني انقله فرع مكة» ⇐
        show: عندنا براند كاسيو؟
        edit: انقل هاني الزهراني فرع مكة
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
        $question = $this->point($question);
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
        $asks = collect(preg_split('/\n|\s(?=(?:'.implode('|', self::DOES).'): )/', is_string($answer) ? $answer : ''))
            ->map(fn (string $line) => array_map(trim(...), explode(':', $line, 2)))
            ->filter(fn (array $line) => in_array($line[0], self::DOES, true) && ($line[1] ?? '') !== '')
            ->map(fn (array $line) => ['do' => $line[0], 'ask' => Str::limit($line[1], 500, '')])
            ->unique('ask')->values();
        // "The phone of Yusuf" beside "the phone of Yusuf became 055...": said twice.
        $asks = $asks->reject(fn (array $one) => $one['do'] === 'show' && $asks->contains(fn (array $other) => $other !== $one && str_starts_with(Words::plain($other['ask']).' ', Words::plain($one['ask']).' ')))
            ->take(self::MOST)->values();
        $isPoint = $question !== $this->point($question);
        $question = $this->point($question);
        // "Take off the manager and put Yusuf on it" is one change.
        if ($asks->count() > 1 && preg_match('/(شيل|امسح)\S*\s(ال)?مدير\s(?:\S+\s)?و(حط|خلي|عين|هات)/u', Words::plain($question))) {
            $asks = $asks->reject(fn (array $one) => preg_match('/^\s*(شيل|امسح)\S*\s(ال)?مدير(\s\S+)?\s*$/u', Words::plain($one['ask'])) === 1)->values();
        }
        $written = Words::plain(implode(' ', [...$before, $question]));
        $digits = fn (string $text) => preg_match_all('/\d+/', Words::plain($text), $found) ? $found[0] : [];

        if (array_diff($asks->flatMap(fn (array $one) => $digits($one['ask']))->all(), $digits($written)) !== []
            || $asks->every(fn (array $one) => $one['do'] === 'none')) {
            return [];
        }

        $asks = $this->inTheirWords($asks, $question);
        // The same message twice over, as what to look at and what to change: "make Khaled the broker of Noor".
        if ($asks->count() > 1 && $this->isShort($question) && ! preg_match('/[،,.؟?+&\n:]/u', rtrim($question, " .?!\n")) && $this->splits($question) < 2) {
            $asks = $asks->sortBy(fn (array $one) => in_array($one['do'], ['show', 'none'], true))->take(1)->map(fn (array $one) => ['do' => self::isQuestion($question) ? 'show' : $one['do'], 'ask' => $question])->values();
        }

        // Its summary of a short message may leave out a word that matters: "the leaves that were refused".
        if ($asks->count() === 1 && $this->isShort($question) && (! $isPoint || ($this->isFrom($asks->first()['ask'], $written) && ! preg_match(self::SPEAKS_OF_THE_STORY, ' '.Words::plain($question).' ')))) {
            return [[...$asks->first(), 'ask' => $question]];
        }

        return $asks->reject(fn (array $one) => $one['do'] === 'none')
            // Arabic in Latin letters comes back in Arabic ones at times, and both are fine.
            ->filter(fn (array $one) => $this->isFrom($one['ask'], $written))
            ->values()->all();
    }

    /**
     * "Yusuf takes the mall and by the way where is Ofoq": the two requests in one, by the words that tie them.
     * Empty when the second only goes on with the first, as in "... and his number is ...".
     *
     * @return list<string>
     */
    public function parts(string $ask): array
    {
        // "Move her too", "and after that I'll let you rest": no second request.
        $ties = str_replace(['|كمان|', '|وبعدها|'], ['|', '|'], self::JOINS);
        $parts = array_values(array_filter(array_map(trim(...), preg_split($ties, $ask)), filled(...)));
        $goesOn = fn (string $part) => preg_match('/^(و|ب)?(رقم|فرع|سعر|عنوان|وصف|ايميل|اسم|موبايل|جوال|مدير|مسما|وظيفت|كود|مخزون)(ه|ها|هم)\s|^\S+\s$|^(علي|في|من|ل|الي)\s/u', Words::plain($part).' ') === 1;

        return count($parts) < 2 || count($parts) > self::MOST || array_filter(array_slice($parts, 1), $goesOn) !== [] ? [] : $parts;
    }

    /** What is left of a long message once the story is over. */
    public function point(string $question): string
    {
        $count = fn (string $text) => (int) preg_match_all('/[\p{L}\p{N}]+/u', $text);

        return preg_match(self::TO_THE_POINT, trim($question), $found) && $count($found[1]) > 0 && $count($question) - $count($found[1]) > self::STORY ? $found[1] : $question;
    }

    /**
     * "The stock of the blender = 30 and then ...": the model leaves out the 30. Where the message falls apart
     * into as many requests as it found, each is taken as it was written.
     *
     * @param  Collection<int, array{do: string, ask: string}>  $asks
     * @return Collection<int, array{do: string, ask: string}>
     */
    private function inTheirWords(Collection $asks, string $question): Collection
    {
        $parts = array_values(array_filter(array_map(trim(...), preg_split(self::JOINS, $question)), filled(...)));
        $words = fn (string $text) => array_filter(preg_split('/[^\p{L}\p{N}]+/u', Words::plain($text)), fn (string $word) => mb_strlen($word) > 2);
        $isWhole = count($parts) > 1 && count($parts) === $asks->count()
            && $asks->every(fn (array $one, int $at) => array_diff($words($one['ask']), $words($parts[$at])) === []);
        if ($isWhole) {
            return $asks->map(fn (array $one, int $at) => [...$one, 'ask' => $parts[$at]]);
        }
        // It says one of them in other words, leaves one out or has one too many: what was written counts.
        $parts = $asks->count() > 1 ? $this->parts($question) : [];

        return $parts === [] ? $asks : collect($parts)->map(function (string $part, int $at) use ($asks, $words) {
            $shared = fn (array $one) => count(array_intersect($words($one['ask']), $words($part)));
            $best = $asks->sortByDesc($shared)->values()->first();
            $best = $shared($best) > 0 ? $best : $asks[$at] ?? null;
            // "And move him to Jeddah": who he is was said before, and the model wrote it out.
            $isOfHim = $best !== null && preg_match('/^\s*و?\p{L}{2,}(?:ه|ها|هم)(?:\s|$)/u', $part) === 1;

            return ['do' => $best['do'] ?? 'show', 'ask' => $isOfHim ? $best['ask'] : $part];
        });
    }

    private function splits(string $question): int
    {
        return count(array_filter(array_map(trim(...), preg_split(self::JOINS, $question)), filled(...)));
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
        $words = ' '.preg_replace('/[^\p{L}\p{N}]+/u', ' ', preg_replace('/\s(اسمه|اسمها|باسم|called|named)\s.*$|(?<=\sسميه|\sسميها)\s.*$/u', '', Words::plain(Franco::read($ask) ?? $ask))).' ';
        $isChange = in_array($do, ['add', 'edit', 'delete'], true);
        // "Coupon Ramadan, raise it to 30" adds nothing.
        $isNew = preg_match(ChangeRecordTool::ADDS, $words) === 1 && ! preg_match(ChangeRecordTool::ADDS_TO_IT, $words);

        return match (true) {
            $isChange && ! $isOrder && preg_match(self::STARTS_AS_QUESTION, $words) === 1,
            ($isChange || $isOrder) && preg_match(self::IS_LIST, $words) === 1 && ! preg_match(self::RENAMES, ' '.Words::plain($ask).' ') && ! preg_match(self::GIVES_ONE, $words) && ! preg_match(self::MAY_BE_NEW, ' '.Words::plain($ask).' '),
            $isChange && preg_match(self::EITHER, $words) === 1 => 'show',
            preg_match(self::HAS_NEW_NAME, ' '.Words::plain($ask).' ') === 1 => 'edit',
            ($isChange || $isOrder) && (preg_match(self::ONLY_STOPS, Words::plain($ask)) === 1 || preg_match(self::MAKES_A_CHANGE, $words) === 1) => 'edit',
            $do === 'show' && preg_match('/^\s(خبر|اعلان|بانر)\s(\S+\s){0,3}(عنوانه|عنوانها|نصه)\s/u', ' '.Words::plain($ask).' ') === 1,
            $do === 'edit' && $isOrder && preg_match('/\sسجل(ي|لي)?\s(ال)?(موظف|موظفه|عميل|وسيط|مقاول)\s(?!.*(بقي|اتغير|جديده|حضور|غياب|انصراف))(\S+\s){3,}/u', $words) === 1,
            // "Record a holiday called Flag Day". The word is also the one for a history.
            $do === 'show' && preg_match('/^\sسجل(ي|لي)?\s\S+\s(\S+\s)?(اسمه|اسمها|باسم)\s/u', ' '.Words::plain($ask).' ') === 1 => 'add',
            preg_match(self::FORGOT, $words) === 1 && ! preg_match('/\d{3}/', $words), $isChange && preg_match(self::TELLS_OF, $words) === 1 => 'show',
            // "The leaves that were approved": to be read, and none to be asked for.
            $do === 'leave' && preg_match('/\s(ال)?(اجازات|طلبات)\s/u', $words) === 1 && GetLeavesTool::meantBy($ask) !== null => 'show',
            $do === 'leave' && preg_match('/\s(ورايا|عليا|مهام|تاسكات|مهامي|تاسكاتي)\s/u', $words) === 1 && ! preg_match('/\s(ا?جازه|leave|off)\s/u', $words) => 'show',
            $do === 'leave' && preg_match(self::DELETES, $words) === 1 => 'delete',
            $do === 'add' && ! $isNew && preg_match(self::IS_PRICED, $words) === 1 => 'edit',
            // "A policy called Housing Advance, at most 27000": nobody said that it is there.
            $do === 'edit' && ! $isNew && preg_match(self::NEW_ONE, ' '.Words::plain($ask).' ') === 1 && ! preg_match(self::RENAMES, ' '.Words::plain($ask).' ') => 'add',
            // "Stop the client Noor", "the leaves that were cancelled": nothing in it says to delete.
            $do === 'delete' && preg_match(self::STOPS, $words) === 1 && ! preg_match(self::DELETES, $words) && ! preg_match(ChangeRecordTool::TAKES_AWAY, $words) => 'edit',
            $do === 'delete' && ! preg_match(self::DELETES, $words) && ! preg_match(ChangeRecordTool::TAKES_AWAY, $words) && ! preg_match(self::ENDS, $words) && preg_match('/\p{Arabic}/u', $words) === 1 => $isOrder ? 'edit' : 'show',
            $do === 'delete' && preg_match('/^\s(ال)?\S+ات\s(اللي|التي|يلي)\s/u', $words) === 1, $do === 'leave' && preg_match('/\s(مين|منو|who)\s/u', $words) === 1 => 'show',
            // "The broker Khaled": who he is, and no new one.
            $do === 'add' && ! $isOrder && ! $isNew && preg_match('/^\s(ال)(وسيط|عميل|موظف|مقاول|مهندس)\s(\S+\s){1,3}$/u', $words) === 1 => 'show',
            // "Take off the manager and put Yusuf": the project itself stays.
            $isChange && preg_match(ChangeRecordTool::TAKES_OUT_A_VALUE, $words) === 1, $do === 'add' && preg_match(self::GIVES_A_ROLE, $words) === 1 => 'edit',
            $isChange && ! $isOrder && preg_match(self::NUMBER_OF, $words) === 1 => 'show',
            $isChange && ! $isOrder && preg_match(self::ABOUT_ATTENDANCE, $words) === 1 => 'show',
            preg_match(self::SHOWS, $words) === 1 => 'show',
            // "Delete it, no only stop it": the model knows what was settled on.
            ! $isChange && ! $isOrder, $do === 'leave', $isChange && preg_match('/[،,.]\s*لا\s/u', $ask) === 1 => $do,
            preg_match(self::DELETES, $words) === 1 => 'delete',
            preg_match(self::SWITCHES, $words) === 1 => 'edit',
            preg_match(self::ISSUES, $words) === 1 => 'add',
            preg_match(self::RENAMES, $words) === 1 && ! $isNew => 'edit',
            // "The districts of Palm Tower": nothing in it is to be made, or has a new value.
            $do === 'add' && ! $isNew && preg_match(self::NAMES_MANY, $words) === 1 => 'show',
            $do === 'add' && ! $isNew && $isOrder && ! preg_match(self::MAY_BE_NEW, ' '.Words::plain($ask).' ') && ! preg_match(self::NEW_ONE, ' '.Words::plain($ask).' ') => 'edit',
            $isChange => $do,
            preg_match(ChangeRecordTool::TAKES_AWAY, $words) === 1 && $this->isShort($ask) => 'delete',
            $isNew, preg_match('/\s(عايز|عاوز|محتاج|ابغي|ابي|بدي)\s\S+\s\S+\sعلي (ال)?مشروع\s/u', $words) === 1, preg_match(self::NEW_ONE, ' '.Words::plain($ask).' ') === 1 => 'add',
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

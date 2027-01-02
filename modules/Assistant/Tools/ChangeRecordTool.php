<?php

declare(strict_types=1);

namespace Modules\Assistant\Tools;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Modules\Assistant\Contracts\WriteTool;
use Modules\Assistant\DTO\Proposal;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Exceptions\NotReady;
use Modules\Assistant\Records\Field;
use Modules\Assistant\Records\Record;
use Modules\Assistant\Services\ProjectAccess;
use Modules\Assistant\Services\RecordCatalog;
use Modules\Assistant\Services\RecordForm;
use Modules\Assistant\Services\RecordPermissions;
use Modules\Assistant\Services\ScreenRequest;
use Modules\Assistant\Support\Picker;
use Modules\Assistant\Support\Words;

/**
 * Adds, edits or deletes one record of any kind in the catalog. What is asked, allowed and refused is
 * decided by the API route of its screen.
 */
class ChangeRecordTool implements WriteTool
{
    private const ACTIONS = ['add', 'edit', 'delete'];

    /** "وامسح التاني كمان": not a name, but one that was mentioned. */
    private const POINTS_AT_THE_OTHER = ['التاني', 'الثاني', 'the second', 'the other'];

    private const POINTS_AT = [...self::POINTS_AT_THE_OTHER, 'التانيه', 'الثانيه', 'الاول', 'الاولي', 'الاخير', 'الاخيره', 'ده', 'دا', 'دي', 'هذا', 'هذه', 'it', 'this', 'that'];

    public const TAKES_AWAY = '/\s[وفب]?[اتن]?(شيل|امسح|احذف|طلع|خرج|سحب|طرد|استبعد|مشي|remove|delete|take|kick)(ه|ها|هم|وه|وها|ي|يه|يها|لي)?\s/u';

    public const ADDS = '/\s[وف]?([انت]?(ضيف|سجل|زود|عين|عمل|كريت|ضم|فتح|نزل|دخل)|دخلنا|بقي عندنا|اضف|انشئ|اضافه|تسجيل|تعيين|add|create|new|hire|(ال)?جديده?)(ه|ها|ي|لي)?\s/u';

    /** "Raise it to 30", "add a second number to Fatima": something more of one that is there. */
    public const ADDS_TO_IT = '/\s[وف]?زود(ه|ها)?\s(ل|الي)\s?\S|\s[وف]?[انت]?(ضيف|زود|سجل|حط|اضف|add)(ي|لي)?\s(ال)?(رقم|جوال|موبايل|تليفون|نمره|ايميل)\s(.*\s)?ل\p{L}+|\sadd (a |an )?(second |another |spare )?(number|phone|mobile|email)\s.*\s(to|for)\s/u';

    /** "Remove the manager of the project": one thing in it, and never the whole of it. */
    public const TAKES_OUT_A_VALUE = '/\s[وفب]?[اتن]?(شيل|مسح|امسح|احذف|الغي|remove|delete)(ي|لي)?\s(ال|the )?(مدير|مديره|رقم|جوال|موبايل|ايميل|عنوان|وصف|سعر|تاريخ|manager|phone|email|address|description|price|date)(ه|ها)?\s/u';

    /** A number beside the one they have. */
    private const SECOND_NUMBER = '/\s(تاني|ثاني|احتياطي|اخر|بديل|second|another|spare|other)\s/u';

    private const HIDES = '/\s[وف]?(خبي|خفي|اخفي|اخفاء|hide)(ه|ها|ي|لي)?\s/u';

    private const SWITCHES_OFF = '/^(?!.*\s(شغل|فعل|رجع|رجعي|enable|activate)\s).*\s[وف]?[انتي]?(وقف|عطل|سكر|نيم|جمد|علق|خبي|خفي|اخفي|اخفاء|ايقاف|تعطيل|تجميد|stop|pause|disable|hide|freeze)(ه|ها|ي|لي)?\s/u';

    private const STOPS = '/\s[وف]?([انتي]?وقف|عطل|سكر|stop|pause|disable)(ه|ها|ي|لي)?\s/u';

    private const PEOPLE = ['employee', 'client', 'broker'];

    public const SAME_FIELD = ['code' => ['job_code', 'number'], 'status' => ['active', 'is_active'], 'district' => ['neighborhood'], 'active' => ['is_active', 'status'], 'title' => ['name'], 'name' => ['title', 'number'], 'mobile' => ['phone'], 'discount' => ['discount_value', 'discount_amount'], 'discount_value' => ['discount_amount'], 'discount_amount' => ['discount_value'], 'quantity' => ['stock'], 'end_date' => ['expire_date', 'permit_end_date', 'to'], 'expire_date' => ['end_date'], 'expiry_date' => ['expire_date', 'end_date'], 'date' => ['start_date', 'from'], 'start_date' => ['from', 'permit_start_date'], 'value' => ['project_value', 'discount_amount'], 'price' => ['project_value']];

    public function __construct(
        private readonly RecordCatalog $catalog,
        private readonly RecordForm $form,
        private readonly ScreenRequest $screen,
        private readonly RecordPermissions $permissions,
    ) {}

    public function name(): string
    {
        return 'change_record';
    }

    public function description(): string
    {
        return "يجهز إضافة أو تعديل أو حذف سجل واحد من هذه الأنواع. كل نوع بعده الحقول التي يقبلها:\n".$this->catalog->guide();
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'action' => ['type' => 'string', 'enum' => self::ACTIONS],
                'type' => ['type' => 'string', 'enum' => array_keys($this->catalog->all())],
                'name' => ['type' => 'string', 'description' => 'اسم السجل الموجود الآن، للتعديل والحذف فقط. لو هو داخل مشروع ذكره المستخدم اكتب المشروع في values.project'],
                'values' => [
                    'type' => 'object',
                    'description' => 'للإضافة والتعديل: الحقول التي ذكرها المستخدم فقط. الحقل الذي يشير لسجل آخر يُكتب باسمه. التاريخ YYYY-MM-DD، ونعم/لا true أو false، واسم المدينة بالإنجليزي. الحقول المنتهية بـ _en اكتب ترجمتها أنت.',
                    'additionalProperties' => true,
                ],
            ],
            'required' => ['action', 'type'],
        ];
    }

    public function rules(): array
    {
        return [
            'action' => ['required', 'in:'.implode(',', self::ACTIONS)],
            'type' => ['required', 'string', 'in:'.implode(',', array_keys($this->catalog->all()))],
            'name' => ['nullable', 'string', 'max:255'],
            'values' => ['nullable', 'array', 'max:40'],
        ];
    }

    /**
     * Adding the same record again, with something more or different, is a change of it.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $done  the arguments of the change before
     * @return array<string, mixed>
     */
    public function goingOn(array $arguments, array $done): array
    {
        $values = $arguments['values'] ?? [];
        $added = $done['values'] ?? [];
        $same = fn (mixed $one, mixed $other) => json_encode($one) === json_encode($other);
        $within = $this->record($arguments)->within ?? '';
        $changes = array_filter($values, fn (mixed $value, string $field) => ! $same($value, $added[$field] ?? null), ARRAY_FILTER_USE_BOTH);

        if ($arguments['action'] !== 'add' || $done['action'] !== 'add' || $arguments['type'] !== $done['type'] || $changes === []
            || $this->nameIn($values) === '' || $this->nameIn($values) !== $this->nameIn($added) || ! $same($values[$within] ?? null, $added[$within] ?? null)) {
            return $arguments;
        }

        return ['action' => 'edit', 'type' => $arguments['type'], 'name' => $this->nameIn($values), 'values' => $changes + Arr::only($values, $within)];
    }

    /**
     * The name of a new one belongs with its values. The model puts it beside them now and then.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function tidy(array $arguments): array
    {
        $name = trim((string) ($arguments['name'] ?? ''));
        if ($arguments['action'] !== 'add' || $name === '' || $this->nameIn($arguments['values'] ?? []) !== '') {
            return $arguments;
        }
        $offered = array_column($this->record($arguments)->offered('add'), 'name');
        $named = match (true) {
            in_array('first_name', $offered, true) => array_filter(['first_name' => Str::before($name, ' '), 'last_name' => Str::after($name, ' ') === $name ? null : Str::after($name, ' ')]),
            in_array('name', $offered, true) => ['name' => $name],
            in_array('title', $offered, true) => ['title' => $name],
            default => [],
        };

        return [...Arr::except($arguments, $named === [] ? [] : ['name']), 'values' => [...$named, ...$arguments['values'] ?? []]];
    }

    /**
     * The model changes a name now and then, or makes one up. What the user wrote counts: after "called"
     * if it is there, and a name of which they wrote nothing at all is asked for.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function asWritten(array $arguments, string $said): array
    {
        $values = $arguments['values'] ?? [];
        $keys = array_values(array_filter(isset($values['first_name']) ? ['first_name', 'last_name'] : ['name', 'title'], fn (string $key) => is_string($values[$key] ?? null) && $values[$key] !== ''));
        $name = implode(' ', array_map(fn (string $key) => trim($values[$key]), $keys));
        $plain = Words::plain($said);
        $words = preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY);
        $isSaid = fn (string $word) => str_contains($plain, Words::bare($word));
        // In other letters it is a translation.
        if ($words === [] || preg_match('/\p{Arabic}/u', $name) !== preg_match('/\p{Arabic}/u', $said) || Arr::first($words, fn (string $word) => ! $isSaid($word)) === null) {
            return $arguments;
        }

        $word = '[^\s،,.؛:؟?!]+';
        $written = preg_match_all('/(?:اسمه|اسمها|إسمه|باسم|called|named)\s+('.$word.'(?:\s+'.$word.'){'.(count($words) - 1).'})/ui', $said, $found) ? end($found[1]) : null;
        if ($written !== null && self::isAlike($written, $name)) {
            $new = count($keys) === 2 ? array_combine($keys, [Str::before($written, ' '), Str::after($written, ' ')]) : [$keys[0] => $written];

            return [...$arguments, 'values' => [...$values, ...$new]];
        }

        return Arr::first($words, $isSaid) === null ? [...$arguments, 'values' => Arr::except($values, $keys)] : $arguments;
    }

    /**
     * "Delete Mahmoud": nothing says if that is an employee or a client, so the one who is there is meant.
     * "Stop Summer Sale" is the coupon with that name, when there is nothing else with it.
     * Taking Sami off a project he is not seen in never becomes deleting Sami, and a kind that was named stays.
     *
     * @param  array<string, mixed>  $arguments
     * @param  string  $message  what the user wrote now
     * @param  Closure  $mayBe  fn (array $arguments): bool, if the user may do that
     * @return array<string, mixed>
     */
    public function ofItsKind(array $arguments, Viewer $viewer, string $message, Closure $mayBe): array
    {
        // "He moved to another project, so take him off this one": what can't be edited, only taken away.
        $routes = $this->catalog->find($arguments['type'])?->routes ?? [];
        $changes = Arr::except($arguments['values'] ?? [], ['project', 'status', 'active']);
        $isOnlyOff = ! isset($routes['edit']) || (ProjectAccess::keeps($arguments['type']) && $changes === []);
        if ($arguments['action'] === 'edit' && $isOnlyOff && isset($routes['delete']) && preg_match(self::TAKES_AWAY, ' '.Words::plain($message).' ')) {
            $arguments['action'] = 'delete';
        }

        if ($arguments['action'] === 'delete' && isset($routes['edit']) && preg_match(self::TAKES_OUT_A_VALUE, ' '.Words::plain($message).' ')) {
            $arguments['action'] = 'edit';
        }

        $plain = ' '.Words::plain($message).' ';
        // "Make Khaled the broker of the client Mahmoud": the client changes, whatever the model makes of it.
        if ($arguments['action'] !== 'delete' && in_array($arguments['type'], ['client', 'broker'], true)
            && preg_match('/\s(?:خلي|حط|عين|سجل)(?:ي|لي)?\s(\S.*?)\s(?:هو\s)?(?:ال)?وسيط\s(?:بتاع |علي |ل|لل|مع )?\s?(?:ال)?(?:عميل|زبون)\s(\S.*?)\s*$/u', $plain, $found)) {
            return [...$arguments, 'action' => 'edit', 'type' => 'client', 'name' => Words::original($found[2], $message), 'values' => ['broker' => Words::original($found[1], $message)]];
        }
        // "Call the project Bridge Asil Factory": a new name, and no other field.
        if ($arguments['action'] === 'edit' && ! isset($arguments['values']['name']) && ! isset($arguments['values']['title']) && preg_match('/\s[وف]?[انت]?سمي?\s\S.*\s(?:ل|الي)\s(\S.*?)\s*$/u', $plain, $found)
            && ! str_contains($found[1], ' ل ')) {
            $arguments['values'] = [...Arr::only($arguments['values'] ?? [], 'project'), 'name' => Words::original($found[1], $message)];
        }
        // "Call it Midea": its name, and not only the one for English screens.
        if ($arguments['action'] === 'edit' && array_diff(array_keys($arguments['values'] ?? []), ['project']) === ['name_en'] && ! preg_match('/(انجليز|انقليز|english|name_en)/u', $plain)) {
            $arguments['values'] = [...Arr::except($arguments['values'], 'name_en'), 'name' => $arguments['values']['name_en']];
        }
        // "emsa7 brand samsung".
        if (filled($arguments['name'] ?? null)) {
            $arguments['name'] = preg_replace('/^(the )?'.str_replace('_', ' ', preg_quote($arguments['type'])).'\s+(?=\S{3})/iu', '', trim((string) $arguments['name']));
        }
        // "Put the coupon to sleep" is off, whatever the model makes of it.
        if ($arguments['action'] === 'edit' && preg_match(self::SWITCHES_OFF, ' '.Words::plain($message).' ')) {
            $arguments['values'] = array_map(fn (mixed $value) => match (true) {
                $value === true => false,
                // "Stop Sami, no no Noura": she is the one to stop, and is not to be put back.
                $value === 'active' && ! preg_match('/\s[وف]?(فعل|شغل|رجع|activate|enable)/u', $plain) => 'inactive',
                in_array($value, ['pending', 'suspended', 'paused', 'frozen', 'disabled'], true) => 'inactive',
                default => $value,
            }, $arguments['values'] ?? []);
        }
        $arguments = $this->notItsKind($arguments, $message);
        // "Take Badr off the team of Palm Tower": he leaves the project, and not the company.
        if ($arguments['type'] === 'employee' && $arguments['action'] === 'delete' && filled($arguments['name'] ?? null)
            && preg_match('/\sمن\s(?:ال)?(?:فريق|مشروع|كادر|تيم)(?:\sمشروع)?\s(\S.*?)\s*[.،,!]?\s*$|\sfrom\s(?:the\s)?(?:project|team)(?:\sof)?\s(\S.*?)\s*$/u', $plain, $found)) {
            $arguments = ['action' => 'delete', 'type' => 'project_employee', 'name' => $arguments['name'], 'values' => ['project' => $arguments['values']['project'] ?? ($found[2] ?? $found[1])]];
        }
        if ($arguments['type'] === 'project_employee' && is_array($arguments['values']['employees'] ?? null) && count($arguments['values']['employees']) === 1) {
            $arguments['values']['employees'] = Arr::first($arguments['values']['employees']);
        }
        // "Add Noura to the team": the verb is no part of the name.
        if ($arguments['type'] === 'project_employee' && is_string($arguments['values']['employees'] ?? null)) {
            $arguments['values']['employees'] = Words::withoutVerb($arguments['values']['employees']) ?? $arguments['values']['employees'];
        }
        // "Put Noura as the manager of the project": more than one of its people.
        if ($arguments['type'] === 'project_employee' && $arguments['action'] === 'add' && is_string($arguments['values']['employees'] ?? null) && filled($arguments['values']['project'] ?? null)
            && preg_match('/\s(ال)?مدير\s(علي|ل|في|علي ال)?\s?\S*مشروع\s|\smanager\s(of|for)\s/u', $plain)) {
            $arguments = ['action' => 'edit', 'type' => 'project', 'name' => $arguments['values']['project'], 'values' => ['manager' => $arguments['values']['employees']]];
        }
        $arguments = $this->inItsProject($arguments, $viewer);
        // "Make Fatma the manager of Palm Tower": that is no job title of hers.
        if ($arguments['type'] === 'employee' && $arguments['action'] === 'edit' && preg_match('/^(?:ال)?مدير(?:ه|ة)?\s+(?:(?:ل|علي|على)\s*)?(?:(?:ال)?مشروع\s+)?(\S{2}.*)$/u', trim((string) ($arguments['values']['job_title'] ?? '')), $of)
            && ($project = $this->projectCalled($of[1], $viewer)) !== null) {
            $arguments['values'] = ['project' => $project];
        }
        // "The manager of the bridge will be Raed": a project by that name, and no branch.
        if (in_array($arguments['type'], ['branch', 'management'], true) && $arguments['action'] === 'edit' && filled($arguments['values']['manager'] ?? null)
            && ($project = $this->projectCalled((string) ($arguments['name'] ?? ''), $viewer)) !== null) {
            $arguments = ['action' => 'edit', 'type' => 'project', 'name' => $project, 'values' => ['manager' => $arguments['values']['manager']]];
        }
        // "Badr takes the mall": it is the project that changes.
        $project = $arguments['type'] === 'employee' && $arguments['action'] !== 'delete' ? $arguments['values']['project'] ?? null : null;
        $who = $arguments['name'] ?? trim(($arguments['values']['first_name'] ?? '').' '.($arguments['values']['last_name'] ?? ''));
        if (filled($project) && filled($who)) {
            $arguments = preg_match('/\s([يت]مسك|[يت]دير|مدير|مس[وؤ]*ل|manage\w*)\s/u', ' '.Words::plain($message).' ')
                ? ['action' => 'edit', 'type' => 'project', 'name' => $project, 'values' => ['manager' => $who]]
                : ['action' => 'add', 'type' => 'project_employee', 'values' => ['project' => $project, 'employees' => $who]];
        }
        // "Make Gamal the broker of Noor": the client changes.
        if ($arguments['action'] === 'edit' && $arguments['type'] === 'broker' && filled($arguments['values']['client'] ?? null) && filled($arguments['name'] ?? null)) {
            $arguments = [...$arguments, 'type' => 'client', 'name' => $arguments['values']['client'], 'values' => ['broker' => $arguments['name']]];
        }
        $arguments = $this->named($arguments, $viewer);
        // "He moved to Falastin Street" is no branch, and "the building of Ofoq 95" no name.
        $street = Arr::first(Arr::only($arguments['values'] ?? [], ['branch', 'branches', 'address']), fn (mixed $value) => is_string($value) && preg_match('/^شارع\s/u', trim($value)) === 1);
        if ($street !== null && in_array($arguments['type'], ['client', 'broker'], true)) {
            $arguments['values'] = [...Arr::except($arguments['values'], ['branch', 'branches', 'address']), 'street' => $street];
        }
        if ($arguments['action'] === 'edit' && $arguments['type'] === 'client' && preg_match('/\s(?:ال)?(?:مبني|رقم (?:ال)?مبني)\s\S.*\s(\d+)\s*$/u', $plain, $found)) {
            $arguments = [...$arguments, 'name' => preg_replace('/\s+[\d٠-٩]+$/u', '', trim((string) ($arguments['name'] ?? ''))), 'values' => ['building_number' => $found[1]]];
        }
        // "Can we call the brand Samsung Honor?": the one that is there, and then its new name.
        if ($arguments['action'] === 'edit' && ($arguments['values'] ?? []) === [] && preg_match('/\s[وف]?[نتا]?سمي(ه|ها)?\s|\srename\s/u', $plain)) {
            $isStart = fn (?string $one) => filled($one) && str_starts_with(Words::plain($arguments['name'] ?? null), Words::plain($one).' ');
            $old = $this->record($arguments)->lookup->names($viewer, [], null)->filter($isStart)->unique();
            if ($old->count() === 1) {
                $arguments = [...$arguments, 'name' => $old->first(), 'values' => ['name' => trim(mb_substr(trim($arguments['name']), mb_strlen(trim($old->first()))))]];
            }
        }
        // "A leave type called Companion without pay": how it is paid, and not its name.
        $paid = '(?:ب(?:راتب|مرتب|[أا]جر)|(بدون|من غير|بلا) ?(?:راتب|مرتب|[أا]جر)|(غير |مش )?مدفوع[هة]?(?: (?:ال)?(?:راتب|[أا]جر))?|(un)?paid)';
        if ($arguments['type'] === 'leave_type' && $arguments['action'] !== 'delete' && preg_match("/\\s{$paid}\\s/ui", ' '.Words::plain($message).' ', $how)) {
            $arguments['values'] = [...array_map(fn (mixed $value) => is_string($value) ? preg_replace("/\\s+{$paid}$/ui", '', trim($value)) : $value, $arguments['values'] ?? []), 'paid' => implode('', array_slice($how, 1)) === ''];
        }
        // "The register of Mahmoud becomes 5769291144": a long number that is no phone.
        if (in_array($arguments['type'], ['client', 'broker'], true) && $arguments['action'] === 'edit' && isset($arguments['values']['phone']) && ! isset($arguments['values']['registration_number'])
            && preg_match('/\s(ال)?سجل\s/u', ' '.Words::plain($message).' ')) {
            $arguments['values'] = [...Arr::except($arguments['values'], 'phone'), 'registration_number' => $arguments['values']['phone']];
        }
        // "Site coordinator under engineering jobs", "feasibility studies in designs".
        $group = ['job_title' => 'job_type', 'website_service' => 'category'][$arguments['type']] ?? null;
        if ($group !== null && $arguments['action'] === 'add' && blank($arguments['values'][$group] ?? null) && preg_match('/^(.{3,}?)\s(?:تحت|ضمن|تبع|under)\s(.{3,})$/u', (string) ($arguments['values']['name'] ?? ''), $found)) {
            $arguments['values'] = [...$arguments['values'], 'name' => $found[1], $group => $found[2]];
        }
        // "The description of the forum: make it registration is open": the words, and not who sees it.
        if ($arguments['action'] === 'edit' && blank($arguments['values']['description'] ?? null) && preg_match('/^\s(?:وصف|نبذه|الوصف)\s\S.*?\s(?:خليه|خليها|يبقي|تبقي|بقي)\s(\S.*?)\s*$/u', $plain, $found)
            && collect($this->record($arguments)->fields)->contains(fn (Field $field) => $field->name === 'description')) {
            $arguments['values'] = [...Arr::only($arguments['values'] ?? [], 'project'), 'description' => Words::original($found[1], $message)];
        }
        // "Wireless headset 857": its price. A code would have been called one.
        if ($arguments['type'] === 'product' && array_keys(Arr::except($arguments['values'] ?? [], ['name'])) === ['sku'] && is_numeric($arguments['values']['sku']) && ! preg_match('/(كود|رمز|باركود|sku|code)/iu', $message)) {
            $arguments['values'] = [...Arr::except($arguments['values'], 'sku'), 'price' => $arguments['values']['sku']];
        }
        // "Send Noura to the branch of Jeddah", and the model wrote no change.
        if ($arguments['type'] === 'employee' && $arguments['action'] !== 'delete' && filled($arguments['name'] ?? null) && ($arguments['values'] ?? []) === [] && preg_match('/\sفرع\s(\S.*?)\s*$/u', $plain, $found)) {
            $arguments['values'] = ['branch' => Words::original($found[1], $message)];
        }
        // "The employee called Algohani", whose first name is "باسم".
        if ($arguments['type'] === 'employee' && $arguments['action'] === 'add' && filled($arguments['values']['first_name'] ?? null) && blank($arguments['values']['last_name'] ?? null)
            && preg_match('/(موظف|موظفه)\sباسم\s'.preg_quote(Words::plain($arguments['values']['first_name']), '/').'\s/u', $plain)) {
            $arguments['values'] = [...$arguments['values'], 'first_name' => 'باسم', 'last_name' => $arguments['values']['first_name']];
        }
        // Hidden is not out of stock.
        if ($arguments['action'] === 'edit' && preg_match(self::HIDES, ' '.Words::plain($message).' ')
            && in_array('visible', array_column($this->record($arguments)->offered('edit'), 'name'), true)) {
            $arguments['values'] = ['visible' => false];
        }
        $arguments = $this->addedOrEdited($arguments, $viewer, $message);

        $arguments = $this->worksHere($arguments, $viewer, $message);

        $name = $arguments['name'] ?? null;
        // "إخفاء الشاشة الذكية" as a name.
        if ($arguments['action'] !== 'add' && ($short = Words::withoutVerb($name)) !== null && $this->record($arguments)->lookup->names($viewer, [], $name)->doesntContain(fn (?string $one) => Words::plain($one) === Words::plain($name))) {
            $arguments['name'] = $name = $short;
        }
        if ($arguments['action'] === 'add' || blank($name) || mb_strlen(Words::plain($name)) < 3 || ProjectAccess::keeps($arguments['type'])) {
            return $arguments;
        }
        // "Change the job title of Layla to engineer": not the title itself, but the one she has.
        if ($arguments['action'] === 'edit' && $this->isOfSomeone($arguments, $viewer) && $mayBe([...$arguments, 'type' => 'employee'])) {
            return [...$arguments, 'type' => 'employee', 'values' => [$arguments['type'] => $arguments['values']['name']]];
        }
        // "The coupon Opening Offer" says "offer", and no "flash offer".
        $kind = array_map(Words::bare(...), explode(' ', Str::before($this->record($arguments)->label(), ' في ')));
        if (array_diff($kind, array_map(Words::bare(...), preg_split('/[^\p{L}]+/u', $message))) === []) {
            return $arguments;
        }
        $found = function (string $type) use ($viewer, &$name) {
            return Picker::matches($this->catalog->find($type)->lookup->names($viewer, [], $name), $name);
        };
        if ($found($arguments['type'])->isNotEmpty() || Words::withoutKind($name, $this->record($arguments)->label()) !== null) {
            return $arguments;
        }

        $isSame = fn (string ...$names) => count(array_unique(array_map(fn (string $one) => implode(' ', array_map(Words::bare(...), explode(' ', $one))), $names))) === 1;
        $arePeople = in_array($arguments['type'], self::PEOPLE, true);
        $name = $arePeople && ! collect(self::PEOPLE)->contains(fn (string $type) => $found($type)->isNotEmpty()) && count(explode(' ', $name)) > 2 ? Str::after($name, ' ') : $name;
        $others = collect($arePeople ? self::PEOPLE : array_keys($this->catalog->all()))
            ->reject(fn (string $type) => $type === $arguments['type'] || ! $mayBe([...$arguments, 'type' => $type]))
            ->filter(fn (string $type) => $found($type)->contains(fn (string $title) => $arePeople || $isSame($title, $name)));

        if ($others->count() !== 1) {
            return $arguments;
        }
        $fields = array_column($this->catalog->find($others->first())->offered($arguments['action']), 'name');
        $values = Arr::only($arguments['values'] ?? [], $fields);
        if (in_array('visible', $fields, true) && preg_match(self::HIDES, $plain)) {
            $values = ['visible' => false];
        }
        if ($values === [] && in_array('active', $fields, true) && preg_match(self::STOPS, ' '.Words::plain($message).' ')) {
            // What it meant to turn off has another name there.
            $values = ['active' => false];
        }

        $arguments = [...$arguments, 'type' => $others->first(), 'name' => $name, ...($arguments['action'] === 'edit' && $values !== [] ? ['values' => $values] : [])];

        // What its values mean depends on the kind, and it is this one now.
        return $found($arguments['type'])->isNotEmpty() ? $this->ofItsKind($arguments, $viewer, $message, $mayBe) : $arguments;
    }

    /**
     * "Send Layla to Jeddah", "add a second number to her": she works here already, and nobody asked to add
     * anyone. And "a site engineer was hired": a job title that they wrote belongs to the one who is new.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function worksHere(array $arguments, Viewer $viewer, string $message): array
    {
        if ($arguments['type'] !== 'employee' || $arguments['action'] === 'delete') {
            return $arguments;
        }
        $message = ' '.preg_replace('/[^\p{L}\p{N}]+/u', ' ', Words::plain($message)).' ';
        $values = $arguments['values'] ?? [];
        $name = trim(($values['first_name'] ?? '').' '.($values['last_name'] ?? ''));
        $isMore = preg_match(self::ADDS_TO_IT, $message) === 1;
        if ($isMore && preg_match(self::SECOND_NUMBER, $message) && isset($values['phone']) && ! isset($values['other_phone'])) {
            $values = [...Arr::except($values, 'phone'), 'other_phone' => $values['phone']];
            $arguments['values'] = $values;
        }
        if ($arguments['action'] === 'edit') {
            return $arguments;
        }

        if (filled($values['last_name'] ?? null) && ($isMore || ! preg_match(self::ADDS, $message))
            && $this->catalog->find('employee')->lookup->names($viewer, [], $name)->contains(fn (string $one) => Words::plain($one) === Words::plain($name))) {
            return [...$arguments, 'action' => 'edit', 'name' => $name, 'values' => Arr::except($values, ['first_name', 'last_name'])];
        }
        if ($name !== '' && blank($values['job_title'] ?? null)) {
            $titles = $this->catalog->find('job_title')->lookup->names($viewer, [], null)->filter(fn (string $title) => $title !== '' && str_contains($message, ' '.Words::plain($title).' '));
            $arguments['values'] = [...$values, ...($titles->count() === 1 ? ['job_title' => $titles->first()] : [])];
        }

        return $arguments;
    }

    /** @param  array<string, mixed>  $arguments */
    private function isOfSomeone(array $arguments, Viewer $viewer): bool
    {
        $is = fn (string $type) => $this->catalog->find($type)->lookup->names($viewer, [], $arguments['name'])->filter(fn (string $one) => Words::plain($one) === Words::plain($arguments['name']))->count() === 1;

        return in_array($arguments['type'], ['job_title', 'branch'], true) && filled($arguments['values']['name'] ?? null) && ! $is($arguments['type']) && $is('employee');
    }

    /**
     * "Register the employee Emad Zidan": the model edits someone who isn't there. "The coupon Opening, extend
     * it": it adds one that is. Which of the two it is, is known here. Inside a project only the user knows.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function addedOrEdited(array $arguments, Viewer $viewer, string $message): array
    {
        $record = $this->record($arguments);
        $isNew = preg_match(self::ADDS, ' '.Words::plain($message).' ') === 1 && ! preg_match(self::ADDS_TO_IT, ' '.Words::plain($message).' ');
        $values = $arguments['values'] ?? [];
        $nameKeys = ['name', 'title', 'first_name', 'last_name'];
        $name = $arguments['action'] === 'add' ? $this->nameIn(Arr::only($values, $nameKeys)) : trim((string) ($arguments['name'] ?? ''));
        if ($name === '' || $values === [] || ! in_array($arguments['action'], ['add', 'edit'], true)) {
            return $arguments;
        }
        $params = [];
        if (filled($record->within)) {
            $within = Arr::first($record->fields, fn (Field $field) => $field->name === $record->within);
            $needs = [];
            $id = filled($values[$record->within] ?? null) ? Picker::pick($within->lookup->names($viewer, [], (string) $values[$record->within]), (string) $values[$record->within], $within->label(), $needs) : null;
            // Inside a project only the user knows, but for a name that is there word for word.
            if ($id === null || $arguments['action'] === 'edit') {
                return $arguments;
            }
            $params[$within->param] = $id;
        }
        $isThere = fn () => Picker::matches($record->lookup->names($viewer, $params, $name), $name);

        if ($arguments['action'] === 'edit' && $isNew && isset($record->routes['add']) && $this->nameIn(Arr::only($values, $nameKeys)) === ''
            && $isThere()->isEmpty() && str_contains(Words::plain($message), Words::plain($name))) {
            return $this->tidy([...$arguments, 'action' => 'add']);
        }
        $bare = fn (string $text) => implode(' ', array_map(Words::bare(...), preg_split('/\s+/u', trim($text))));
        $changes = Arr::except($values, [...$nameKeys, 'name_en', 'title_en', (string) $record->within]);
        // "Coupon Opening 25%" is the one called "Opening".
        $name = trim(preg_replace('/\s+[\d٠-٩]+\s*[%٪]?$/u', '', Words::withoutKind($name, $record->label()) ?? $name));
        if ($arguments['action'] === 'add' && ! $isNew && isset($record->routes['edit']) && $arguments['type'] !== 'employee' && $changes !== []
            && $isThere()->filter(fn (string $one) => $bare($one) === $bare($name))->count() === 1) {
            return [...$arguments, 'action' => 'edit', 'name' => $name, 'values' => $changes + Arr::only($values, (string) $record->within)];
        }

        return $arguments;
    }

    /** "Cancel the leave of Mona": what goes is something of hers, and never Mona. */
    public static function isOfAnother(array $arguments, string $message): bool
    {
        return $arguments['action'] === 'delete' && in_array($arguments['type'], self::PEOPLE, true)
            && preg_match('/\s[وفب]?[اتن]?(الغي|لغي|الغ|شيل|مسح|امسح|حذف|احذف|كنسل|cancel|delete|remove)(ي|لي)?\s(ال|the |his |her )?(طلب |طلبات )?(اجازه|اجازات|مهمه|مهام|تاسك|تاسكات|طلب|طلبات|سلفه|عقد|راتب|حضور|غياب|بصمه|خصم|جزاء|دور|leave|task|request|contract)\s/u', ' '.Words::plain($message).' ') === 1;
    }

    private function projectCalled(string $name, Viewer $viewer): ?string
    {
        return filled($name) ? $this->record(['type' => 'project'])->lookup->names($viewer, [], $name)->first(fn (?string $one) => Words::plain($one) === Words::plain($name)) : null;
    }

    /**
     * "Take Narjis off the project Jasmine": the model makes a product of that district. What has the name in
     * that project, and only one, is meant.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function inItsProject(array $arguments, Viewer $viewer): array
    {
        [$name, $project] = [$arguments['name'] ?? null, $arguments['values']['project'] ?? null];
        if ($arguments['action'] === 'add' || ! is_string($name) || ! is_string($project) || $name === '' || $project === '' || filled($this->record($arguments)->within)
            || $this->record($arguments)->lookup->names($viewer, [], $name)->contains(fn (?string $one) => Words::plain($one) === Words::plain($name))) {
            return $arguments;
        }
        $inside = array_filter($this->catalog->all(), function (Record $record) use ($viewer, $name, $project, $arguments) {
            if ($record->within !== 'project' || ! isset($record->routes[$arguments['action']])) {
                return false;
            }
            $within = Arr::first($record->fields, fn (Field $field) => $field->name === 'project');
            $needs = [];
            $id = Picker::pick($within->lookup->names($viewer, [], $project), $project, $within->label(), $needs);

            return $id !== null && $record->lookup->names($viewer, [$within->param => $id], $name)->contains(fn (?string $one) => Words::plain($one) === Words::plain($name));
        });

        return count($inside) === 1 ? [...$arguments, 'type' => array_key_first($inside)] : $arguments;
    }

    /**
     * "New job title Site Coordinator": called "Site Coordinator", and not "new job title".
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function notItsKind(array $arguments, string $message): array
    {
        $kind = preg_quote(Words::plain($this->record($arguments)->label()), '/');
        $key = isset($arguments['values']['title']) ? 'title' : 'name';
        $name = $arguments['values'][$key] ?? null;
        if ($arguments['action'] !== 'add' || ! is_string($name) || ! preg_match("/^{$kind}( جديده?)?$/u", Words::plain($name))) {
            return $arguments;
        }
        $isCalled = preg_match("/{$kind} جديده?\s+(?:اسمه?ا? )?(\S+(?:\s\S+){0,3}?)(?=\s(?:نوع|في|رقم|تبع|وصف|قسم|ب)\p{L}*\s|\s*[،,.]|\s*$)/u", Words::plain($message), $found) === 1;
        $values = Arr::except($arguments['values'], $key);

        return [...$arguments, 'values' => $isCalled ? [$key => Words::original($found[1], $message), ...$values] : $values];
    }

    /**
     * "The stock of the smart screen" as the name of the smart screen.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function named(array $arguments, Viewer $viewer): array
    {
        $words = preg_split('/\s+/u', trim((string) ($arguments['name'] ?? '')), -1, PREG_SPLIT_NO_EMPTY);
        $record = $this->record($arguments);
        if ($arguments['action'] !== 'edit' || count($words) < 2 || filled($record->within)) {
            return $arguments;
        }
        $names = $record->lookup->names($viewer, [], null);
        $found = fn (string $name) => Picker::matches($names, $name)->isNotEmpty() || Words::withoutKind($name, $record->label()) !== null;
        for ($at = 1; $at < min(4, count($words)) && ! $found(implode(' ', $words)); $at++) {
            $rest = implode(' ', array_slice($words, $at));
            if (mb_strlen($rest) > 3 && Picker::matches($names, $rest)->count() === 1) {
                return [...$arguments, 'name' => $rest];
            }
        }

        return $arguments;
    }

    /** Most of the letters are the same: one of the two is the other, written wrong. */
    private static function isAlike(string $one, string $other): bool
    {
        [$one, $other] = array_map(fn (string $name) => mb_str_split(str_replace(' ', '', Words::plain($name))), [$one, $other]);

        return count(array_intersect($one, $other)) * 2 > count($one) && count(array_intersect($other, $one)) * 2 > count($other);
    }

    /**
     * "No, call it ..." before the button was pressed: there is no such record yet, so the add changes.
     * What was said before stays, also when the model leaves it out.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $open  of the card nobody has pressed, or of what was not complete
     * @return array<string, mixed>
     */
    public function correcting(array $arguments, array $open): array
    {
        $name = Words::plain($arguments['action'] === 'add' ? $this->nameIn($arguments['values'] ?? []) : $arguments['name'] ?? null);
        $known = Words::plain($this->nameIn($open['values'] ?? []));
        if ($arguments['action'] === 'delete' || $open['action'] !== 'add' || $arguments['type'] !== $open['type'] || ! in_array($name, ['', $known], true)) {
            return $arguments;
        }

        return [...$open, 'values' => [...$open['values'] ?? [], ...$arguments['values'] ?? []]];
    }

    /** @param  array<string, mixed>  $values */
    private function nameIn(array $values): string
    {
        return (string) ($values['name'] ?? $values['title'] ?? $values['number']
            ?? trim(($values['first_name'] ?? '').' '.($values['last_name'] ?? '')));
    }

    public function title(array $arguments): string
    {
        return __("assistant_records.action.{$arguments['action']}", ['type' => $this->record($arguments)->label()]);
    }

    public function permissions(array $arguments): ?array
    {
        // Null when the chat can't do it at all. prepare() says so.
        return $this->permissions->toDo($arguments['action'], $this->record($arguments));
    }

    public function prepare(array $arguments, Viewer $viewer, string $said): Proposal
    {
        $record = $this->record($arguments);
        $action = $arguments['action'];
        if ($this->addsInItsOwnWay($record, $action)) {
            $values = Validator::make($arguments['values'] ?? [], $record->adder->rules())->valid();
            $proposal = $record->adder->prepare($values, $viewer, $said);

            return new Proposal($proposal->lines, ['type' => $record->type, 'action' => $action, 'adds' => $proposal->payload], $proposal->warning);
        }

        $endpoint = $record->routes[$action]
            ?? throw new NotReady(__('assistant_records.not_from_chat', ['action' => $this->title($arguments)]));

        $values = $arguments['values'] ?? [];
        $model = $action === 'add' ? null : $this->find($record, $arguments['name'] ?? null, $values, $viewer, $said, $action === 'delete');

        if ($action !== 'delete') {
            return $this->proposal($record, $endpoint, $model, $model === null ? $values : Arr::except($values, $record->within ?? []), $viewer, $said);
        }

        $was = $this->form->current($record, $model);
        $warning = $record->guard === null ? null : ($record->guard)($action, $model, $was, [], $viewer);
        $this->form->assertOpen($record, $action, RecordForm::url($endpoint, (string) $model->getKey(), $was), $record->deleteParams);

        return new Proposal(
            $this->form->describe($record, $model, $viewer),
            ['type' => $record->type, 'action' => $action, 'id' => (string) $model->getKey(), 'was' => $was],
            $warning ?? __('assistant_records.warning.delete'),
        );
    }

    public function execute(array $payload, Viewer $viewer): string
    {
        $record = $this->catalog->find($payload['type']);
        if (isset($payload['adds'])) {
            return $record->adder->execute($payload['adds'], $viewer);
        }

        $id = $payload['id'];
        if ($payload['action'] === 'delete') {
            $this->screen->send(RecordForm::url($record->routes['delete'], $id, $payload['was']), $record->deleteParams);
        } elseif ($payload['params'] !== null) {
            $this->screen->send(RecordForm::url($record->routes[$payload['action']], $id, $payload['params']), $record->body($payload['action'], $payload['params']));
        }
        foreach ($payload['own_routes'] ?? [] as $endpoint => $params) {
            $this->screen->send(RecordForm::url($endpoint, $id, $params), $params);
        }

        return __("assistant_records.done.{$payload['action']}", ['type' => $record->label()]);
    }

    /** @param  array<string, mixed>  $values */
    private function proposal(Record $record, string $endpoint, ?Model $model, array $values, Viewer $viewer, string $said): Proposal
    {
        $action = $model === null ? 'add' : 'edit';
        $offered = Arr::keyBy($record->offered($action), fn (Field $field) => $field->name);
        $values = $this->renamed(array_filter($values, fn ($value) => $value !== null && $value !== '' && $value !== []), $offered);
        $labels = Arr::mapWithKeys($record->fields, fn (Field $field) => [$field->name => $field->label()]);
        $unknown = array_diff_key($values, $offered);
        $leftOut = $unknown === [] ? null : __('assistant_records.left_out', [
            'fields' => implode('، ', array_map(fn (string $name) => $labels[$name] ?? $name, array_keys($unknown))),
        ]);
        if ($action === 'edit' && array_intersect_key($values, $offered) === []) {
            throw new NotReady(implode("\n", array_filter([$leftOut, __('assistant_records.what_to_change', [
                'fields' => implode('، ', array_intersect_key($labels, $offered)),
            ])])));
        }

        $filled = $this->form->fill($record, $endpoint, $model, $values, $viewer, $said);

        return new Proposal($filled['lines'], [
            'type' => $record->type,
            'action' => $action,
            'id' => (string) $model?->getKey(),
            'was' => $model === null ? null : $this->form->current($record, $model),
            'params' => $filled['params'],
            'own_routes' => $filled['own_routes'],
        ], implode("\n", array_filter([$filled['warning'], $leftOut])) ?: null);
    }

    /**
     * "branch" where the field is "branches", or "title" where it is "name": the model mixes them up.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, Field>  $offered
     * @return array<string, mixed>
     */
    private function renamed(array $values, array $offered): array
    {
        $names = array_map(fn (string $name) => isset($offered[$name]) ? $name : Arr::first(
            [Str::plural($name), Str::singular($name), ...self::SAME_FIELD[$name] ?? []],
            fn (string $other) => isset($offered[$other]) && ! isset($values[$other]),
            $name,
        ), array_keys($values));

        return array_combine($names, $values);
    }

    private function addsInItsOwnWay(Record $record, string $action): bool
    {
        return $action === 'add' && $record->adder !== null;
    }

    /** @param  array<string, mixed>  $values */
    private function find(Record $record, ?string $name, array $values, Viewer $viewer, string $said, bool $isDeleted): Model
    {
        $needs = $params = [];
        if (filled($record->within) && filled($values[$record->within] ?? null)) {
            $within = Arr::first($record->fields, fn (Field $field) => $field->name === $record->within);
            $wanted = (string) $values[$record->within];
            $params[$within->param] = Picker::pick($within->lookup->names($viewer, [], $wanted), $wanted, $within->label(), $needs)
                ?? throw NotReady::needs($needs);
        }
        // "In Palm Tower the district is written wrong": the model gives the project for the district.
        $isOther = ! $isDeleted && filled($name) && Picker::matches($record->lookup->names($viewer, $params, $name), $name)->isEmpty();
        if (blank($name) || $isOther || $this->pointsAtIt($name, $said, $record->lookup->names($viewer, $params, $name))) {
            $text = Words::plain(blank($name) || $isOther ? Str::afterLast($said, "\n") : $said);
            $mentioned = $record->lookup->names($viewer, $params, null)
                ->filter(fn (string $title) => $title !== '' && str_contains($text, Words::plain($title)));
            $name = $mentioned->count() === 1 ? $mentioned->first() : ($isOther ? $name : null);
        }
        $names = $record->lookup->names($viewer, $params, $name);
        // What gets deleted has to be named, also when there is only one.
        if ($isDeleted && blank($name) && $names->isNotEmpty()) {
            throw NotReady::needs([__('assistant.need.choose', ['label' => $record->label(), 'choices' => Words::join($names->unique()->take(Picker::SHOWN)->all())])]);
        }
        $id = Picker::pick($names, $name, $record->label(), $needs);

        return $id === null ? throw NotReady::needs($needs) : $record->lookup->find($viewer, $id);
    }

    /**
     * "Delete the other one": the model passes the word on, or the name of a record that is gone.
     *
     * @param  Collection<int|string, string>  $found  the records with that name
     */
    private function pointsAtIt(?string $name, string $said, Collection $found): bool
    {
        $name = Words::plain($name);
        $question = Words::plain(Str::afterLast($said, "\n"));

        return in_array($name, self::POINTS_AT, true)
            || ($found->filter(fn (string $title) => str_contains(Words::plain($title), $name))->isEmpty()
                && ! str_contains($question, $name) && Str::contains($question, self::POINTS_AT_THE_OTHER));
    }

    /** @param  array<string, mixed>  $arguments */
    private function record(array $arguments): Record
    {
        return $this->catalog->find($arguments['type']);
    }
}

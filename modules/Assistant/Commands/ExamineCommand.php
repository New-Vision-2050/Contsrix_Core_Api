<?php

declare(strict_types=1);

namespace Modules\Assistant\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Modules\Assistant\Models\Turn;
use Modules\Assistant\Services\RecordCatalog;
use Modules\Assistant\Services\Rehearsal;
use Modules\Assistant\Services\RehearsalCompany;
use Modules\Assistant\Services\WrittenChats;
use Modules\User\Models\User;
use Throwable;

/**
 * Has the written chats with the model, and counts how many lead to what they should. It takes hours, so it
 * goes on where it stopped: the results are kept in a file. It uses the company that assistant:rehearse makes.
 */
class ExamineCommand extends Command
{
    protected $signature = 'assistant:examine
        {results : file for the results, one line for each chat}
        {--domain=core-dev.constrix-nv.com : the dashboard that the test company belongs to}
        {--service=http://127.0.0.1/assistant-stream : where the model answers}
        {--only=* : ids, or a part of the name of a group}
        {--chats= : folder of other chats than those in Resources/chats}
        {--part=1/1 : one of so many equal parts, to run them side by side, each with its own database}
        {--minutes= : stop after this long}';

    protected $description = 'Tests how well the assistant understands people. Never on production';

    /** What the chats talk about, beside what assistant:rehearse adds. */
    private const SETTING = [
        ['employee', ['first_name' => 'نورة', 'last_name' => 'الدوسري', 'email' => 'noura2@botlab.test', 'phone' => '0550000006', 'nationality' => 'SA', 'job_title' => 'مهندس موقع', 'branch' => 'فرع جدة']],
        ['client', ['name' => 'محمود السيد', 'phone' => '0550000101', 'email' => 'mahmoud@botlab.test', 'branches' => ['فرع جدة']]],
        ['client', ['name' => 'شركة الأفق', 'phone' => '0550000102', 'email' => 'ofoq@botlab.test', 'branches' => ['فرع جدة']]],
        ['broker', ['name' => 'خالد منصور', 'phone' => '0550000103', 'email' => 'khaled@botlab.test', 'branches' => ['فرع جدة']]],
        ['project', ['name' => 'مجمع الياسمين', 'project_type' => 'مباني', 'sub_type' => 'مباني سكنية', 'detailed_type' => 'مباني سكنية كبيرة', 'manager' => 'مالك التجربة', 'branch' => 'فرع جدة', 'management' => null]],
        ['project_contractor', ['project' => 'برج النخيل', 'name' => 'شركة الإعمار']],
        ['project_employee', ['project' => 'مجمع الياسمين', 'employees' => ['سامي الحربي']]],
        ['project_section', ['name' => 'إدارة التنفيذ', 'project' => 'برج النخيل']],
        ['project_district', ['name' => 'حي الورود', 'project' => 'برج النخيل']],
        ['leave_type', ['name' => 'إجازة زواج', 'paid' => true]],
        ['public_holiday', ['name' => 'يوم التأسيس', 'from' => '02-22', 'to' => '02-23', 'branch' => 'فرع جدة']],
        ['brand', ['name' => 'سامسونج', 'name_en' => 'Samsung', 'active' => true]],
        ['warehouse', ['name' => 'مستودع الرياض', 'country' => 'المملكة العربية السعودية', 'city' => 'Riyadh', 'street' => 'شارع العليا']],
        ['store_category', ['name' => 'إلكترونيات', 'name_en' => 'Electronics', 'priority' => 1]],
        ['product', ['name' => 'شاشة ذكية', 'name_en' => 'Smart screen', 'category' => 'إلكترونيات', 'price' => 1000, 'stock' => 10, 'warehouse' => 'مستودع الرياض', 'sku' => 'SCREEN1', 'type' => 'normal', 'unit' => 'قطعة', 'description' => 'شاشة', 'description_en' => 'A screen']],
        ['coupon', ['title' => 'خصم الصيف', 'code' => 'SUMMER', 'discount_type' => 'percentage', 'discount_amount' => 10, 'start_date' => '+1 day', 'expire_date' => '+200 days', 'active' => true]],
        ['website_category', ['name' => 'تصاميم', 'name_en' => 'Designs', 'category_type' => 'services']],
        ['website_service', ['category' => 'تصاميم', 'name' => 'تصميم داخلي', 'name_en' => 'Interior design', 'description' => 'تصميم', 'description_en' => 'Design']],
        ['forum', ['name' => 'ملتقى الموظفين', 'description' => 'للموظفين', 'details' => 'للموظفين', 'visibility' => 'company', 'publishing' => 'published']],
        ['folder', ['name' => 'عقود', 'access' => 'public']],
        ['branch', ['name' => 'فرع الدمام', 'phone' => '0550000008', 'email' => 'dammam@botlab.test', 'country' => 'المملكة العربية السعودية', 'city' => 'Dammam', 'manager' => 'مالك التجربة']],
        ['employee', ['first_name' => 'منى', 'last_name' => 'الزهراني', 'email' => 'mona@botlab.test', 'phone' => '0550000011', 'nationality' => 'SA', 'job_title' => 'مهندس موقع', 'branch' => 'شركة تجربة المساعد']],
        ['employee', ['first_name' => 'يوسف', 'last_name' => 'حداد', 'email' => 'yousef@botlab.test', 'phone' => '0550000012', 'nationality' => 'SA', 'job_title' => 'محاسب', 'branch' => 'شركة تجربة المساعد']],
        ['employee', ['first_name' => 'فاطمة', 'last_name' => 'الأنصاري', 'email' => 'fatma@botlab.test', 'phone' => '0550000013', 'nationality' => 'SA', 'job_title' => 'محاسب', 'branch' => 'فرع جدة']],
        ['employee', ['first_name' => 'عبدالرحمن', 'last_name' => 'الغامدي', 'email' => 'abdo@botlab.test', 'phone' => '0550000014', 'nationality' => 'SA', 'job_title' => 'مهندس موقع', 'branch' => 'شركة تجربة المساعد']],
        ['employee', ['first_name' => 'بدر', 'last_name' => 'العنزي', 'email' => 'badr@botlab.test', 'phone' => '0550000015', 'nationality' => 'SA', 'job_title' => 'مهندس موقع', 'branch' => 'شركة تجربة المساعد']],
        ['client', ['name' => 'مؤسسة النور', 'phone' => '0550000111', 'email' => 'nour@botlab.test', 'branches' => ['فرع الدمام']]],
        ['client', ['name' => 'عبير فوزي', 'phone' => '0550000112', 'email' => 'abeer@botlab.test', 'branches' => ['فرع جدة']]],
        ['client', ['name' => 'شركة درة الخليج', 'phone' => '0550000113', 'email' => 'dorra@botlab.test', 'branches' => ['فرع الدمام']]],
        ['broker', ['name' => 'جمال رمضان', 'phone' => '0550000114', 'email' => 'gamal@botlab.test', 'branches' => ['فرع جدة']]],
        ['broker', ['name' => 'مكتب الثقة', 'phone' => '0550000115', 'email' => 'theqa@botlab.test', 'branches' => ['فرع الدمام']]],
        ['project', ['name' => 'جسر الشروق', 'project_type' => 'طرق', 'sub_type' => 'طرق سكنية', 'detailed_type' => 'طرق سكنية كبيرة', 'manager' => 'مالك التجربة', 'branch' => 'فرع جدة', 'management' => null]],
        ['project', ['name' => 'مول الكورنيش', 'project_type' => 'مباني', 'sub_type' => 'مباني سكنية', 'detailed_type' => 'مباني سكنية كبيرة', 'manager' => 'مالك التجربة', 'branch' => 'فرع الدمام', 'management' => null]],
        ['project_contractor', ['project' => 'مجمع الياسمين', 'name' => 'مؤسسة الركن']],
        ['project_contractor', ['project' => 'جسر الشروق', 'name' => 'شركة السواعد']],
        ['project_employee', ['project' => 'جسر الشروق', 'employees' => ['ليلى الشهري']]],
        ['project_employee', ['project' => 'مول الكورنيش', 'employees' => ['بدر العنزي']]],
        ['project_section', ['name' => 'إدارة الضبط', 'project' => 'مجمع الياسمين']],
        ['project_district', ['name' => 'حي النرجس', 'project' => 'مجمع الياسمين']],
        ['leave_type', ['name' => 'إجازة حج', 'paid' => true]],
        ['public_holiday', ['name' => 'اليوم الوطني', 'from' => '09-23', 'to' => '09-24', 'branch' => 'فرع جدة']],
        ['brand', ['name' => 'بوش', 'name_en' => 'Bosch', 'active' => true]],
        ['brand', ['name' => 'فيليبس', 'name_en' => 'Philips', 'active' => true]],
        ['warehouse', ['name' => 'مستودع الدمام', 'country' => 'المملكة العربية السعودية', 'city' => 'Dammam', 'street' => 'شارع الخليج']],
        ['store_category', ['name' => 'أدوات مطبخ', 'name_en' => 'Kitchen', 'priority' => 2]],
        ['product', ['name' => 'سماعة لاسلكية', 'name_en' => 'Wireless headset', 'category' => 'إلكترونيات', 'price' => 3000, 'stock' => 10, 'warehouse' => 'مستودع الرياض', 'sku' => 'HEADSET1', 'type' => 'normal', 'unit' => 'قطعة', 'description' => 'سماعة', 'description_en' => 'A headset']],
        ['product', ['name' => 'خلاط كهربائي', 'name_en' => 'Blender', 'category' => 'أدوات مطبخ', 'price' => 3000, 'stock' => 10, 'warehouse' => 'مستودع الدمام', 'sku' => 'BLENDER1', 'type' => 'normal', 'unit' => 'قطعة', 'description' => 'خلاط', 'description_en' => 'A blender']],
        ['coupon', ['title' => 'خصم رمضان', 'code' => 'RMD', 'discount_type' => 'percentage', 'discount_amount' => 10, 'start_date' => '+1 day', 'expire_date' => '+120 days', 'active' => true]],
        ['coupon', ['title' => 'عرض الافتتاح', 'code' => 'OPEN', 'discount_type' => 'percentage', 'discount_amount' => 10, 'start_date' => '+1 day', 'expire_date' => '+120 days', 'active' => true]],
        ['website_service', ['category' => 'تصاميم', 'name' => 'إشراف هندسي', 'name_en' => 'Supervision', 'description' => 'إشراف', 'description_en' => 'Supervision']],
        ['forum', ['name' => 'ملتقى المهندسين', 'description' => 'للمهندسين', 'details' => 'للمهندسين', 'visibility' => 'company', 'publishing' => 'published']],
        ['folder', ['name' => 'مخططات', 'access' => 'public']],
        ['folder', ['name' => 'محاضر اجتماعات', 'access' => 'public']],
    ];

    public function handle(RecordCatalog $catalog, Rehearsal $rehearsal, RehearsalCompany $company, WrittenChats $chats): int
    {
        if ($this->laravel->isProduction() || ! in_array('*', config('assistant.writes'), true)) {
            $this->error('Assistant: no test here');

            return self::FAILURE;
        }
        $this->laravel->setLocale('ar');
        $rehearsal->withoutLimits();
        $owner = $company->owner($this->option('domain'));
        $this->addSetting($catalog, $rehearsal->as($owner));

        $file = $this->argument('results');
        $done = collect(is_file($file) ? file($file) : [])->map(fn (string $line) => json_decode($line, true))->keyBy('id');
        $only = $this->option('only');
        $until = $this->option('minutes') === null ? INF : microtime(true) + 60 * (float) $this->option('minutes');
        [$part, $parts] = array_map(intval(...), explode('/', $this->option('part')));
        foreach ($chats->all($this->option('chats')) as $at => $chat) {
            if ($at % $parts !== $part - 1) {
                continue;
            }
            if ($done->has($chat['id']) || ($only !== [] && ! Str::contains("{$chat['id']} {$chat['group']}", $only))) {
                continue;
            }
            if (microtime(true) > $until) {
                break;
            }
            // Somebody with no role at all.
            $rehearsal->as(str_contains($chat['group'], 'as employee')
                ? User::query()->where(['company_id' => $owner->company_id, 'email' => 'layla@botlab.test'])->firstOrFail() : $owner);
            $changed = collect($chat['messages'])->filter(fn (array $message) => $message[1]->isPressed)->map(fn (array $message) => $catalog->find($message[1]->tool))->unique()->values();
            $result = $rehearsal->leavingNothing($changed->all(), fn () => $this->have($chat, $rehearsal));
            $done[$chat['id']] = $result;
            file_put_contents($file, json_encode($result, JSON_UNESCAPED_UNICODE)."\n", FILE_APPEND);
        }
        Turn::query()->withoutTenancy()->where('company_id', $owner->company_id)->update(['created_at' => now()->subDays(2)]);
        $this->report($done->values()->all());

        return self::SUCCESS;
    }

    private function addSetting(RecordCatalog $catalog, Rehearsal $rehearsal): void
    {
        foreach (self::SETTING as [$type, $values]) {
            $record = $catalog->find($type);
            $values = array_map(fn (mixed $value) => is_string($value) && preg_match('/^\+\d+ days?$/', $value) ? now()->modify($value)->toDateString() : $value, $values);
            if (array_key_exists('management', $values)) {
                $values['management'] = $catalog->find('management')->lookup->names($rehearsal->viewer(), [], null)->first();
            }
            $name = $values['name'] ?? $values['title'] ?? (isset($values['first_name']) ? "{$values['first_name']} {$values['last_name']}" : $values['employees'][0]);
            $isThere = $record->lookup->names($rehearsal->viewer(), [], null)->contains(fn (string $one) => str_contains($one, $name));
            if (! $isThere && ($failure = $rehearsal->change($record, 'add', null, $values)) !== null) {
                $this->error("Assistant: {$type} {$name}: {$failure}");
            }
        }
    }

    /**
     * @param  array<string, mixed>  $chat
     * @return array<string, mixed>
     */
    private function have(array $chat, Rehearsal $rehearsal): array
    {
        $result = ['id' => $chat['id'], 'group' => $chat['group'], 'isKept' => $chat['isKept'], 'failure' => null, 'messages' => []];
        $conversation = null;
        foreach ($chat['messages'] as [$said, $expected, $wanted]) {
            try {
                $answer = $rehearsal->say($said, $conversation, $this->option('service'));
                if ($answer['card'] !== null && $answer['calls'] !== []) {
                    $ofCard = array_key_last(array_filter($answer['calls'], fn (array $call) => $call['outcome'] === 'proposed')) ?? array_key_last($answer['calls']);
                    $answer['calls'][$ofCard]['shown'] = implode(' ', array_column($answer['card']['lines'] ?? [], 'value'));
                }
                $failure = $expected->missedIn($answer['calls'], $answer['card'] !== null, $said);
                if ($failure === null && $expected->isPressed) {
                    $failure = $rehearsal->confirm($answer['card']['id'] ?? '');
                }
            } catch (Throwable $e) {
                $failure = $e::class.' '.Str::limit($e->getMessage(), 200);
                $answer = [];
            }
            $result['messages'][] = ['said' => $said, 'wanted' => $wanted, 'failure' => $failure, 'seconds' => $answer['seconds'] ?? 0,
                'calls' => $answer['calls'] ?? [], 'text' => Str::limit($answer['text'] ?? '', 300)];
            $conversation = $answer['conversation'] ?? null;
            $this->line(($failure === null ? '✓' : '✗')." {$chat['id']} {$said} (".($answer['seconds'] ?? 0).'s)'.($failure === null ? '' : " FAILED {$failure}"));
            if ($failure !== null) {
                $result['failure'] = $failure;

                // What follows leans on this one.
                break;
            }
        }

        return $result;
    }

    /** @param  list<array<string, mixed>>  $results */
    private function report(array $results): void
    {
        $results = collect($results);
        $row = fn (string $name, $of) => [$name, $of->whereNull('failure')->count().'/'.$of->count(), round($of->whereNull('failure')->count() / max(1, $of->count()) * 100).'%',
            round($of->flatMap(fn (array $one) => array_column($one['messages'], 'seconds'))->median() ?? 0).'s'];

        $this->table(['group', 'right', '', 'median'], [
            ...$results->groupBy('group')->map(fn ($of, string $group) => $row($group, $of))->values(),
            $row('all', $results), $row('kept apart', $results->where('isKept', true)),
        ]);
    }
}

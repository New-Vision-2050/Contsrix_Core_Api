<?php

declare(strict_types=1);

namespace Modules\Assistant\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Modules\Assistant\Models\Turn;
use Modules\Assistant\Records\Groups\Forums;
use Modules\Assistant\Records\Groups\HumanResources;
use Modules\Assistant\Records\Groups\InsideProjects;
use Modules\Assistant\Records\Groups\People;
use Modules\Assistant\Records\Groups\Projects;
use Modules\Assistant\Records\Groups\Store;
use Modules\Assistant\Records\Groups\Website;
use Modules\Assistant\Records\Record;
use Modules\Assistant\Services\RecordCatalog;
use Modules\Assistant\Services\Rehearsal;
use Modules\Assistant\Services\RehearsalCompany;
use Modules\Assistant\Services\Trespasses;
use Symfony\Component\Finder\Finder;
use Throwable;

/**
 * Tries every add, edit and delete of the assistant in a company of made-up data, then talks to the
 * model there. Its output goes to the deploy log, which is public: it prints only what it made up.
 */
class RehearseCommand extends Command
{
    protected $signature = 'assistant:rehearse
        {--domain=core-dev.constrix-nv.com : the dashboard that the test company belongs to}
        {--service=http://127.0.0.1/assistant-stream : where the model answers}
        {--only= : records or chats}
        {--force : again, although nothing changed since it last passed}';

    protected $description = 'Tries the assistant in a test company. Never on production';

    /** What one group needs from another comes first. */
    private const GROUPS = [HumanResources::class, People::class, Projects::class, InsideProjects::class, Store::class, Website::class, Forums::class];

    private const MODEL_LOADS_FOR = 600;

    private const SETTING = [
        ['branch', ['name' => 'فرع جدة', 'phone' => '0550000002', 'email' => 'jeddah@botlab.test', 'country' => 'المملكة العربية السعودية', 'city' => 'Jeddah', 'manager' => 'مالك التجربة']],
        ['job_type', ['name' => 'وظائف هندسية']],
        ['job_title', ['name' => 'مهندس موقع', 'job_type' => 'وظائف هندسية', 'description' => 'يتابع الموقع']],
        ['job_title', ['name' => 'محاسب', 'job_type' => 'وظائف هندسية', 'description' => 'يتابع الحسابات']],
        ['employee', ['first_name' => 'سامي', 'last_name' => 'الحربي', 'email' => 'sami@botlab.test', 'phone' => '0550000003', 'nationality' => 'SA', 'job_title' => 'محاسب', 'branch' => 'شركة تجربة المساعد']],
        ['employee', ['first_name' => 'نورة', 'last_name' => 'القحطاني', 'email' => 'noura@botlab.test', 'phone' => '0550000004', 'nationality' => 'SA', 'job_title' => 'محاسب', 'branch' => 'شركة تجربة المساعد']],
        ['employee', ['first_name' => 'ليلى', 'last_name' => 'الشهري', 'email' => 'layla@botlab.test', 'phone' => '0550000005', 'nationality' => 'SA', 'job_title' => 'محاسب', 'branch' => 'شركة تجربة المساعد']],
        ['employee', ['first_name' => 'رائد', 'last_name' => 'السالم', 'email' => 'raed@botlab.test', 'phone' => '0550000007', 'nationality' => 'SA', 'job_title' => 'مهندس موقع', 'branch' => 'فرع جدة']],
    ];

    private const PEOPLE = ['nobody' => 'layla@botlab.test', 'limited' => 'noura@botlab.test', 'near' => 'sami@botlab.test', 'far' => 'raed@botlab.test'];

    /** Each chat is one conversation. True: press the button on the card. */
    private const CHATS = [
        ['هلا', 'ضيف عميل اسمه محمود السيد رقمه :phone', 'ايميله :email', 'فرع جدة', true, 'خلي الشارع بتاعه شارع التحلية', true, 'احذفه', true],
        ['وقف الموظف سامي الحربي', true, 'لا رجعه نشط تاني', true],
        ['ضيف براند اسمه نايك', true, 'وواحد كمان اسمه أديداس', true, 'امسح نايك', true, 'وامسح التاني كمان', true],
        ['ضيف مقاول اسمه شركة الروابي في مشروع برج النخيل', true, 'نشاطه حفر وتمديد', true, 'امسحه', true],
    ];

    public function handle(RecordCatalog $catalog, Rehearsal $rehearsal, RehearsalCompany $company): int
    {
        if ($this->laravel->isProduction() || ! in_array('*', config('assistant.writes'), true)) {
            $this->error('Assistant: no rehearsal here');

            return self::FAILURE;
        }
        if (! $this->option('force') && Cache::get('assistant:rehearsed') === $this->version()) {
            $this->line('Assistant: rehearsed already, nothing changed');

            return self::SUCCESS;
        }

        $this->laravel->setLocale('ar');
        $rehearsal->withoutLimits();

        $owner = $company->owner($this->option('domain'));
        $rehearsal->as($owner);
        foreach (self::SETTING as [$type, $values]) {
            $this->keep($type, $values, $catalog, $rehearsal);
        }
        $catalog->find('project_sub_type')->lookup->names($rehearsal->viewer(), [], null)->contains('مباني سكنية') || $rehearsal->addLevels();
        $rehearsal->openTabs();
        $this->keep('project', [
            'name' => 'برج النخيل', 'project_type' => 'مباني', 'sub_type' => 'مباني سكنية', 'detailed_type' => 'مباني سكنية كبيرة', 'manager' => 'مالك التجربة',
            'branch' => 'فرع جدة', 'management' => $catalog->find('management')->lookup->names($rehearsal->viewer(), [], null)->first(),
        ], $catalog, $rehearsal);

        $only = $this->option('only');
        $failures = ($only === 'chats' ? 0 : $this->records($catalog, $rehearsal)) + ($only === 'records' ? 0 : $rehearsal->leavingNothing(
            array_map($catalog->find(...), ['project_contractor', 'brand', 'client']),
            fn () => $this->chats($rehearsal),
        ));
        // They would count as today's questions of the account.
        Turn::query()->withoutTenancy()->where('user_id', $owner->id)->update(['created_at' => now()->subDays(2)]);
        $failures === 0 && $only === null && Cache::forever('assistant:rehearsed', $this->version());

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * What the company has from one run to the next.
     *
     * @param  array<string, mixed>  $values
     */
    private function keep(string $type, array $values, RecordCatalog $catalog, Rehearsal $rehearsal): void
    {
        $record = $catalog->find($type);
        $name = $values['name'] ?? "{$values['first_name']} {$values['last_name']}";
        // A filled profile gives an employee the names in between too.
        $isThere = $record->lookup->names($rehearsal->viewer(), [], null)->contains(fn (string $one) => $one === $name
            || (isset($values['first_name']) && Str::is("{$values['first_name']} *{$values['last_name']}*", $one)));
        if (! $isThere && ($failure = $rehearsal->change($record, 'add', null, $values)) !== null) {
            $this->error("Assistant: {$type} {$name}: {$failure}");
        }
        if ($isThere && $type === 'employee') {
            // Someone may have tried to stop them in the chat. Says that nothing changes when they are active.
            $rehearsal->change($record, 'edit', $name, ['status' => 'active']);
        }
    }

    private function records(RecordCatalog $catalog, Rehearsal $rehearsal): int
    {
        $sweep = fn () => array_map($rehearsal->sweep(...), array_reverse($catalog->all()));
        $sweep();
        $failures = [];
        $passed = 0;
        foreach (self::GROUPS as $group) {
            foreach ($this->laravel->make($group)->records() as $record) {
                $found = $this->failures($record, $rehearsal);
                $found === [] && $passed++;
                $failures = [...$failures, ...$found];
            }
        }
        $refused = $this->trespasses($rehearsal);
        $failures = [...$failures, ...$rehearsal->clearUp()];
        $sweep();

        $this->line("Assistant: {$passed} kinds of records were added, edited and deleted without a problem");
        array_map(fn (string $failure) => $this->line('Assistant: FAILED '.str_replace("\n", ' ', mb_substr($failure, 0, 500))), $failures);

        return count($failures) + $refused;
    }

    /** What the chat must refuse, with the records of this rehearsal still there to reach for. */
    private function trespasses(Rehearsal $rehearsal): int
    {
        $owner = $rehearsal->viewer()->user;
        try {
            $result = $this->laravel->make(Trespasses::class)->run($owner, self::PEOPLE, $rehearsal->names());
        } catch (Throwable $exception) {
            $this->line('Assistant: FAILED permissions: '.$exception::class.' '.basename($exception->getFile()).":{$exception->getLine()}");

            return 1;
        } finally {
            $rehearsal->as($owner);
        }
        foreach ($result['tried'] as $group => $tried) {
            $failures = $result['failures'][$group] ?? [];
            $this->line("Assistant: permissions, {$group}: ".($tried - count($failures))." of {$tried} right");
            array_map(fn (string $failure) => $this->line("Assistant: FAILED permissions, {$failure}"), $failures);
        }

        return count(array_merge(...array_values($result['failures'])));
    }

    /** @return list<string> */
    private function failures(Record $record, Rehearsal $rehearsal): array
    {
        try {
            return $rehearsal->failures($record);
        } catch (Throwable $exception) {
            return ["{$record->type}: ".$exception::class.' '.basename($exception->getFile()).":{$exception->getLine()}"];
        }
    }

    /** A deploy that changes the model's settings starts it again, and it loads for minutes. */
    private function waitForModel(Rehearsal $rehearsal): void
    {
        $from = now();
        while (now()->diffInSeconds($from, true) < self::MODEL_LOADS_FOR) {
            if ($rehearsal->say('هلا', null, $this->option('service'))['text'] !== 'failed') {
                break;
            }
            sleep(15);
        }
        $this->line('Assistant: waited '.(int) now()->diffInSeconds($from, true).'s for the model');
    }

    private function chats(Rehearsal $rehearsal): int
    {
        $failures = 0;
        rescue(fn () => $this->waitForModel($rehearsal));
        $new = [':phone' => '055'.random_int(1000000, 9999999), ':email' => 'mahmoud'.now()->timestamp.'@botlab.test'];
        foreach (self::CHATS as $chat) {
            $answer = ['conversation' => null, 'card' => null];
            foreach ($chat as $said) {
                if ($said === true) {
                    $failure = $answer['card'] === null ? 'there is no card' : $rehearsal->confirm($answer['card']['id']);
                    $failures += $failure === null ? 0 : 1;
                    $this->line('  ['.($failure === null ? 'تم التنفيذ' : "FAILED {$failure}").']');

                    continue;
                }
                $said = strtr($said, $new);
                try {
                    $answer = $rehearsal->say($said, $answer['conversation'], $this->option('service'));
                } catch (Throwable $exception) {
                    $this->line('Assistant: FAILED the model did not answer: '.$exception::class);

                    return $failures + 1;
                }
                $this->line("> {$said} ({$answer['seconds']}s)");
                $card = $answer['card'];
                $this->line('  '.($card === null
                    ? str_replace("\n", ' ', mb_substr($answer['text'], 0, 300))
                    : "{$card['title']}: ".implode('، ', array_map(fn (array $line) => "{$line['label']} {$line['value']}", $card['lines']))));
            }
        }

        return $failures;
    }

    /** Of the code that decides what a rehearsal finds. */
    private function version(): string
    {
        $files = collect(Finder::create()->files()->in(dirname(__DIR__))->name('*.php')->sortByName());

        return md5($files->map(fn ($file) => md5_file($file->getPathname()))->implode(''));
    }
}

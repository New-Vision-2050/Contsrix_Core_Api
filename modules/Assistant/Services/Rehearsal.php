<?php

declare(strict_types=1);

namespace Modules\Assistant\Services;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Enums\FieldKind;
use Modules\Assistant\Enums\TurnStatus;
use Modules\Assistant\Models\Event;
use Modules\Assistant\Models\Import;
use Modules\Assistant\Models\Turn;
use Modules\Assistant\Records\Field;
use Modules\Assistant\Records\Record;
use Modules\Ecommerce\Banner\Models\Banner;
use Modules\Ecommerce\EcoCategory\Models\EcoCategory;
use Modules\Project\ProjectType\Models\ProjectType;
use Modules\User\Models\User;
use Modules\WebsiteCMS\CategoryWebsiteCMS\Models\CategoryWebsiteCMS;
use Modules\WebsiteCMS\Founder\Models\Founder;
use Modules\WebsiteCMS\WebsiteIcon\Models\WebsiteIcon;
use Modules\WebsiteCMS\WebsiteNews\Models\WebsiteNews;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Adds, edits and deletes made-up records the way the chat does: a message, the tool, the card and its
 * confirmation. It edits every field, and looks for anything else that changed with it. The tests run it,
 * and assistant:rehearse runs it in the test company of a deployment.
 */
class Rehearsal
{
    /** What a screen changes together with the field, and a delete that it always refuses. */
    private const EXPECTED = [
        'branch: edit phone: also changed column.phone_code',
        'branch: delete: لا يمكن الحذف لأن به إدارات',
        'employee: edit job_code: also changed column.management_hierarchy_id',
        'management: edit branch: also changed column.path',
        'project_type: edit parent: also changed column.path',
        'project_sub_type: edit parent: also changed column.path',
        'project: delete: لا يمكن حذف المشروع لأنه يحتوي على',
        'term: edit parent: also changed column.path',
        'document_requirement: edit repetition: also changed column.repetition_interval_type',
        'maintenance_notification: edit contractor: also changed column.contractor_name',
    ];

    private Viewer $viewer;

    /** Keeps the emails and codes of this run apart from those of earlier ones. */
    private string $run;

    /** @var list<array{Record, string}> what it added. The next kinds choose from it */
    private array $kept = [];

    public function __construct(
        private readonly Application $app,
        private readonly RecordForm $form,
    ) {}

    public function withoutLimits(): void
    {
        config(['assistant.daily_turns_per_user' => PHP_INT_MAX]);
        foreach ([ThrottleRequests::class, ThrottleRequestsWithRedis::class] as $throttle) {
            $this->app->bind($throttle, fn () => new class
            {
                public function handle($request, $next)
                {
                    return $next($request);
                }
            });
        }
    }

    public function as(User $user): self
    {
        setPermissionsTeamId($user->company_id);
        $this->viewer = new Viewer($user->fresh(), null, false);
        $this->run = now()->format('His');
        // One that broke off would keep the chat busy.
        Turn::query()->withoutTenancy()->where('user_id', $user->id)->where('status', TurnStatus::RUNNING)->update(['status' => TurnStatus::FAILED]);

        return $this;
    }

    public function viewer(): Viewer
    {
        return $this->viewer;
    }

    /** Two types with two levels below each, which the screens of projects and products ask for. */
    public function addLevels(): void
    {
        foreach (['مباني', 'طرق'] as $name) {
            $section = EcoCategory::query()->create(['name' => $this->both("قسم {$name}"), 'company_id' => $this->company()]);
            EcoCategory::query()->create(['name' => $this->both("فرعي {$name}"), 'parent_id' => $section->id, 'company_id' => $this->company()]);
            $above = null;
            foreach (['', ' سكنية', ' سكنية كبيرة'] as $level) {
                $above = ProjectType::query()->create(['name' => $name.$level, 'parent_id' => $above?->id, 'company_id' => $this->company(), 'is_active' => 1]);
            }
        }
    }

    /** As in the settings of a project type: a project shows no tabs before that. */
    public function openTabs(): void
    {
        $types = ProjectType::query()->where('company_id', $this->company())->whereHas('parent', fn ($parent) => $parent->whereNotNull('parent_id'))->get();
        foreach ($types as $type) {
            foreach (['employeeContractSetting', 'attachmentCycleSetting', 'archiveLibrarySetting'] as $tab) {
                $type->{$tab}()->updateOrCreate([], ['is_all_data_visible' => 1]);
            }
            foreach (['contractorSetting', 'constructionSetting', 'safetyTaskSetting', 'maintenanceEmergencySetting', 'projectManagementSetting', 'projectOrderPermitSetting'] as $tab) {
                $type->{$tab}()->updateOrCreate([], ['is_shown' => 1]);
            }
        }
    }

    /**
     * One message to the model itself, through the assistant service.
     *
     * @param  list<UploadedFile>  $files
     * @return array{conversation: string, text: string, card: array<string, mixed>|null, seconds: float, calls: list<array{tool: string, arguments: array<string, mixed>, outcome: string}>}
     */
    public function say(string $text, ?string $conversation, string $service, array $files = []): array
    {
        $turn = $this->send('messages', ['text' => $text, 'conversation_id' => $conversation], files: $files)['payload'];
        $start = microtime(true);
        $stream = Http::withHeaders(['X-Assistant-Turn' => $turn['stream_token']])->timeout($files === [] ? 290 : 1200)->post($service)->body();
        preg_match_all('/^data: ?(.+)$/m', $stream, $found);
        $events = collect($found[1])->map(fn (string $event) => json_decode($event, true));

        return [
            'conversation' => $turn['conversation_id'],
            'text' => $events->map(fn (array $event) => $event['delta'] ?? $event['code'] ?? '')->implode(''),
            'card' => $events->firstWhere('type', 'card')['card'] ?? null,
            'seconds' => round(microtime(true) - $start, 1),
            'calls' => Event::query()->where('turn_id', $turn['turn_id'])->oldest()->get()
                ->map(fn (Event $event) => ['tool' => $event->tool, 'arguments' => $event->arguments, 'outcome' => $event->outcome->value])->all(),
        ];
    }

    /** @return string|null why it did not work */
    public function confirm(string $card): ?string
    {
        $done = $this->send("actions/{$card}/confirm", [])['payload'] ?? null;

        return ($done['status'] ?? null) === 'done' ? null : ($done['message'] ?? 'not confirmed').' '
            .DB::table('assistant_events')->where('user_id', $this->viewer->user->id)->latest('id')->value('reason');
    }

    /** @return list<string> what did not work as it should, in adding two and editing every field of one */
    public function failures(Record $record): array
    {
        return $this->unexpected($record, $this->walk($record));
    }

    /**
     * Deletes what failures() added, the newest first.
     *
     * @return list<string>
     */
    public function clearUp(): array
    {
        $failures = array_map(fn (array $one) => $this->unexpected($one[0], $this->delete(...$one)), array_reverse($this->kept));
        $this->kept = [];

        return array_merge(...$failures);
    }

    /**
     * Removes what the chats added and did not delete, so the next run does not find two with one name.
     *
     * @param  list<Record>  $records
     */
    public function leavingNothing(array $records, Closure $do): mixed
    {
        $before = array_map($this->ids(...), $records);
        try {
            return $do();
        } finally {
            foreach ($records as $at => $record) {
                foreach (array_diff($this->ids($record), $before[$at]) as $id) {
                    rescue(fn () => $this->find($record, $id)->delete(), report: false);
                }
            }
        }
    }

    /** What its screen never deletes, and what a rehearsal that broke off has left. */
    public function sweep(Record $record): void
    {
        foreach ($this->ids($record) as $id) {
            $model = $this->find($record, $id);
            // An uploaded file may have given one of the people who stay another email. Their login keeps the first.
            $written = $record->type === 'employee' ? $model->email : json_encode($this->form->current($record, $model), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (preg_match('/اختبار [a-z]|example\.test/u', (string) $written)) {
                if ($record->type === 'branch') {
                    DB::table('users_can_access_management_hierarchies')->where('management_hierarchy_id', $id)->delete();
                }
                // Another record may still use it. Then it stays.
                rescue(fn () => $model->delete(), report: false);
            }
        }
    }

    /**
     * @param  list<string>  $failures
     * @return list<string>
     */
    private function unexpected(Record $record, array $failures): array
    {
        $failures = array_map(fn (string $failure) => "{$record->type}: {$failure}", $failures);

        return array_values(array_filter($failures, fn (string $failure) => ! Str::startsWith($failure, self::EXPECTED)));
    }

    /** @return list<string> */
    private function walk(Record $record): array
    {
        $ids = $failures = [];
        if (isset($record->routes['add']) && $record->adder === null) {
            $before = $this->ids($record);
            $failure = $this->addWithTheLeast($record);
            $failure === null || $failures[] = "add with the least: {$failure}";
            $this->kept = [...$this->kept, ...array_map(fn (string $id) => [$record, $id], array_diff($this->ids($record), $before))];
        }
        foreach ([1, 2] as $number) {
            $before = $this->ids($record);
            if (isset($record->routes['add'])) {
                $values = $this->sample($record, $number);
                $failure = $this->change($record, 'add', null, $values);
                if ($failure !== null) {
                    return [...$failures, "add: {$failure}"];
                }
            } else {
                $this->addByItsScreen($record->type, $number);
            }
            $ids[] = last(array_diff($this->ids($record), $before)) ?: null;
        }
        if (in_array(null, $ids, true)) {
            return [...$failures, 'add: nothing was saved'];
        }

        array_push($this->kept, ...array_map(fn (string $id) => [$record, $id], $ids));

        $saved = $this->form->current($record, $this->find($record, $ids[1]));
        foreach (isset($record->routes['add']) ? $record->offered('add') : [] as $field) {
            if (isset($values[$field->name]) && in_array($field, $record->fields, true) && blank($saved[$field->param])) {
                $failures[] = "add: {$field->name} was not saved";
            }
        }
        foreach (isset($record->routes['edit']) ? $record->offered('edit') : [] as $field) {
            $failure = $this->edit($record, $field, $ids[1]);
            $failure === null || $failures[] = "edit {$field->name}: {$failure}";
        }

        return $failures;
    }

    /** @return list<string> */
    private function delete(Record $record, string $id): array
    {
        if (! isset($record->routes['delete'])) {
            return [];
        }
        $failure = $this->change($record, 'delete', $this->nameOf($record, $id), []);

        return $failure !== null || in_array($id, $this->ids($record), true) ? ['delete: '.($failure ?? 'still there')] : [];
    }

    /** Gives only what it is asked for, as people do. */
    private function addWithTheLeast(Record $record): ?string
    {
        $values = [];
        $sample = $this->sample($record, 4);
        while (true) {
            $answer = $this->change($record, 'add', null, $values);
            $asked = array_filter($record->offered('add'), fn (Field $field) => isset($sample[$field->name])
                && ! isset($values[$field->name]) && preg_match('/^- '.preg_quote($field->label(), '/').'(،|:|$)/mu', (string) $answer));
            if ($asked === []) {
                return $answer;
            }
            $values += Arr::only($sample, array_column($asked, 'name'));
        }
    }

    private function edit(Record $record, Field $field, string $id): ?string
    {
        $model = $this->find($record, $id);
        $followers = [];
        foreach ($record->fields as $other) {
            in_array($other->follows, [$field->param, ...array_column($followers, 'param')], true) && $followers[] = $other;
        }
        $asked = array_filter($followers, fn (Field $other) => $other->isOffered());
        if ($record->type === 'folder' && $field->name === 'access') {
            $asked[] = $followers[] = Arr::first($record->fields, fn (Field $other) => $other->name === 'employees');
        }
        $values = $this->filled($record, [$field, ...$asked], 3, $this->form->current($record, $model), $id);
        if (! isset($values[$field->name])) {
            return 'nothing to choose from';
        }

        $before = $this->saved($record, $model);
        $failure = $this->change($record, 'edit', $this->nameOf($record, $id), $values);
        if ($failure !== null) {
            // The only choice there is, is what it has already.
            return str_contains($failure, __('assistant_records.already_so')) ? null : $failure;
        }

        $after = $this->saved($record, $model->fresh());
        $changed = array_keys(array_diff_assoc(array_map(json_encode(...), $after), array_map(json_encode(...), $before)));
        $others = array_diff($changed, Arr::flatten(array_map(fn ($param) => ["field.{$param}", "column.{$param}"], [$field->param, ...array_column($followers, 'param')])));

        return match (true) {
            ! in_array("field.{$field->param}", $changed, true) => 'not saved',
            $others !== [] => 'also changed '.implode(', ', array_map(fn ($key) => "{$key} ".json_encode($before[$key]).' -> '.json_encode($after[$key]), $others)),
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $values
     * @return string|null why it did not work
     */
    public function change(Record $record, string $action, ?string $name, array $values): ?string
    {
        // Emails and phones count only when the user wrote them.
        $opened = $this->send('messages', ['text' => 'نفذ '.implode(' ', Arr::flatten($values))]);
        $turn = $opened['payload']['stream_token'] ?? null;
        if ($turn === null) {
            return 'the chat is closed: '.json_encode($opened['message'] ?? $opened, JSON_UNESCAPED_UNICODE);
        }
        $answer = $this->send('turn/tools/change_record', ['arguments' => array_filter([
            'action' => $action, 'type' => $record->type, 'name' => $name, 'values' => $values,
        ])], $turn);
        $this->send('turn/finish', ['status' => 'done'], $turn);
        if (! isset($answer['card'])) {
            return $answer['answer'] ?? json_encode($answer, JSON_UNESCAPED_UNICODE);
        }
        if (str_contains(json_encode($answer['card']), 'assistant_records.')) {
            return 'the card has a label without a translation';
        }

        return $this->confirm($answer['card']['id']);
    }

    /**
     * One call of a tool as a model would make it, whatever the user wrote.
     *
     * @param  array<string, mixed>  $arguments
     * @param  string|null  $tenant  the company that the browser says it is in, when it is not the user's own
     * @return array<string, mixed> what the model would read
     */
    public function attempt(string $tool, array $arguments, ?string $tenant = null): array
    {
        $opened = $this->send('messages', ['text' => 'نفذ '.implode(' ', Arr::flatten($arguments))], tenant: $tenant);
        $turn = $opened['payload']['stream_token'] ?? null;
        if ($turn === null) {
            return ['error' => 'closed', 'message' => $opened['message'] ?? ''];
        }

        return tap($this->send("turn/tools/{$tool}", ['arguments' => $arguments], $turn), fn () => $this->send('turn/finish', ['status' => 'done'], $turn));
    }

    /**
     * One upload, with what a model would have read in it.
     *
     * @param  array<string, mixed>  $answer  the values, when the file is not a table
     * @return array<string, mixed>
     */
    public function attemptFile(UploadedFile $file, string $text = '', array $answer = []): array
    {
        $opened = $this->send('messages', ['text' => 'حدث الملفات'], files: [$file])['payload'];
        $turn = $opened['stream_token'];
        $import = Import::query()->where('conversation_id', $opened['conversation_id'])->latest()->firstOrFail();
        $this->send('turn/files/read', ['texts' => array_fill_keys(array_column($import->files, 'id'), $text)], $turn);

        return tap($this->send('turn/files/fill', ['answers' => $answer === [] ? [] : ['document.0' => $answer]], $turn), fn () => $this->send('turn/finish', ['status' => 'done'], $turn));
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  string|null  $turn  the assistant service's token. Without it, the user's own login
     * @param  list<UploadedFile>  $files
     * @return array<string, mixed>
     */
    private function send(string $path, array $body, ?string $turn = null, array $files = [], ?string $tenant = null): array
    {
        $headers = $turn === null
            ? ['Authorization' => 'Bearer '.JWTAuth::claims(['token_ability' => 'access-api', 'auth_time' => 0])->fromUser($this->viewer->user), 'X-Tenant' => $tenant ?? $this->company()]
            : ['X-Assistant-Turn' => $turn, 'X-Assistant-Secret' => config('assistant.service_secret')];
        $request = $files === []
            ? Request::create("/api/v1/assistant/{$path}", 'POST', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: json_encode($body))
            : Request::create("/api/v1/assistant/{$path}", 'POST', array_filter($body), files: ['files' => $files], server: ['HTTP_ACCEPT' => 'application/json']);
        $request->headers->add([...$headers, 'Accept-Language' => 'ar']);

        // It would go on with the login of the request before.
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();
        $response = $this->app->make(Kernel::class)->handle($request);
        tenancy()->initialize($this->viewer->user->company_id);
        $this->app->setLocale('ar');

        return json_decode((string) $response->getContent(), true) ?? ['status' => $response->getStatusCode()];
    }

    /** @return list<string> */
    private function ids(Record $record): array
    {
        return array_map(strval(...), $record->lookup->names($this->viewer, [], null)->keys()->all());
    }

    private function nameOf(Record $record, string $id): string
    {
        return $record->lookup->names($this->viewer, [], null)[$id];
    }

    private function find(Record $record, string $id): Model
    {
        return $record->lookup->find($this->viewer, $id);
    }

    /** @return array<string, mixed> the table row, and what the form reads from other tables */
    private function saved(Record $record, Model $model): array
    {
        $row = Arr::except((array) DB::table($model->getTable())->where($model->getKeyName(), $model->getKey())->first(), ['updated_at']);

        return [
            ...Arr::prependKeysWith($row, 'column.'),
            ...Arr::prependKeysWith($this->form->current($record, $model->fresh()), 'field.'),
        ];
    }

    /** @return array<string, mixed> what someone could write to add one */
    public function values(Record $record): array
    {
        return $this->sample($record, 2);
    }

    /** @return array<string, list<string>> kind of record => the names of what it added and did not delete yet */
    public function names(): array
    {
        $names = [];
        foreach ($this->kept as [$record, $id]) {
            $names[$record->type][] = $this->nameOf($record, $id);
        }

        return $names;
    }

    public function idOf(Record $record, string $name): string
    {
        return (string) $record->lookup->names($this->viewer, [], null)->search($name);
    }

    /** @return array<string, mixed> */
    private function sample(Record $record, int $number): array
    {
        if ($record->type === 'employee') {
            return [
                'first_name' => 'هاني', 'last_name' => ['', 'الأول', 'الثاني'][$number], 'nationality' => 'SA',
                'branch' => collect($record->fields)->firstWhere('name', 'branch')->lookup->names($this->viewer, [], null)->first(),
                'job_title' => collect($record->fields)->firstWhere('name', 'job_title')->lookup->names($this->viewer, [], null)->first(),
                'email' => "hany{$this->run}{$number}@example.test", 'phone' => $this->phone("employee{$number}"),
            ];
        }

        return $this->filled($record, $record->offered('add'), $number, ['country_id' => tenant('country_id')]);
    }

    /**
     * @param  list<Field>  $fields
     * @param  array<string, mixed>  $params  what the lookups depend on
     * @return array<string, mixed>
     */
    private function filled(Record $record, array $fields, int $number, array $params, ?string $except = null): array
    {
        $values = [];
        foreach ($fields as $field) {
            $names = $field->lookup?->names($this->viewer, $params, null)->except($except);
            $values[$field->name] = $this->value($record, $field, $number, $names, $params[$field->param] ?? null);
            if ($field->kind === FieldKind::LOOKUP && $names->isNotEmpty()) {
                $params[$field->param] = $names->search($values[$field->name]);
            }
        }

        return array_filter($values, fn ($value) => $value !== null);
    }

    private function value(Record $record, Field $field, int $number, ?Collection $names, mixed $now): mixed
    {
        $options = array_keys($field->options ?? []);
        $id = $this->run.$number;

        return match (true) {
            $field->name === 'publishing' => $number === 1 ? 'draft' : 'published',
            $field->name === 'code' || $field->name === 'sku' => "T{$number}".Str::random(6),
            $field->name === 'country' => $number === 3 ? 'مصر' : 'المملكة العربية السعودية',
            $field->name === 'city' => $names->contains('Jeddah') ? ($number === 3 ? 'Jeddah' : 'Riyadh') : $names->last(),
            // Not every type and category has the levels that a project and a product need.
            $field->name === 'project_type' && $names->contains('مباني') => $number === 3 ? 'طرق' : 'مباني',
            $field->name === 'category' && $names?->contains('قسم مباني') => $number === 3 ? 'قسم طرق' : 'قسم مباني',
            str_ends_with($field->name, 'url') || $field->name === 'link' => "https://example.test/{$record->type}/{$id}",
            $field->name === 'time' => "1{$number}:30",
            $field->kind === FieldKind::TEXT => "اختبار {$record->type} {$field->name} {$id}",
            $field->kind === FieldKind::EMAIL => str_replace('_', '', "{$record->type}.{$field->name}{$id}@example.test"),
            $field->kind === FieldKind::PHONE => $this->phone("{$record->type}{$field->name}{$number}"),
            $field->kind === FieldKind::NUMBER => $number + 1,
            $field->kind === FieldKind::YES_NO => $number !== 3,
            $field->kind === FieldKind::DATE => now()->addDays(str_contains($field->name, 'end') || str_contains($field->name, 'expire') ? 20 + $number : $number)->toDateString(),
            $field->kind === FieldKind::MONTH_DAY => $field->name === 'from' ? "09-2{$number}" : '09-2'.($number + 3),
            $field->kind === FieldKind::CHOICE => (string) ($number === 3 ? Arr::last($options, fn ($option) => (string) $option !== (string) $now) : $options[min($number, count($options)) - 1]),
            $field->kind === FieldKind::LOOKUP => $number === 3 ? ($names->except($now ?? [])->last() ?? $names->last()) : $names->first(),
            // A private folder is seen by its employees only.
            $record->type === 'folder' && $field->name === 'employees' => $names->only($number === 3 ? [(string) $this->viewer->user->id] : $names->keys()->all())->values()->all(),
            $field->kind === FieldKind::LOOKUPS => [$number === 3 ? $names->last() : $names->first()],
        };
    }

    private function phone(string $of): string
    {
        return '055'.(1000000 + crc32($of.$this->run) % 8000000);
    }

    /** The ones that start with a picture. */
    private function addByItsScreen(string $type, int $number): void
    {
        $both = fn (string $field) => [$field => $this->both("اختبار {$type} {$this->run}{$number}")];
        $own = ['company_id' => $this->company()];
        match ($type) {
            'founder' => Founder::query()->create([...$both('name'), ...$both('job_title'), ...$both('description'), ...$own]),
            'website_icon' => WebsiteIcon::query()->create([...$both('name'), 'website_icon_category_type' => 'approvals', ...$own]),
            'website_news' => WebsiteNews::query()->create([
                ...$both('title'), ...$both('content'), 'publish_date' => now()->toDateString(), ...$own,
                'category_website_cms_id' => CategoryWebsiteCMS::query()->create([...$both('name'), 'category_type' => 2, ...$own])->id,
            ]),
            'store_banner' => Banner::query()->create(['type' => 'home', 'url' => "https://example.test/{$type}/{$this->run}{$number}", 'is_active' => 1, ...$own]),
        };
    }

    /** @return array{ar: string, en: string} */
    private function both(string $text): array
    {
        return ['ar' => $text, 'en' => $text];
    }

    private function company(): string
    {
        return (string) $this->viewer->user->company_id;
    }
}

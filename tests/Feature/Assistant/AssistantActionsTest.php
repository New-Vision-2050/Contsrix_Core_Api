<?php

declare(strict_types=1);

namespace Tests\Feature\Assistant;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Assistant\Support\Picker;
use Modules\Assistant\Tools\ChangeRecordTool;
use Modules\Company\CompanyCore\Models\Company;
use Modules\Company\CompanyCore\Models\Domain;
use Modules\JobTitle\Models\JobTitle;
use Modules\RoleAndPermission\Enums\Permission;
use Modules\User\Models\User;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Mailer\SentMessage;
use Tests\Support\CreatesCompanies;
use Tests\Support\TalksToAssistant;
use Tests\TestCase;

/**
 * The assistant changes nothing by itself: it shows a card, and the user's own login confirms it.
 */
class AssistantActionsTest extends TestCase
{
    use CreatesCompanies;
    use DatabaseTransactions;
    use TalksToAssistant;

    private const SAID = 'ضيف موظف اسمه خالد العمري ايميله khaled@example.test وجواله 0501234567 سعودي محاسب';

    private const EMPLOYEE = [
        'first_name' => 'خالد', 'last_name' => 'العمري', 'email' => 'khaled@example.test',
        'phone' => '0501234567', 'nationality' => 'SA', 'job_title' => 'محاسب',
    ];

    private Company $company;

    private User $actor;

    private User $colleague;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('assistant_actions')) {
            $this->markTestSkipped('Database tables missing.');
        }

        config(['mail.default' => 'array']);
        $this->switchOnAssistant(writes: ['*']);
        $this->company = $this->createCompany();
        $this->actor = $this->named($this->createEmployee($this->company), 'مدير الفرع');
        $this->colleague = $this->named($this->createEmployee($this->company), 'سامي محمد الحربي', $this->branchOf($this->actor));
        DB::table('management_hierarchies')->where('id', $this->branchOf($this->actor))->update(['name' => 'الرياض']);
        $this->owner = $this->createEmployee($this->company);
        DB::table('users')->where('company_id', $this->company->id)->update(['is_owner' => DB::raw("id = '{$this->owner->id}'")]);
        $this->mainManagement((int) $this->branchOf($this->actor));
        Domain::query()->create(['domain' => Str::random(8).'.example.test', 'company_id' => $this->company->id]);
        tenancy()->initialize($this->company);
        foreach (['general_manager' => 'مدير عام', 'x' => 'محاسب'] as $type => $name) {
            JobTitle::query()->create(['name' => ['ar' => $name, 'en' => $name], 'type' => $type, 'job_type_id' => (string) Str::uuid()]);
        }
        app()->setLocale('ar');
    }

    public function test_an_employee_is_added_only_after_the_card_is_confirmed(): void
    {
        $this->grant($this->actor, Permission::USER_CREATE());

        $card = $this->propose(self::SAID, 'change_record', $this->adding())->json('card');
        $this->assertSame(['pending', 'إضافة موظف'], [$card['status'], $card['title']]);
        $this->assertSame(
            ['خالد العمري', 'khaled@example.test', '+966 501234567', 'المملكة العربية السعودية', 'محاسب', 'الرياض'],
            array_column($card['lines'], 'value'),
        );
        $this->assertStringContainsString('khaled@example.test', $card['warning']);
        $this->assertDatabaseMissing('users', ['email' => 'khaled@example.test']);

        $this->confirm($card['id'])->assertOk()->assertJsonPath('payload.status', 'done')
            ->assertJsonPath('payload.message', 'تمت إضافة الموظف وأُرسلت له رسالة الدعوة.');
        $user = User::query()->where('email', 'khaled@example.test')->sole();
        $this->assertSame([(string) $this->company->id, 'خالد العمري', '+966501234567'], [(string) $user->company_id, $user->name, $user->phone]);
        $this->assertSame([$this->branchOf($this->actor), false], [$this->branchOf($user), (bool) $user->is_owner]);
        $this->assertCount(1, $this->mailTo('khaled@example.test'));

        // A second press changes nothing.
        $this->confirm($card['id'])->assertOk()->assertJsonPath('payload.status', 'done');
        $this->assertCount(1, $this->mailTo('khaled@example.test'));
        $this->assertSame(['confirmed', 'proposed'], $this->outcomes('change_record'));
    }

    public function test_it_asks_for_everything_that_is_missing_at_once(): void
    {
        $this->grant($this->actor, Permission::USER_CREATE());

        // The phone and email are the model's own invention: the user never wrote them.
        $answer = $this->propose('ضيف موظف اسمه خالد', 'change_record', $this->adding([
            'first_name' => 'خالد', 'email' => 'khaled@example.test', 'phone' => '0501234567', 'job_title' => 'طيار',
        ]))->assertJsonMissingPath('card')->json('answer');

        foreach (['الاسم الأخير', 'البريد', 'الجوال', 'الجنسية', '«طيار» غير موجود. المتاح: '] as $expected) {
            $this->assertStringContainsString($expected, $answer);
        }
        $this->assertStringNotContainsString('الفرع', $answer);

        $this->assertStringContainsString('مسجل من قبل', $this->propose(
            str_replace('khaled@example.test', $this->colleague->email, self::SAID), 'change_record', $this->adding(['email' => $this->colleague->email] + self::EMPLOYEE),
        )->json('answer'));
        // Without an owner, the next user would become one.
        DB::table('users')->where('id', $this->owner->id)->update(['is_owner' => 0]);
        $this->assertStringContainsString('ليس لها مالك', $this->propose(self::SAID, 'change_record', $this->adding())->json('answer'));
        $this->assertDatabaseMissing('assistant_actions', ['user_id' => $this->actor->id]);
    }

    public function test_rights_and_changes_to_everything_never_become_another_change(): void
    {
        $stop = ['action' => 'edit', 'type' => 'employee', 'name' => 'سامي الحربي', 'values' => ['status' => 'inactive']];
        foreach (['الغي صلاحية التعديل من سامي الحربي', 'خلي سامي الحربي أدمن', 'وقف كل الموظفين', 'وقف سامي الحربي، لا خلاص سيبه'] as $text) {
            $token = $this->send($text)->json('payload.stream_token');
            $this->tool($token, 'change_record', $stop)->assertOk()->assertJsonPath('answer', __('assistant.not_from_chat', locale: 'ar'))->assertJsonMissingPath('card');
            $this->finish($token);
        }
    }

    public function test_the_permission_is_checked_for_the_card_and_again_for_the_change(): void
    {
        $this->propose(self::SAID, 'change_record', $this->adding())->assertJsonPath('error', 'not_allowed')
            ->assertJsonPath('answer', 'حسابك ليس لديه صلاحية إضافة موظف. اطلبها من مدير النظام لو تحتاجها.')
            ->assertJsonMissingPath('card');

        $this->grant($this->actor, Permission::USER_CREATE());
        $id = $this->propose(self::SAID, 'change_record', $this->adding())->json('card.id');
        DB::table('model_has_roles')->where('model_uuid', $this->actor->id)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->confirm($id)->assertOk()->assertJsonPath('payload.status', 'failed');
        $this->assertDatabaseMissing('users', ['email' => 'khaled@example.test']);
        $this->assertSame(['proposed', 'refused', 'refused'], $this->outcomes('change_record'));
    }

    public function test_only_the_users_own_login_can_confirm(): void
    {
        $this->grant($this->actor, Permission::USER_CREATE());
        $token = $this->send(self::SAID)->json('payload.stream_token');
        $id = $this->tool($token, 'change_record', $this->adding())->json('card.id');

        $this->service($token)->postJson("/api/v1/assistant/actions/{$id}/confirm")->assertUnauthorized();

        $this->app['auth']->forgetGuards();
        $this->grant($this->colleague, Permission::USER_CREATE());
        $this->flushHeaders()->actingAs($this->colleague->fresh(), 'api')->withHeaders(['X-Tenant' => (string) $this->company->id])
            ->postJson("/api/v1/assistant/actions/{$id}/confirm")->assertNotFound();

        $this->assertDatabaseHas('assistant_actions', ['id' => $id, 'status' => 'pending']);
        $this->assertDatabaseMissing('users', ['email' => 'khaled@example.test']);
    }

    public function test_a_cancelled_replaced_or_old_card_does_nothing(): void
    {
        $this->grant($this->actor, Permission::USER_UPDATE());
        $this->grant($this->actor, Permission::SUB_ENTITY_UPDATE());
        $stop = $this->editing('سامي', ['status' => 'inactive']);

        $cancelled = $this->propose('وقف سامي', 'change_record', $stop)->json('card.id');
        $this->dashboard()->postJson("/api/v1/assistant/actions/{$cancelled}/cancel")->assertJsonPath('payload.status', 'cancelled');
        $this->confirm($cancelled)->assertJsonPath('payload.status', 'cancelled');

        $token = $this->send('وقف سامي')->json('payload.stream_token');
        $replaced = $this->tool($token, 'change_record', $stop)->json('card.id');
        $this->tool($token, 'change_record', $stop)->assertJsonPath('error', 'not_allowed')->assertJsonMissingPath('card');
        $this->finish($token);
        $conversation = DB::table('assistant_actions')->where('id', $replaced)->value('conversation_id');
        $token = $this->dashboard()->postJson('/api/v1/assistant/messages', ['text' => 'وقف سامي', 'conversation_id' => $conversation])->json('payload.stream_token');
        $old = $this->tool($token, 'change_record', $stop)->json('card.id');
        $this->confirm($replaced)->assertJsonPath('payload.status', 'cancelled');

        $this->travel(11)->minutes();
        $this->confirm($old)->assertJsonPath('payload.status', 'expired');
        $this->assertSame('1', $this->statusOf($this->colleague));
    }

    public function test_an_employee_is_moved_and_stopped_unless_the_record_changed_meanwhile(): void
    {
        $this->grant($this->actor, Permission::USER_UPDATE());
        $this->grant($this->actor, Permission::SUB_ENTITY_UPDATE());
        $jeddah = $this->branch('جدة');
        DB::table('users_can_access_management_hierarchies')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $this->actor->id, 'management_hierarchy_id' => $jeddah,
        ]);

        $card = $this->propose('انقل سامي لجدة ووقفه', 'change_record', $this->editing('سامي', ['branch' => 'جده', 'status' => 'inactive']))->json('card');
        $this->assertSame(
            [['الفرع', 'الرياض', 'جدة'], ['الحالة', 'نشط', 'غير نشط']],
            array_map(fn (array $line) => [$line['label'], $line['before'], $line['value']], array_slice($card['lines'], 1)),
        );
        DB::table('company_users_companies')->where('global_company_user_id', $this->colleague->global_company_user_id)->update(['status' => '0']);
        $this->confirm($card['id'])->assertJsonPath('payload.status', 'failed')
            ->assertJsonPath('payload.message', 'البيانات تغيرت بعد ظهور الكارت، فلم يُنفذ شيء. اطلبها من جديد.');
        $this->assertNotSame((string) $jeddah, $this->branchOf($this->colleague));

        $id = $this->propose('انقل سامي لجدة', 'change_record', $this->editing('سامي', ['branch' => 'جدة']))->json('card.id');
        $this->confirm($id)->assertJsonPath('payload.status', 'done');
        $this->assertSame([(string) $jeddah, '0'], [$this->branchOf($this->colleague), $this->statusOf($this->colleague)]);
    }

    public function test_employees_out_of_reach_can_not_be_changed(): void
    {
        $this->grant($this->actor, Permission::USER_UPDATE());
        $this->grant($this->actor, Permission::SUB_ENTITY_UPDATE());
        $this->named($this->createEmployee($this->company), 'كريم البعيد');
        $this->named($this->createEmployee($this->company), 'سامي محمد الزهراني', $this->branchOf($this->actor));
        $this->branch('جدة');
        tenancy()->initialize($this->company);

        $cases = [
            'موظف: «كريم» غير موجود' => $this->editing('كريم', ['status' => 'inactive']),
            'أكثر من واحد بهذا الاسم «سامي محمد»' => $this->editing('سامي محمد', ['status' => 'inactive']),
            'لا يمكن تعديل حسابك' => $this->editing('مدير الفرع', ['status' => 'inactive']),
            '«جدة» غير موجود' => $this->editing('سامي الحربي', ['branch' => 'جدة']),
            'فلا يوجد ما يتغير' => $this->editing('سامي الحربي', ['status' => 'active']),
        ];
        foreach ($cases as $expected => $arguments) {
            config(['assistant.daily_turns_per_user' => 50]);
            $this->assertStringContainsString($expected, (string) $this->propose('عدل', 'change_record', $arguments)->assertJsonMissingPath('card')->json('answer'));
        }
    }

    public function test_choices_that_the_user_did_not_make_are_asked_for(): void
    {
        $this->grant($this->actor, Permission::USER_CREATE());
        DB::table('users_can_access_management_hierarchies')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $this->actor->id, 'management_hierarchy_id' => $this->branch('جدة'),
        ]);
        tenancy()->initialize($this->company);
        $client = fn (string $said, array $branches) => $this->propose("ضيف عميل اسمه محمود رقمه 0501234567 ايميله m@example.test {$said}", 'change_record', [
            'action' => 'add', 'type' => 'client', 'values' => ['name' => 'محمود', 'phone' => '0501234567', 'email' => 'm@example.test', 'branches' => $branches],
        ]);

        $this->assertStringContainsString('الفروع، من: ', $client('', ['الرياض', 'جدة'])->assertJsonMissingPath('card')->json('answer'));
        $this->assertSame('جدة', collect($client('في جده', ['جدة'])->json('card.lines'))->firstWhere('label', 'الفروع')['value']);
        $this->assertSame('جدة', collect($client('في جده', ['الرياض', 'جدة'])->json('card.lines'))->firstWhere('label', 'الفروع')['value']);
        $this->assertSame('الرياض، جدة', collect($client('في كل الفروع', ['الرياض', 'جدة'])->json('card.lines'))->firstWhere('label', 'الفروع')['value']);
    }

    public function test_going_on_about_a_record_that_was_just_added_changes_it(): void
    {
        $this->grant($this->actor, Permission::LEAVE_TYPE_CREATE());
        $conversation = null;
        $add = function (array $values) use (&$conversation): TestResponse {
            $turn = $this->dashboard()->postJson('/api/v1/assistant/messages', ['text' => "كمل {$values['name']}", 'conversation_id' => $conversation])->assertOk()->json('payload');
            $conversation = $turn['conversation_id'];
            $response = $this->tool($turn['stream_token'], 'change_record', ['action' => 'add', 'type' => 'leave_type', 'values' => $values])->assertOk();
            $this->finish($turn['stream_token']);

            return $response;
        };
        $this->confirm($add(['name' => 'إجازة زواج', 'paid' => true])->json('card.id'))->assertJsonPath('payload.status', 'done');

        // The permission of the change counts, not that of the add.
        $again = ['name' => 'إجازة زواج', 'paid' => false];
        $this->assertStringContainsString('تعديل', $add($again)->assertJsonPath('error', 'not_allowed')->json('answer'));
        $this->grant($this->actor, Permission::LEAVE_TYPE_UPDATE());
        $card = $add($again)->json('card');
        $this->assertStringContainsString('تعديل', $card['title']);
        $this->confirm($card['id'])->assertJsonPath('payload.status', 'done');
        $this->assertSame([0], DB::table('leave_types')->where(['company_id' => $this->company->id, 'name' => 'إجازة زواج'])->pluck('is_payed')->all());

        $this->assertStringContainsString('إضافة', $add(['name' => 'إجازة حج', 'paid' => true])->json('card.title'));
    }

    public function test_correcting_a_record_that_is_still_on_its_card_changes_the_card(): void
    {
        $this->grant($this->actor, Permission::LEAVE_TYPE_CREATE());
        $conversation = null;
        $change = function (array $arguments) use (&$conversation): TestResponse {
            $turn = $this->dashboard()->postJson('/api/v1/assistant/messages', ['text' => 'كمل '.($arguments['values']['name'] ?? ''), 'conversation_id' => $conversation])->assertOk()->json('payload');
            $conversation = $turn['conversation_id'];
            $response = $this->tool($turn['stream_token'], 'change_record', ['type' => 'leave_type', ...$arguments])->assertOk();
            $this->finish($turn['stream_token']);

            return $response;
        };
        $change(['action' => 'add', 'values' => ['name' => 'إجازة زواج', 'paid' => true]])->assertJsonStructure(['card' => ['id']]);

        // Another name is another record, which needs the permission to edit.
        $change(['action' => 'edit', 'name' => 'إجازة حج', 'values' => ['paid' => false]])->assertJsonPath('error', 'not_allowed');

        $card = $change(['action' => 'edit', 'name' => 'اجازة زواج', 'values' => ['name' => 'إجازة عرس']])->json('card');
        $this->assertStringContainsString('إضافة', $card['title']);
        $this->confirm($card['id'])->assertJsonPath('payload.status', 'done');
        $this->assertSame(['إجازة عرس' => 1], DB::table('leave_types')->where('company_id', $this->company->id)->where('name', 'like', '%إجازة%')->pluck('is_payed', 'name')->all());
    }

    public function test_what_was_said_of_an_unfinished_record_is_kept(): void
    {
        $this->grant($this->actor, Permission::ECOMMERCE_COUPON_CREATE());
        $conversation = null;
        $change = function (array $arguments) use (&$conversation): array {
            $turn = $this->dashboard()->postJson('/api/v1/assistant/messages', ['text' => 'كمل '.($arguments['name'] ?? $arguments['values']['title'] ?? ''), 'conversation_id' => $conversation])->assertOk()->json('payload');
            $conversation = $turn['conversation_id'];
            $this->tool($turn['stream_token'], 'change_record', ['type' => 'coupon', ...$arguments])->assertOk()->assertJsonPath('error', 'not_ready');
            $this->finish($turn['stream_token']);

            $asked = DB::table('assistant_messages')->where(['conversation_id' => $conversation, 'role' => 'user'])->orderByDesc('position')->value('turn_id');

            return json_decode(DB::table('assistant_events')->where('turn_id', $asked)->value('arguments'), true);
        };

        // The name beside the values is theirs.
        $this->assertSame(['title' => 'خصم الشتاء'], $change(['action' => 'add', 'name' => 'خصم الشتاء'])['values']);
        $change(['action' => 'edit', 'name' => 'خصم الشتاء', 'values' => ['code' => 'WINTER']]);
        $this->assertEquals(
            ['action' => 'add', 'type' => 'coupon', 'values' => ['title' => 'خصم الشتاء', 'code' => 'WINTER', 'discount_amount' => 5]],
            $change(['action' => 'add', 'values' => ['discount_amount' => 5]]),
        );
        $this->assertEquals(['title' => 'خصم العيد'], $change(['action' => 'add', 'values' => ['title' => 'خصم العيد']])['values']);
    }

    public function test_a_new_name_is_the_one_the_user_wrote(): void
    {
        $tool = app(ChangeRecordTool::class);
        $values = fn (string $said, array $values) => $tool->asWritten(['action' => 'add', 'type' => 'client', 'values' => $values], $said)['values'];

        $this->assertSame(['name' => 'عبدالله الدوسري'], $values('سجل عميل اسمه عبدالله الدوسري جواله 0551212121', ['name' => 'أحمد الدوسري']));
        $this->assertSame(['phone' => '0551212121'], $values('سجل عميل جواله 0551212121', ['name' => 'أحمد', 'phone' => '0551212121']));
        $this->assertSame(['first_name' => 'عبدالله', 'last_name' => 'الدوسري'], $values('ضيف موظف اسمه عبدالله الدوسري', ['first_name' => 'أحمد', 'last_name' => 'الدوسري']));
        $this->assertSame(['name' => 'براذر'], $values('ممكن تضيف براند اسمه براذر؟', ['name' => 'براذرز']));
        $this->assertSame(['name' => 'براذر'], $values('ممكن تضيف براند اسمه براذر؟', ['name' => 'برادر']));
        foreach ([['ضيف كوبون الصيف', 'كوبون الصيف'], ['ضيف عميل نادر سعيد', 'نادر سعيد'], ['ضيف براند أديداس', 'Adidas'], ['ضيف كوبون الصيف', 'خصم الصيف']] as [$said, $name]) {
            $this->assertSame(['name' => $name], $values($said, ['name' => $name]));
        }
    }

    public function test_the_word_for_what_it_is_may_come_before_the_name(): void
    {
        $names = collect([1 => 'خصم الصيف', 2 => 'خصم الشتاء', 3 => 'كوبون العيد', 4 => 'شاشة ذكية', 5 => 'الماس']);
        $pick = function (string $wanted) use ($names) {
            $needs = [];

            return Picker::pick($names, $wanted, 'كوبون', $needs);
        };

        $this->assertSame([1, 1, 3, 4, 5, null, null], array_map($pick, ['كوبون خصم الصيف', 'الكوبون الصيف', 'كوبون العيد', 'الشاشة الذكية', 'الماس', 'عرض خصم الصيف', 'كوبون خصم']));
        $needs = [];
        $this->assertSame([3, 2], array_map(fn (string $wanted) => Picker::pick(collect([1 => 'مدير عام', 2 => 'مهندس موقع', 3 => 'محاسب']), $wanted, 'المسمى', $needs), ['محاسبة', 'مهندسة الموقع']));
    }

    public function test_the_other_one_is_the_one_that_is_left_of_those_in_the_chat(): void
    {
        $this->grant($this->actor, Permission::LEAVE_TYPE_DELETE());
        foreach (['إجازة زواج', 'إجازة حج', 'إجازة وضع'] as $name) {
            DB::table('leave_types')->insert(['id' => (string) Str::uuid(), 'company_id' => $this->company->id, 'name' => $name, 'is_payed' => 1]);
        }
        $conversation = null;
        $delete = function (string $text, string $name) use (&$conversation): ?array {
            $turn = $this->dashboard()->postJson('/api/v1/assistant/messages', ['text' => $text, 'conversation_id' => $conversation])->assertOk()->json('payload');
            $conversation = $turn['conversation_id'];
            $card = $this->tool($turn['stream_token'], 'change_record', ['action' => 'delete', 'type' => 'leave_type', 'name' => $name])->assertOk()->json('card');
            $this->finish($turn['stream_token']);

            return $card;
        };
        $this->confirm($delete('امسح إجازة زواج، أو لا سيب إجازة حج', 'إجازة زواج')['id'])->assertJsonPath('payload.status', 'done');

        // The model gives the name of the one that is gone. A name that the user wrote is not replaced.
        $this->assertNull($delete('وامسح الثاني إجازة سفر', 'إجازة سفر'));
        $this->assertNull($delete('امسح', 'إجازة زواج'));
        $this->assertStringContainsString('إجازة حج', json_encode($delete('وامسح التاني كمان', 'إجازة زواج')['lines'], JSON_UNESCAPED_UNICODE));
    }

    public function test_leave_is_not_requested_for_someone_else_or_without_a_reason(): void
    {
        $this->travelTo('2027-01-03 12:00:00'); // a Sunday
        $this->assignPolicy('سنوية', days: 21);

        config(['assistant.daily_turns_per_user' => 100]);
        foreach (['قدم اجازة لسامي الحربي بكرة', 'اعمل اجازة ل سامي بكرة', 'اجازة سامي بكرة', 'request leave for سامي tomorrow'] as $text) {
            $this->assertSame('أقدم طلب إجازة لصاحب هذا الحساب فقط. الموظف يقدم طلبه من حسابه.', $this->propose($text, 'request_leave', ['start' => 'tuesday'])->json('answer'));
        }
        $this->assertStringContainsString('السبب', $this->propose('عايز إجازة سنوية لمدير الفرع بكرة', 'request_leave', [
            'leave_type' => 'سنوية', 'start' => 'tuesday', 'reason' => 'غير محدد',
        ])->json('answer'));
        $this->assertNotNull($this->propose('عايز إجازة سنوية بكرة عشان فرح سامي', 'request_leave', ['leave_type' => 'سنوية', 'start' => 'tuesday', 'reason' => 'فرح سامي'])->json('card'));
    }

    public function test_a_user_requests_their_own_leave(): void
    {
        $this->travelTo('2027-01-03 12:00:00'); // a Sunday
        $this->assignPolicy('سنوية', days: 21);
        $this->assignPolicy('مرضية', days: 5);

        $this->assertStringContainsString(
            'نوع الإجازة، من: ',
            $this->propose('عايز إجازة من الثلاثاء', 'request_leave', ['start' => 'tuesday'])->json('answer'),
        );

        // Nothing else is missing: the trip is the reason.
        $this->assertMatchesRegularExpression('/^لأكمل الطلب أحتاج:\n- نوع الإجازة، من: [^\n]+$/u', $this->propose('عايز إجازة الثلاثاء عشان سفر', 'request_leave', [
            'leave_type' => 'سفر', 'start' => 'tuesday',
        ])->json('answer'));

        $card = $this->propose('عايز إجازة سنوية 3 أيام من الثلاثاء عشان السفر', 'request_leave', [
            'leave_type' => 'سنوية', 'start' => 'tuesday', 'days' => 3, 'reason' => 'السفر',
        ])->json('card');
        $this->assertSame(
            ['سنوية', 'الثلاثاء 5 يناير 2027', 'الخميس 7 يناير 2027', '3', '21', 'السفر'],
            array_column($card['lines'], 'value'),
        );
        $this->confirm($card['id'])->assertJsonPath('payload.status', 'done');
        $this->assertDatabaseHas('leave_requests', [
            'user_id' => $this->actor->id, 'start_date' => '2027-01-05', 'end_date' => '2027-01-07', 'total_days' => 3, 'reason' => 'السفر',
        ]);

        $this->assertSame('لديك طلب إجازة آخر في نفس الأيام.', $this->propose('إجازة الأربعاء', 'request_leave', [
            'leave_type' => 'سنوية', 'start' => 'wednesday', 'reason' => 'راحة',
        ])->json('answer'));
        $this->assertSame('الرصيد لا يكفي: طلبت 6 يوم والمتاح 5 يوم.', $this->propose('إجازة مرضية', 'request_leave', [
            'leave_type' => 'مرضية', 'start' => '2027-02-01', 'end' => '2027-02-06', 'reason' => 'تعب',
        ])->json('answer'));
    }

    public function test_changes_are_switched_on_one_by_one_and_never_for_a_model_outside(): void
    {
        $this->grant($this->actor, Permission::USER_CREATE());
        $tools = fn () => array_column($this->withHeaders(['X-Assistant-Secret' => 'test-secret'])->getJson('/api/v1/assistant/prompt')->json('tools'), 'name');

        config(['assistant.writes' => ['request_leave']]);
        $this->assertSame(['request_leave'], array_values(array_intersect(['request_leave', 'change_record'], $tools())));
        $this->propose(self::SAID, 'change_record', $this->adding())->assertJsonPath('error', 'not_allowed')->assertJsonMissingPath('card');

        config(['assistant.writes' => ['*'], 'assistant.provider' => 'anthropic']);
        $this->propose(self::SAID, 'change_record', $this->adding())->assertJsonPath('error', 'not_allowed')->assertJsonMissingPath('card');
        $this->assertDatabaseMissing('assistant_actions', ['user_id' => $this->actor->id]);
    }

    public function test_the_chat_keeps_the_card_and_the_model_hears_how_it_ended(): void
    {
        $this->grant($this->actor, Permission::USER_UPDATE());
        $this->grant($this->actor, Permission::SUB_ENTITY_UPDATE());
        $turn = $this->send('وقف سامي')->json('payload');
        $card = $this->tool($turn['stream_token'], 'change_record', $this->editing('سامي', ['status' => 'inactive']))->json('card');
        $this->service($turn['stream_token'])->postJson('/api/v1/assistant/turn/finish', ['status' => 'done', 'text' => 'راجع الكارت']);
        $this->confirm($card['id'])->assertJsonPath('payload.status', 'done');

        $messages = $this->dashboard()->getJson("/api/v1/assistant/conversations/{$turn['conversation_id']}")->json('payload.messages');
        $this->assertSame([null, 'done'], [$messages[0]['card'], $messages[1]['card']['status']]);

        $token = $this->dashboard()->postJson('/api/v1/assistant/messages', ['text' => 'تمام؟', 'conversation_id' => $turn['conversation_id']])->json('payload.stream_token');
        $context = $this->service($token)->getJson('/api/v1/assistant/turn');
        $this->assertStringContainsString('أكد المستخدم الكارت الأخير وتم تنفيذه', $context->json('messages.2.content'));
        $this->assertSame('change_record', $context->json('messages.1.calls.0.name'));
        $this->assertStringNotContainsString($card['id'], $context->content());
        // "It was done" is true after a confirmed card, unless something else is asked for.
        $this->assertSame([null, null], [$context->json('insist'), $context->json('nothing_done')]);
        $this->service($token)->postJson('/api/v1/assistant/turn/finish', ['status' => 'done', 'text' => 'تمام']);
        $token = $this->dashboard()->postJson('/api/v1/assistant/messages', ['text' => 'غير صلاحيات ليلى خليها أدمن'])->json('payload.stream_token');
        $context = $this->service($token)->getJson('/api/v1/assistant/turn');
        $this->assertSame([null, __('assistant.nothing_done', locale: 'ar')], [$context->json('insist'), $context->json('nothing_done')]);
    }

    /** @return array<string, mixed> */
    private function adding(array $values = self::EMPLOYEE): array
    {
        return ['action' => 'add', 'type' => 'employee', 'values' => $values];
    }

    /** @return array<string, mixed> */
    private function editing(string $name, array $values): array
    {
        return ['action' => 'edit', 'type' => 'employee', 'name' => $name, 'values' => $values];
    }

    /** @param  array<string, mixed>  $arguments */
    private function propose(string $said, string $tool, array $arguments): TestResponse
    {
        $token = $this->send($said)->assertOk()->json('payload.stream_token');
        $response = $this->tool($token, $tool, $arguments)->assertOk();
        $this->finish($token);

        return $response;
    }

    private function confirm(string $id): TestResponse
    {
        return $this->dashboard()->postJson("/api/v1/assistant/actions/{$id}/confirm");
    }

    /** @return list<string> */
    private function outcomes(string $tool): array
    {
        return DB::table('assistant_events')->where('tool', $tool)->where('user_id', $this->actor->id)->orderBy('outcome')->pluck('outcome')->all();
    }

    /** @return list<SentMessage> */
    private function mailTo(string $address): array
    {
        return Mail::mailer()->getSymfonyTransport()->messages()
            ->filter(fn (SentMessage $message) => $message->getEnvelope()->getRecipients()[0]->getAddress() === $address)
            ->all();
    }

    private function statusOf(User $user): string
    {
        return (string) DB::table('company_users_companies')->where('global_company_user_id', $user->global_company_user_id)->value('status');
    }

    private function branch(string $name): int
    {
        $id = DB::table('management_hierarchies')->insertGetId(['name' => $name, 'company_id' => $this->company->id, 'type' => 'branch']);
        $this->mainManagement($id);

        return $id;
    }

    private function mainManagement(int $branchId): void
    {
        DB::table('management_hierarchies')->insert([
            'name' => 'إدارة', 'company_id' => $this->company->id, 'type' => 'management', 'parent_id' => $branchId, 'is_main' => 1,
        ]);
    }

    private function assignPolicy(string $name, int $days): void
    {
        $type = (string) Str::uuid();
        $policy = (string) Str::uuid();
        Schema::withoutForeignKeyConstraints(function () use ($name, $days, $type, $policy) {
            DB::table('leave_types')->insert(['id' => $type, 'name' => $name, 'is_deduct_from_balance' => 1, 'requires_attachment' => 0, 'company_id' => $this->company->id]);
            DB::table('leave_policies')->insert([
                'id' => $policy, 'name' => $name, 'leave_type_id' => $type, 'total_days' => $days, 'company_id' => $this->company->id,
                'day_calculation_type' => 'calendar', 'entitlement_type' => 'upfront', 'allow_exceed_balance' => 0,
            ]);
            DB::table('user_leave_policies')->insert([
                'id' => (string) Str::uuid(), 'user_id' => $this->actor->id, 'leave_policy_id' => $policy, 'company_id' => $this->company->id,
            ]);
        });
    }
}

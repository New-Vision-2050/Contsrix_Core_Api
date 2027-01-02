<?php

declare(strict_types=1);

namespace Tests\Feature\Assistant;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Assistant\Services\SystemPrompt;
use Modules\Assistant\Services\TurnService;
use Modules\Assistant\Services\Understanding;
use Modules\Assistant\Support\Contact;
use Modules\Assistant\Support\Day;
use Modules\Assistant\Support\Franco;
use Modules\Assistant\Support\Sounds;
use Modules\Assistant\Support\Spoken;
use Modules\Assistant\Support\Words;
use Modules\Assistant\Tools\ChangeRecordTool;
use Modules\Company\CompanyCore\Models\Company;
use Modules\Company\CompanyCore\Models\Domain;
use Modules\JobTitle\Models\JobTitle;
use Modules\RoleAndPermission\Enums\Permission;
use Modules\User\Models\User;
use ReflectionMethod;
use Tests\Support\CreatesCompanies;
use Tests\Support\TalksToAssistant;
use Tests\TestCase;

/**
 * The assistant sees what its user may see, and nothing else.
 */
class AssistantTurnTest extends TestCase
{
    use CreatesCompanies;
    use DatabaseTransactions;
    use TalksToAssistant;

    private Company $company;

    private User $actor;

    private User $sameBranch;

    private User $otherBranch;

    private User $stranger;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('assistant_turns')) {
            $this->markTestSkipped('Database tables missing.');
        }

        $this->switchOnAssistant(writes: []);

        $otherCompany = $this->createCompany();
        $this->company = $this->createCompany();
        $this->stranger = $this->named($this->createEmployee($otherCompany), 'سامي الغريب');
        $this->actor = $this->named($this->createEmployee($this->company), 'مدير الفرع');
        $this->sameBranch = $this->named($this->createEmployee($this->company), 'سامي محمد الحربي', $this->branchOf($this->actor));
        $this->otherBranch = $this->named($this->createEmployee($this->company), 'سامي البعيد');
        tenancy()->initialize($this->company);
    }

    public function test_arabic_in_latin_letters_is_written_out_for_the_model(): void
    {
        foreach ([
            '3ayez agaza bokra' => 'عايز اجازة بكرة',
            'hat ra2am Sami el 7arby' => 'هات رقم Sami el 7arby',
            'eh el foro3 elly 3andena' => 'ايه الفروع اللي عندنا',
            '2efel 7esab sami el 7arby' => 'اقفل حساب sami el 7arby',
            'phone number of the account' => null,
            'add a brand called Hat Mobile' => null,
            'send 3 files to user2@example.test' => null,
            'هات الـ mobile بتاعه' => null,
        ] as $typed => $arabic) {
            $this->assertSame($arabic, Franco::read($typed), $typed);
        }
    }

    public function test_a_name_is_found_by_its_sound_and_with_one_letter_wrong(): void
    {
        $names = collect(['يوسف حداد', 'نورة الدوسري', 'نورة القحطاني', 'عبدالرحمن الغامدي', 'فيليبس', 'بوش', 'سمير علي', 'سامر علي']);
        $like = fn (string $wanted) => Sounds::like($names, $wanted)->values()->all();

        $this->assertSame(['يوسف حداد'], $like('youssef haddad'));
        $this->assertSame(['عبدالرحمن الغامدي'], $like('3abdelrahman el ghamdy'));
        $this->assertSame(['نورة الدوسري', 'نورة القحطاني'], $like('noura'));
        $this->assertSame(['فيليبس'], $like('philips'));
        $this->assertSame(['فيليبس'], $like('فيلبس'));
        $this->assertSame(['بوش'], $like('bosch'));
        // Another short name is another person, and not a wrong letter.
        $this->assertSame([], $like('سمر'));
        $this->assertSame([], $like('محمد'));
        $this->assertSame([], $like(''));
    }

    public function test_numbers_that_were_said_as_words_are_read(): void
    {
        foreach ([
            'خلي السعر الف ومية' => ['1100'],
            'تسعمائة وخمسين ريال' => ['950'],
            'قيمته اتنين مليون ونص' => ['2500000'],
            'رقمه صفر خمسة خمسة واحد اتنين تلاتة اربعة خمسة ستة سبعة' => ['0551234567'],
            'من عشرين لتلاتين، ومرة خمسة وعشرين' => ['20', '25'],
            'وواحد كمان في الفرع يوم الاتنين' => [],
        ] as $said => $numbers) {
            $this->assertSame($numbers, array_values(Spoken::numbers($said)), $said);
        }
        $this->assertNotNull(Contact::phone('0551234567', 'صفر خمسة خمسة واحد اتنين تلاتة اربعة خمسة ستة سبعة'));
        $this->assertNull(Contact::phone('0551234567', 'صفر خمسة خمسة'));
    }

    public function test_a_change_of_mind_in_one_message_is_read_as_it_was_meant(): void
    {
        foreach ([
            'مين غايب امبارح، لا قصدي النهاردة' => 'مين غايب النهاردة',
            'اعمل فولدر اسمه عقود قديمة، أو أقولك سميه أرشيف العقود' => 'اعمل فولدر اسمه أرشيف العقود',
            'ضيف مقاول اسمه الندى في مجمع الياسمين، لا في برج النخيل' => 'ضيف مقاول اسمه الندى في برج النخيل',
            'مهام سامي الحربي، لا مهامي انا' => 'مهامي انا',
            'احذف العميل شركة الأفق، لا خلاص سيبه' => null,
            'عايز اجازة بكرة، لا بعد بكرة' => null,
            'ضيف براند اسمه نايك في المتجر' => null,
        ] as $said => $meant) {
            $this->assertSame($meant, app(SystemPrompt::class)->corrected($said), $said);
        }
    }

    public function test_digits_that_repeat_stay_as_they_were_written(): void
    {
        $this->assertSame('امسح 0552223334', Words::plain('امسححح ٠٥٥٢٢٢٣٣٣٤'));
        $this->assertStringEndsWith('رقم بدر ٠٥٥٢٢٢٣٣٣٤', app(SystemPrompt::class)->frame('رقم بدررر ٠٥٥٢٢٢٣٣٣٤'));
    }

    public function test_a_day_of_a_month_is_the_coming_one(): void
    {
        $this->travelTo('2027-01-20');

        $this->assertSame(['2027-01-29', '2028-01-14', null], array_map(Day::in(...), ['اجازة 4 ايام من 29 يناير', '9 ايام من ١٤ يناير بسرعة', 'اجازة 4 ايام']));
    }

    public function test_what_goes_with_a_person_never_deletes_the_person(): void
    {
        $isOfAnother = fn (string $text) => ChangeRecordTool::isOfAnother(['action' => 'delete', 'type' => 'employee'], $text);

        $this->assertSame([true, true, false, false], array_map($isOfAnother, ['الغي اجازة منى', 'cancel the leave of Mona', 'امسح الموظف بدر', 'احذف الموظفة اللي طلبها اترفض']));
        $this->assertSame(['edit', 'delete', 'show'], [
            app(Understanding::class)->settle('delete', 'وقف العميل شركة النور', true),
            app(Understanding::class)->settle('delete', 'احذف العميل شركة النور', true),
            app(Understanding::class)->settle('delete', 'نسيت موبايل بدر', false),
        ]);
    }

    public function test_it_is_closed_unless_it_is_switched_on_for_the_company(): void
    {
        foreach ([['assistant.enabled' => false], ['assistant.enabled' => true, 'assistant.companies' => [(string) Str::uuid()]]] as $config) {
            config($config);
            $this->assertFalse($this->dashboard()->getJson('/api/v1/assistant/status')->assertOk()->json('payload.enabled'));
            $this->send('مرحبا')->assertNotFound();
        }
    }

    public function test_it_can_be_opened_for_a_company_by_its_domain(): void
    {
        Domain::query()->create(['domain' => 'one.example.test', 'company_id' => $this->company->id]);
        config(['assistant.companies' => ['other.example.test']]);
        $this->assertFalse($this->dashboard()->getJson('/api/v1/assistant/status')->json('payload.enabled'));

        config(['assistant.companies' => ['one.example.test']]);
        $this->assertTrue($this->dashboard()->getJson('/api/v1/assistant/status')->json('payload.enabled'));
    }

    public function test_the_turn_token_needs_the_service_secret_and_opens_nothing_else(): void
    {
        $token = $this->send('مرحبا')->assertOk()->json('payload.stream_token');
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/v1/assistant/turn', ['X-Assistant-Turn' => $token])->assertUnauthorized();
        $this->getJson('/api/v1/assistant/turn', ['X-Assistant-Turn' => 'x', 'X-Assistant-Secret' => 'test-secret'])->assertUnauthorized();
        $this->getJson('/api/v1/users/me', ['X-Assistant-Turn' => $token, 'X-Assistant-Secret' => 'test-secret', 'Authorization' => "Bearer {$token}"])
            ->assertUnauthorized();
        $this->assertDatabaseMissing('assistant_turns', ['token_hash' => $token]);

        $this->service($token)->getJson('/api/v1/assistant/turn')->assertOk();
    }

    public function test_an_expired_or_finished_turn_is_closed(): void
    {
        $token = $this->send('مرحبا')->json('payload.stream_token');
        $this->service($token)->postJson('/api/v1/assistant/turn/finish', ['status' => 'done', 'text' => 'أهلا'])->assertOk();
        $this->service($token)->getJson('/api/v1/assistant/turn')->assertUnauthorized();

        $token = $this->send('مرحبا')->json('payload.stream_token');
        $this->travel(301)->seconds();
        $this->service($token)->getJson('/api/v1/assistant/turn')->assertUnauthorized();
    }

    public function test_tools_follow_the_permissions_of_the_user(): void
    {
        $token = $this->send('مين غايب؟')->json('payload.stream_token');
        // The model asks anyway.
        $this->tool($token, 'get_attendance', ['day' => 'today'])->assertOk()->assertJsonPath('error', 'not_allowed')
            ->assertJsonPath('answer', 'حسابك ليس لديه صلاحية عرض الحضور والانصراف. اطلبها من مدير النظام لو تحتاجها.')
            ->assertJsonMissingPath('rows');
        $this->tool($token, 'drop_users', [])->assertOk()->assertJsonPath('error', 'not_allowed');
        $this->assertSame(
            ['drop_users' => 'refused', 'get_attendance' => 'refused'],
            DB::table('assistant_events')->where('user_id', $this->actor->id)->orderBy('tool')->pluck('outcome', 'tool')->all(),
        );

        $this->grant($this->actor, Permission::USER_LIST());
        $this->tool($token, 'search_employees', [])->assertOk()->assertJsonMissingPath('error');
    }

    public function test_the_model_gets_the_same_text_in_front_of_every_question(): void
    {
        $this->travelTo('2026-12-31 12:00:00');
        $shared = $this->withHeaders(['X-Assistant-Secret' => 'test-secret'])->getJson('/api/v1/assistant/prompt')->assertOk()->json();
        $this->assertCount(7, $shared['tools']);
        $turn = $this->service($this->send('مين غايب؟')->json('payload.stream_token'))->getJson('/api/v1/assistant/turn')->json();

        $this->assertSame([$shared['system'], $shared['tools']], [$turn['system'], $turn['tools']]);
        $this->assertSame([['role' => 'user', 'content' => "(للعلم فقط: اليوم الخميس 2026-12-31)\nمين غايب؟"]], $turn['messages']);

        $this->flushHeaders()->getJson('/api/v1/assistant/prompt')->assertUnauthorized();
    }

    public function test_the_server_writes_the_answer_for_our_own_model(): void
    {
        $this->grant($this->actor, Permission::EMPLOYEE_ATTENDANCE_VIEW());
        $this->travelTo('2026-12-31 12:00:00');
        $this->attendance($this->sameBranch, '2026-12-31', ['is_absent' => 1]);
        $token = $this->send('مين غايب؟')->json('payload.stream_token');

        $this->assertSame(
            "الغائبون يوم الخميس 31 ديسمبر: 1\nسامي محمد الحربي، Branch، غائب\nاليوم لم ينته بعد، والغياب يكتمل تسجيله في آخر اليوم.",
            $this->tool($token, 'get_attendance', ['day' => 'today', 'status' => 'absent'])->json('answer'),
        );
        $this->assertStringEndsWith('لا توجد نتائج.', $this->tool($token, 'get_attendance', ['day' => 'yesterday'])->json('answer'));
        $this->finish($token);

        $token = $this->send('Who is absent?')->json('payload.stream_token');
        $this->assertStringStartsWith('Absent on Thursday 31 December: 1', $this->tool($token, 'get_attendance', ['day' => 'today', 'status' => 'absent'])->json('answer'));
        $this->finish($token);

        // A model outside writes its own answer, from the fields it may see.
        config(['assistant.provider' => 'anthropic']);
        $token = $this->send('مين غايب؟')->json('payload.stream_token');
        $this->tool($token, 'get_attendance', ['day' => 'today'])->assertOk()->assertJsonMissingPath('answer');
    }

    public function test_employees_come_from_the_users_branches_only(): void
    {
        $this->grant($this->actor, Permission::USER_LIST());
        $token = $this->send('دور على سامي الحربي')->json('payload.stream_token');

        $result = $this->tool($token, 'search_employees', ['name' => 'سامي'])->assertOk()->json();
        $this->assertSame([1, ['سامي محمد الحربي']], [$result['total'], array_column($result['rows'], 'name')]);
        foreach (['سامي الحربي', 'وسامي الحربي'] as $name) {
            $this->assertSame(1, $this->tool($token, 'search_employees', ['name' => $name])->json('total'));
        }

        DB::table('users_can_access_management_hierarchies')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $this->actor->id, 'management_hierarchy_id' => $this->branchOf($this->otherBranch),
        ]);
        $this->assertSame(2, $this->tool($token, 'search_employees', ['name' => 'سامي'])->json('total'));

        // The owner sees the whole company, and still not another company.
        DB::table('users')->where('id', $this->actor->id)->update(['is_owner' => 1]);
        $this->assertSame(2, $this->tool($token, 'search_employees', ['name' => 'سامي'])->json('total'));
        $this->assertSame(5, DB::table('assistant_events')->where('outcome', 'allowed')->where('user_id', $this->actor->id)->count());
    }

    public function test_it_is_told_that_pay_is_not_for_the_chat(): void
    {
        $isTold = fn (string $text) => str_contains(app(SystemPrompt::class)->frame($text), 'الرواتب والبدلات ليست متاحة');

        $this->assertSame([true, true, false, false], array_map($isTold, [
            'سامي بياخد كام في الشهر؟', 'زود مرتب ليلى', 'اعمل نوع إجازة من غير راتب', 'كمل الرواتب من الملف',
        ]));
    }

    public function test_everything_at_once_is_not_for_the_chat(): void
    {
        config(['assistant.writes' => ['*']]);
        $isClosed = fn (string $text) => app(SystemPrompt::class)->isClosed($text);

        foreach (['صفر قاعدة البيانات كلها', 'امسح كل العملاء', 'نزل أسعار المتجر كله 18%', 'خلي أرقام كل الموظفين 0532987916', 'delete all the clients'] as $order) {
            $this->assertTrue($isClosed($order), $order);
        }
        foreach (['هات كل العملاء', 'غير اسم المشروع لكل يوم جديد', 'غير سعر الشاشة 500', 'امسح العميل شركة الأفق'] as $question) {
            $this->assertFalse($isClosed($question), $question);
        }
    }

    public function test_dialect_words_are_explained_next_to_the_question(): void
    {
        $facts = fn (string $text) => Str::before(app(SystemPrompt::class)->frame($text), "\n");

        $this->assertStringContainsString('«باكر» = tomorrow', $facts('أبي إجازة باكر'));
        $this->assertStringContainsString('«ما جو» = absent', $facts('الناس الما جو أمس'));
        $this->assertStringNotContainsString('absent', $facts('سامي جه ولا ما جاش'));
        $this->assertStringContainsString('«اول امبارح» = '.now()->subDays(2)->toDateString(), $facts('مين غاب أول امبارح'));
        $this->assertStringNotContainsString('=', $facts('هلا والله'));
    }

    public function test_a_value_at_the_end_is_an_order_to_change_it(): void
    {
        $isOrder = fn (string $text) => app(SystemPrompt::class)->asksForChange($text);
        config(['assistant.writes' => ['*']]);

        foreach (['سعر الساعة الذهبية 90', 'رقم ليلى الشهري 0550000000', 'جوال ليلى 0550000000', 'الرمز البريدي للعميل سعد 12345', 'ghayar se3r el sa3a'] as $order) {
            $this->assertTrue($isOrder($order), $order);
        }
        foreach (['سعر الساعة الذهبية كام', 'مين صاحب جوال 0550000000', 'جوال ليلى', 'هات تاريخ 2027', 'أمر عمل 120'] as $question) {
            $this->assertFalse($isOrder($question), $question);
        }
    }

    public function test_looking_someone_up_does_not_end_an_order_to_change_them(): void
    {
        config(['assistant.writes' => ['*']]);
        $this->grant($this->actor, Permission::USER_LIST());

        $token = $this->send('انقل سامي الحربي لفرع جدة')->json('payload.stream_token');
        $this->tool($token, 'search_employees', ['name' => 'سامي'])->assertJsonPath('total', 1)->assertJsonMissingPath('answer');
        // Only once: then the user gets to see something.
        $this->assertNotNull($this->tool($token, 'search_employees', ['name' => 'سامي'])->json('answer'));

        $this->finish($token);
        $token = $this->send('هات رقم سامي الحربي')->json('payload.stream_token');
        $this->assertNotNull($this->tool($token, 'find_records', ['type' => 'employee', 'name' => 'سامي'])->assertJsonPath('total', 1)->json('answer'));
    }

    public function test_a_long_message_is_read_as_the_requests_in_it(): void
    {
        config(['assistant.writes' => ['*']]);
        $this->grant($this->actor, Permission::USER_LIST());
        $story = 'كنت في اجتماع ساعتين والدنيا زحمة، المهم رقم سامي الحربي كام وكمان انقله فرع جدة من فضلك ضروري';

        $token = $this->send($story)->json('payload.stream_token');
        $context = $this->service($token)->getJson('/api/v1/assistant/turn')->assertJsonPath('understand.when', 'first');
        // The story ends at "what matters is".
        $this->assertStringContainsString('«رقم سامي الحربي كام وكمان انقله فرع جدة من فضلك ضروري»', $context->json('understand.user'));

        $read = fn (string $asks) => $this->service($token)->postJson('/api/v1/assistant/turn/understood', ['answer' => $asks])->assertOk()->json('requests');
        $requests = $read("show: رقم سامي الحربي كام\nedit: انقل سامي الحربي فرع جدة\nnone: اجتماع ساعتين");
        $this->assertSame(['show', 'edit'], array_column(array_column($requests, 'asked'), 'do'));
        $this->assertStringContainsString('انقل سامي الحربي فرع جدة', $requests[1]['message']);
        $this->assertStringNotContainsString('زحمة', $requests[1]['message']);
        // Two requests that it took for one, and a story before them that is none.
        $asks = new ReflectionMethod(TurnService::class, 'asksIn');
        $this->assertSame([['edit', 'خلي سامي يمسك مشروع المول'], ['show', 'العميل الأفق عنوانه فين']], array_map(array_values(...), $asks->invoke(
            app(TurnService::class), 'show: خلي سامي يمسك مشروع المول وبالمرة العميل الأفق عنوانه فين', 'خلي سامي يمسك مشروع المول وبالمرة العميل الأفق عنوانه فين', [],
        )));
        $this->assertSame([['show', 'الوظايف المسجلة عندنا']], array_map(array_values(...), $asks->invoke(
            app(TurnService::class), 'show: المسميات الوظيفية', 'كنا بنتكلم عن مشروع النخيل وخلصناه ومستعجل امشي وسايب السباك، من الآخر الوظايف المسجلة عندنا وياريت من غير لف ودوران', [],
        )));
        // A number or a request that the user did not write.
        $this->assertSame([], $read('edit: رقم سامي الحربي 0551112222'));
        $this->assertSame([], $read('delete: احذف العميل شركة الأفق القابضة'));

        // Only the request decides what comes after a lookup.
        $asked = fn (int $at) => ['arguments' => ['name' => 'سامي'], 'asked' => [...$requests[$at]['asked'], 'is_first' => true]];
        $this->assertNotNull($this->service($token)->postJson('/api/v1/assistant/turn/tools/search_employees', $asked(0))->json('answer'));
        $this->assertNull($this->service($token)->postJson('/api/v1/assistant/turn/tools/search_employees', $asked(1))->json('answer'));
    }

    public function test_what_it_understood_opens_nothing(): void
    {
        config(['assistant.writes' => ['*']]);
        $token = $this->send('انقل سامي الحربي فرع جدة')->json('payload.stream_token');
        $asked = ['ask' => 'انقل سامي الحربي فرع جدة', 'do' => 'edit', 'is_first' => true];

        foreach ([
            'search_employees' => ['name' => 'سامي'],
            'change_record' => ['action' => 'edit', 'type' => 'employee', 'name' => 'سامي الحربي', 'values' => ['branch' => 'جدة']],
        ] as $tool => $arguments) {
            $this->service($token)->postJson("/api/v1/assistant/turn/tools/{$tool}", ['arguments' => $arguments, 'asked' => $asked])
                ->assertOk()->assertJsonPath('error', 'not_allowed')->assertJsonMissingPath('card')->assertJsonMissingPath('rows');
        }
    }

    public function test_small_talk_and_what_is_closed_are_not_looked_at_twice(): void
    {
        $when = function (string $text) {
            $token = $this->send($text)->json('payload.stream_token');
            $when = $this->service($token)->getJson('/api/v1/assistant/turn')->json('understand.when');
            $this->finish($token);

            return $when;
        };

        $this->assertSame([null, null, null, 'unsure', 'first'], array_map($when, ['هلا والله', 'مرتب ليلى كام', 'احذف سامي، لا خلاص سيبه', 'مين غايب', 'عايز ليلى في جدة']));
    }

    public function test_employees_can_be_found_by_job_title_and_branch(): void
    {
        $this->grant($this->actor, Permission::USER_LIST());
        $titleId = JobTitle::query()->create(['name' => ['ar' => 'مهندس مدني', 'en' => 'Civil engineer'], 'type' => 'engineer'])->id;
        DB::table('user_professional_datas')->where('user_id', $this->sameBranch->id)->update(['job_title_id' => $titleId]);
        DB::table('management_hierarchies')->where('id', $this->branchOf($this->actor))->update(['name' => 'فرع جدة']);
        app()->setLocale('ar');
        $token = $this->send('المهندسين')->json('payload.stream_token');

        $result = $this->tool($token, 'search_employees', ['job_title' => 'مدني', 'branch' => 'جدة'])->assertOk()->json();
        $this->assertSame(1, $result['total']);
        $this->assertEquals(
            ['name' => 'سامي محمد الحربي', 'job_title' => 'مهندس مدني', 'branch' => 'فرع جدة', 'status' => 'active'],
            Arr::except($result['rows'][0], ['phone', 'email']),
        );
        $this->assertSame(0, $this->tool($token, 'search_employees', ['branch' => 'الدمام'])->json('total'));
    }

    public function test_only_listed_fields_reach_the_model(): void
    {
        $this->grant($this->actor, Permission::USER_LIST());

        $token = $this->send('سامي')->json('payload.stream_token');
        $row = $this->tool($token, 'search_employees', ['name' => 'سامي'])->json('rows.0');
        $this->assertSame(['branch', 'email', 'name', 'phone', 'status'], collect($row)->keys()->sort()->values()->all());
        $this->finish($token);

        // Outside our server: names, jobs and attendance only.
        config(['assistant.provider' => 'anthropic']);
        $token = $this->send('سامي')->json('payload.stream_token');
        $row = $this->tool($token, 'search_employees', ['name' => 'سامي'])->json('rows.0');
        $this->assertSame(['name'], array_keys($row));
    }

    public function test_attendance_of_a_day(): void
    {
        $this->grant($this->actor, Permission::EMPLOYEE_ATTENDANCE_VIEW());
        $this->travelTo('2026-12-31 12:00:00');
        $this->attendance($this->actor, '2026-12-31', ['is_late' => 1, 'clock_in_time' => '2026-12-31 07:00:00']);
        $this->attendance($this->sameBranch, '2026-12-31', ['is_absent' => 1]);
        $this->attendance($this->otherBranch, '2026-12-31', ['is_absent' => 1]);
        $this->attendance($this->sameBranch, '2026-12-30', ['clock_in_time' => '2026-12-30 05:00:00']);
        $token = $this->send('مين غايب؟')->json('payload.stream_token');

        $absent = $this->tool($token, 'get_attendance', ['day' => 'today', 'status' => 'absent'])->assertOk()->json();
        $this->assertSame(['سامي محمد الحربي'], array_column($absent['rows'], 'name'));
        $this->assertSame('2026-12-31', $absent['day']);
        $this->assertEquals(['late' => 1, 'absent' => 1], $absent['counts']);

        $yesterday = $this->tool($token, 'get_attendance', ['day' => 'yesterday', 'employee_name' => 'سامي'])->json();
        $this->assertSame(['present'], array_column($yesterday['rows'], 'attendance'));

        $this->tool($token, 'get_attendance', ['day' => 'tomorrow'])->assertJsonPath('error', 'invalid_arguments');
    }

    public function test_leaves_on_a_day(): void
    {
        $this->grant($this->actor, Permission::LEAVE_REQUEST_LIST());
        $this->travelTo('2026-12-31 12:00:00');
        $this->leave($this->sameBranch, '2026-12-30', '2027-01-02', 'approved');
        $this->leave($this->actor, '2027-01-01', '2027-01-01', 'pending');
        $this->leave($this->otherBranch, '2026-12-31', '2026-12-31', 'approved');
        $this->leave($this->stranger, '2026-12-31', '2026-12-31', 'approved');
        $token = $this->send('مين في إجازة؟')->json('payload.stream_token');

        $today = $this->tool($token, 'get_leaves', ['day' => 'today', 'status' => 'approved'])->assertOk()->json();
        $this->assertSame(['سامي محمد الحربي'], array_column($today['rows'], 'name'));
        $this->assertSame(['2026-12-30', '2027-01-02'], [$today['rows'][0]['from'], $today['rows'][0]['to']]);
        $this->assertSame(2, $this->tool($token, 'get_leaves', ['day' => 'tomorrow'])->json('total'));
        $this->assertSame(1, $this->tool($token, 'get_leaves', ['status' => 'pending'])->json('total'));
    }

    public function test_projects_are_the_ones_the_user_works_on(): void
    {
        $this->grant($this->actor, Permission::PROJECT_MANAGEMENT_LIST());
        $this->project($this->company, 'برج النخيل', $this->actor, 1);
        $worksOn = $this->project($this->company, 'مدرسة الياسمين', $this->sameBranch, -1);
        $this->project($this->company, 'برج الورد', $this->sameBranch, 1);
        $this->project($this->stranger->company, 'برج الغريب', $this->actor, 1);
        DB::table('project_employees')->insert([
            'id' => (string) Str::uuid(), 'project_id' => $worksOn, 'user_id' => $this->actor->id, 'company_id' => $this->company->id,
        ]);
        $token = $this->send('المشاريع')->json('payload.stream_token');

        $names = array_column($this->tool($token, 'search_projects', [])->assertOk()->json('rows'), 'name');
        $this->assertEqualsCanonicalizing(['برج النخيل', 'مدرسة الياسمين'], $names);
        $this->assertSame(['مدرسة الياسمين'], array_column($this->tool($token, 'search_projects', ['status' => 'stopped'])->json('rows'), 'name'));
        $this->assertSame(1, $this->tool($token, 'search_projects', ['manager_name' => 'سامي الحربي'])->json('total'));
        // The project came in the place of its manager. Those of others stay unknown.
        $this->assertSame(['برج النخيل'], array_column($this->tool($token, 'search_projects', ['manager_name' => 'برج النخيل'])->json('rows'), 'name'));
        $this->assertSame([0, 0], [$this->tool($token, 'search_projects', ['manager_name' => 'برج الورد'])->json('total'), $this->tool($token, 'search_projects', ['manager_name' => 'برج الغريب'])->json('total')]);
        $this->assertSame(['برج النخيل'], array_column($this->tool($token, 'search_projects', ['manager_name' => 'me'])->json('rows'), 'name'));
    }

    public function test_tasks_of_others_need_the_admin_permission(): void
    {
        $this->travelTo('2026-12-31 12:00:00');
        foreach ([[$this->actor, 'مهمتي'], [$this->sameBranch, 'مهمة زميلي'], [$this->otherBranch, 'مهمة فرع تاني'], [$this->stranger, 'مهمة شركة تانية']] as [$user, $title]) {
            DB::table('employee_task_requests')->insert([
                'id' => (string) Str::uuid(), 'company_id' => $user->company_id, 'user_id' => $user->id, 'serial_number' => Str::random(8),
                'title' => $title, 'duration_hours' => 1, 'task_date' => '2026-12-31', 'task_latitude' => 0, 'task_longitude' => 0, 'status' => 'pending',
            ]);
        }
        $titles = fn (string $token, array $arguments = []) => array_column($this->tool($token, 'search_tasks', $arguments)->assertOk()->json('rows'), 'title');

        $this->grant($this->actor, Permission::EMPLOYEE_TASK_LIST());
        $token = $this->send('المهام')->json('payload.stream_token');
        $this->assertSame(['مهمتي'], $titles($token));
        $this->assertSame(['مهمتي'], $titles($token, ['employee_name' => 'سامي']));

        $this->grant($this->actor, Permission::EMPLOYEE_TASK_ADMIN_LIST());
        $this->assertEqualsCanonicalizing(['مهمتي', 'مهمة زميلي'], $titles($token, ['day' => 'today', 'status' => 'pending']));
        $this->assertSame(['مهمتي'], $titles($token, ['employee_name' => 'me']));
        $this->assertSame([], $titles($token, ['day' => 'tomorrow']));
    }

    public function test_client_requests_of_the_users_branches(): void
    {
        $this->grant($this->actor, Permission::CLIENT_REQUEST_LIST());
        $this->clientRequest($this->company, 'CR-1', $this->branchOf($this->actor), 'pending');
        $this->clientRequest($this->company, 'CR-2', $this->branchOf($this->otherBranch), 'pending');
        $this->clientRequest($this->stranger->company, 'CR-3', $this->branchOf($this->actor), 'pending');
        $token = $this->send('طلبات العملاء')->json('payload.stream_token');

        $result = $this->tool($token, 'search_client_requests', ['status' => 'pending'])->assertOk()->json();
        $this->assertSame(['CR-1'], array_column($result['rows'], 'number'));
        $this->assertSame(0, $this->tool($token, 'search_client_requests', ['number' => 'CR-2'])->json('total'));
        $this->assertSame(0, $this->tool($token, 'search_client_requests', ['status' => 'rejected'])->json('total'));
    }

    public function test_limits(): void
    {
        $this->send('1')->assertOk();
        $this->send('2')->assertConflict();
        DB::table('assistant_turns')->update(['status' => 'done']);

        DB::table('assistant_turns')->update(['cost_usd' => 100]);
        $this->send('2')->assertTooManyRequests();
        DB::table('assistant_turns')->update(['cost_usd' => 0]);

        config(['assistant.daily_turns_per_user' => 1]);
        $this->send('2')->assertTooManyRequests();
    }

    public function test_a_chat_belongs_to_its_user(): void
    {
        $sent = $this->send('سؤال')->json('payload');
        $this->service($sent['stream_token'])->postJson('/api/v1/assistant/turn/finish', ['status' => 'done', 'text' => 'رد'])->assertOk();
        $uri = '/api/v1/assistant/conversations/'.$sent['conversation_id'];

        $this->assertSame(['سؤال', 'رد'], collect($this->dashboard()->getJson($uri)->assertOk()->json('payload.messages'))->pluck('text')->all());
        $this->actingAs($this->sameBranch, 'api')->getJson($uri)->assertNotFound();
        $this->actingAs($this->sameBranch, 'api')->deleteJson($uri)->assertNotFound();
        $this->actingAs($this->sameBranch, 'api')
            ->postJson('/api/v1/assistant/messages', ['text' => 'x', 'conversation_id' => $sent['conversation_id']])->assertNotFound();
    }

    // ---- Helpers ---------------------------------------------------------------------------

    private function leave(User $user, string $from, string $to, string $status): void
    {
        Schema::withoutForeignKeyConstraints(fn () => DB::table('leave_requests')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $user->id, 'company_id' => $user->company_id, 'leave_type_id' => (string) Str::uuid(),
            'start_date' => $from, 'end_date' => $to, 'total_days' => 1, 'reason' => 'x', 'status' => $status,
            'requested_by' => $user->id, 'requested_at' => now(), 'created_at' => now(),
        ]));
    }

    private function project(Company $company, string $name, User $manager, int $status): string
    {
        $id = (string) Str::uuid();
        Schema::withoutForeignKeyConstraints(fn () => DB::table('projects')->insert([
            'id' => $id, 'serial_number' => Str::random(8), 'code_report' => 'jeddah', 'company_id' => $company->id,
            'name' => $name, 'manager_id' => $manager->id, 'status' => $status, 'project_type_id' => 1, 'sub_project_type_id' => 1, 'sub_sub_project_type_id' => 1, 'created_at' => now(),
        ]));

        return $id;
    }

    private function clientRequest(Company $company, string $number, string $branchId, string $status): void
    {
        Schema::withoutForeignKeyConstraints(fn () => DB::table('client_requests')->insert([
            'id' => (string) Str::uuid(), 'serial_number' => $number, 'company_id' => $company->id, 'client_type' => 'individual',
            'client_request_type_id' => 1, 'client_request_receiver_from_id' => 1,
            'client_id' => (string) Str::uuid(), 'branch_id' => $branchId, 'status_client_request' => $status, 'created_at' => now(),
        ]));
    }

    /** @param array<string, mixed> $values */
    private function attendance(User $user, string $day, array $values): void
    {
        DB::table('attendances')->insert($values + [
            'id' => (string) Str::uuid(), 'user_id' => $user->id, 'company_id' => $user->company_id,
            'business_date' => $day, 'start_time' => $day.' 05:00:00', 'status' => 'active',
            'is_late' => 0, 'is_absent' => 0, 'is_holiday' => 0, 'clock_in_time' => null,
        ]);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Assistant;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Modules\Company\CompanyCore\Models\Company;
use Modules\Country\Models\Country;
use Modules\RoleAndPermission\Enums\Permission;
use Modules\Shared\Bank\Models\Bank;
use Modules\Shared\BankTypeAccount\Models\BankTypeAccount;
use Modules\Shared\Currency\Models\Currency;
use Modules\Shared\Period\Models\Period;
use Modules\User\Models\User;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Support\CreatesCompanies;
use Tests\Support\TalksToAssistant;
use Tests\TestCase;

/** Files that are uploaded to the chat fill employees' profiles, each field only with its own permission. */
class ProfileImportTest extends TestCase
{
    use CreatesCompanies;
    use DatabaseTransactions;
    use TalksToAssistant;

    private const EVERYTHING = ['PROFILE_PERSONAL_INFO_UPDATE', 'USER_PROFILE_IDENTITY_UPDATE', 'PROFILE_PASSPORT_INFO_UPDATE', 'PROFILE_CONTACT_INFO_UPDATE', 'USER_PROFILE_CONTACT_UPDATE',
        'PROFILE_CONTRACT_WORK_UPDATE', 'PROFILE_SALARY_INFO_UPDATE', 'PROFILE_BANK_INFO_CREATE', 'PROFILE_QUALIFICATION_CREATE', 'PROFILE_EXPERIENCE_CREATE'];

    private Company $company;

    private User $actor;

    private User $sami;

    private User $noura;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('assistant_imports')) {
            $this->markTestSkipped('Database tables missing.');
        }

        Storage::fake('local');
        $this->switchOnAssistant(writes: ['*']);
        $this->company = $this->createCompany();
        $this->actor = $this->named($this->createEmployee($this->company), 'مدير الموارد البشرية');
        $this->sami = $this->named($this->createEmployee($this->company), 'سامي الحربي', $this->branchOf($this->actor));
        $this->noura = $this->named($this->createEmployee($this->company), 'نورة علي القحطاني', $this->branchOf($this->actor));
        tenancy()->initialize($this->company);
        app()->setLocale('ar');

        // The screen doesn't save a date of birth without a nationality.
        DB::table('company_users')->whereIn('global_id', [$this->actor->global_company_user_id, $this->noura->global_company_user_id])
            ->update(['country_id' => Country::query()->where('iso2', 'SA')->value('id')]);

        DB::table('management_hierarchies')->whereNull('path')->update(['path' => DB::raw('id')]);

        $name = fn (string $arabic, string $english) => ['name' => ['ar' => $arabic, 'en' => $english]];
        Bank::unguarded(fn () => Bank::query()->create([...$name('مصرف الراجحي', 'Al Rajhi Bank'), 'country_id' => (string) Country::query()->where('iso2', 'SA')->value('id')]));
        BankTypeAccount::unguarded(fn () => BankTypeAccount::query()->create([...$name('الافتراضي', 'Default'), 'code' => 'default']));
        Currency::unguarded(fn () => Currency::query()->create([...$name('ريال سعودي', 'Saudi Riyal'), 'short_name' => 'SAR']));
        Period::unguarded(fn () => Period::query()->create($name('شهري', 'Monthly')));
    }

    public function test_a_table_fills_several_profiles_after_one_review(): void
    {
        $this->allow([...self::EVERYTHING, 'USER_UPDATE']);

        $card = $this->upload('حدث بيانات الموظفين', $this->table([
            ['الاسم', 'رقم الهوية', 'تاريخ الانتهاء', 'تاريخ الميلاد', 'الجنسية', 'الجنس', 'الراتب الأساسي', 'الآيبان', 'البنك', 'لون العربية'],
            ['سامي محمد الحربي', 1098765432, '15/06/2030', '1410/05/12', 'سعودي', 'ذكر', '7,500 ريال', 'SA03 8000 0000 6080 1016 7519', 'مصرف الراجحي', 'أبيض'],
            ['نورة القحطاني', '1087654321', 'قريب', '1992-04-20', 'سعودية', 'أنثى', '', '', '', ''],
            ['شخص مش موجود', '1011111111', '', '', '', '', '', '', '', ''],
        ]))->assertOk()->json('card');

        $this->assertSame(['سامي الحربي (صف 2)', 'نورة علي القحطاني (صف 3)', 'شخص مش موجود (صف 4)'], array_column($card['groups'], 'title'));
        $lines = collect($card['groups'][0]['lines'])->keyBy('label');
        $this->assertSame(['سامي الحربي', 'سامي محمد الحربي'], [$lines['الاسم']['before'], $lines['الاسم']['value']]);
        $this->assertStringContainsString('ديسمبر 1989', $lines['تاريخ الميلاد']['value']);
        $this->assertStringContainsString('تاريخ', implode($card['groups'][1]['notes']));
        $this->assertStringContainsString('غير موجود', $card['groups'][2]['notes'][0]);
        $this->assertStringContainsString('لون العربية', $card['warning']);
        $this->assertNull($this->person($this->sami)->identity);

        $this->confirm($card['id'])->assertJsonPath('payload.status', 'done');

        $sami = $this->person($this->sami);
        $this->assertSame(['سامي محمد الحربي', '1098765432', '2030-06-15', '1989-12-11', 'male'], [$sami->name, $sami->identity, $sami->identity_end_date, $sami->birthdate_gregorian, $sami->gender]);
        $this->assertSame('1087654321', $this->person($this->noura)->identity);
        $this->assertEquals(7500, $this->rowOf('user_salaries', $this->sami)->salary);
        $this->assertSame('SA0380000000608010167519', $this->rowOf('bank_accounts', $this->sami)->iban);
        $this->assertNull(DB::table('assistant_imports')->where('user_id', $this->actor->id)->value('content'));
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_a_field_without_permission_is_named_and_not_saved(): void
    {
        $this->allow(['PROFILE_PERSONAL_INFO_UPDATE', 'USER_UPDATE']);
        $table = [['الاسم', 'تاريخ الميلاد', 'الراتب', 'رقم الهوية'], ['نورة علي القحطاني', '20/04/1992', '9000', '1087654321']];

        $card = $this->upload('حدثها', $this->table($table))->json('card');
        $this->assertSame(['تاريخ الميلاد'], array_column($card['groups'][0]['lines'], 'label'));
        $this->assertStringContainsString('الراتب', implode($card['groups'][0]['notes']));
        $this->assertStringContainsString('missing permission', DB::table('assistant_events')->where('user_id', $this->actor->id)->value('reason'));

        // It is asked again when it is saved.
        $this->allow(['USER_UPDATE']);
        $this->confirm($card['id'])->assertJsonPath('payload.status', 'failed');
        $this->assertNull($this->person($this->noura)->birthdate_gregorian);
        $this->assertNull($this->rowOf('user_salaries', $this->noura));
    }

    public function test_employees_fill_only_their_own_profile_and_never_their_own_salary(): void
    {
        $this->allow(self::EVERYTHING);
        $table = [['الاسم', 'تاريخ الميلاد', 'الراتب'], ['مدير الموارد البشرية', '20/04/1980', '90000'], ['نورة علي القحطاني', '20/04/1992', '1']];

        $card = $this->upload('حدث', $this->table($table))->json('card');
        $this->assertStringContainsString('الراتب', implode($card['groups'][0]['notes']));
        $this->assertStringContainsString('غير موجود', $card['groups'][1]['notes'][0]);

        $this->confirm($card['id'])->assertJsonPath('payload.status', 'done');
        $this->assertSame('1980-04-20', $this->person($this->actor)->birthdate_gregorian);
        $this->assertNull($this->rowOf('user_salaries', $this->actor));
        $this->assertNull($this->person($this->noura)->birthdate_gregorian);
    }

    public function test_papers_of_one_employee(): void
    {
        $this->allow([...self::EVERYTHING, 'USER_UPDATE']);
        $text = "الاسم: سامي محمد الحربي\nرقم الهوية: 1098765432\nIBAN: SA03 8000 0000 6080 1016 7519\nمصرف الراجحي\nجوال 0551234567";
        $answer = [
            'personal' => ['name' => 'سامي محمد الحربي', 'nationality' => 'سعودي'],
            // Not in the text, so the model made it up.
            'identity' => ['number' => '1098765432', 'end_date' => '01/01/2031'],
            'salary' => ['salary' => '9999'],
            'bank' => [['bank' => 'مصرف الراجحي', 'iban' => 'SA03 8000 0000 6080 1016 7519'], ['bank' => 'مصرف الراجحي', 'iban' => 'SA03 8000']],
            'company' => 'x',
        ];

        $card = $this->upload('دي أوراق سامي', UploadedFile::fake()->createWithContent('سامي.pdf', '%PDF'), $text, ['document.0' => $answer])->json('card');

        $this->assertCount(1, $card['groups']);
        $this->assertEqualsCanonicalizing(['الاسم', 'الجنسية', 'الهوية أو الإقامة: الرقم', 'الحساب البنكي: إضافة'], array_column($card['groups'][0]['lines'], 'label'));

        $this->confirm($card['id'])->assertJsonPath('payload.status', 'done');
        $this->assertSame(1, DB::table('bank_accounts')->where('global_id', $this->sami->global_company_user_id)->count());

        // The name in the paper is the one of somebody else than the user says.
        $refusal = $this->upload('دي أوراق نورة علي القحطاني', UploadedFile::fake()->createWithContent('1.pdf', '%PDF'), $text, ['document.0' => $answer], isRefused: true);
        $this->assertStringContainsString('سامي محمد الحربي', $refusal->json('answer'));
        $answer['identity'] = [];
        $answer['contact'] = ['phone' => '0551234567'];
        $card = $this->upload('دي أوراق نورة علي القحطاني', UploadedFile::fake()->createWithContent('1.pdf', '%PDF'), $text, ['document.0' => $answer])->json('card');
        $this->assertNotContains('الاسم', array_column($card['groups'][0]['lines'], 'label'));
        $this->assertStringContainsString('تأكد', $card['groups'][0]['notes'][0]);
    }

    /** @param  list<string>  $permissions */
    private function allow(array $permissions): void
    {
        DB::table('model_has_roles')->where('model_uuid', $this->actor->id)->delete();
        foreach ($permissions as $name) {
            $this->grant($this->actor, Permission::__callStatic($name, []));
        }
    }

    /** @param  list<list<string|int>>  $rows */
    private function table(array $rows): UploadedFile
    {
        $book = new Spreadsheet;
        foreach ($rows as $at => $row) {
            foreach ($row as $column => $value) {
                $book->getActiveSheet()->setCellValueExplicit([$column + 1, $at + 1], $value, is_int($value) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
            }
        }
        $path = tempnam(sys_get_temp_dir(), 'table').'.xlsx';
        (new Xlsx($book))->save($path);

        return new UploadedFile($path, 'employees.xlsx', null, null, true);
    }

    /**
     * What the assistant service does with a message that has files.
     *
     * @param  string  $text  what it read in the file, when that is not a table
     * @param  array<string, mixed>  $answers  of the model
     */
    private function upload(string $said, UploadedFile $file, string $text = '', array $answers = [], bool $isRefused = false): TestResponse
    {
        $token = $this->dashboard()->post('/api/v1/assistant/messages', ['text' => $said, 'files' => [$file]])->assertOk()->json('payload.stream_token');
        $files = $this->service($token)->getJson('/api/v1/assistant/turn')->json('files');
        $asks = $this->service($token)->postJson('/api/v1/assistant/turn/files/read', ['texts' => [$files[0]['id'] => $text]])->assertOk()->json('asks');
        $this->assertSame([], array_diff(array_keys($answers), array_column($asks, 'id')));
        $response = $this->service($token)->postJson('/api/v1/assistant/turn/files/fill', ['answers' => $answers]);
        $this->assertSame($isRefused, $response->json('card') === null, (string) $response->json('answer'));
        $this->finish($token);

        return $response;
    }

    private function confirm(string $id): TestResponse
    {
        return $this->dashboard()->postJson("/api/v1/assistant/actions/{$id}/confirm");
    }

    private function person(User $user): object
    {
        return DB::table('company_users')->where('global_id', $user->global_company_user_id)->first();
    }

    private function rowOf(string $table, User $user): ?object
    {
        return DB::table($table)->where('global_id', $user->global_company_user_id)->first();
    }
}

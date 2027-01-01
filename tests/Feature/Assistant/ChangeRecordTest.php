<?php

declare(strict_types=1);

namespace Tests\Feature\Assistant;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Assistant\Records\Field;
use Modules\Assistant\Records\Groups\Forums;
use Modules\Assistant\Records\Groups\HumanResources;
use Modules\Assistant\Records\Groups\People;
use Modules\Assistant\Records\Groups\Projects;
use Modules\Assistant\Records\Groups\Store;
use Modules\Assistant\Records\Groups\Website;
use Modules\Assistant\Records\Record;
use Modules\Assistant\Services\RecordCatalog;
use Modules\Assistant\Services\Rehearsal;
use Modules\Assistant\Services\ScreenRequest;
use Modules\Company\CompanyCore\Models\Company;
use Modules\Company\CompanyCore\Models\Domain;
use Modules\JobTitle\Models\JobTitle;
use Modules\Shared\JobType\Models\JobType;
use Modules\User\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesCompanies;
use Tests\Support\TalksToAssistant;
use Tests\TestCase;

/** Every kind of record in the catalog: added, edited and deleted through the API of its screen. */
class ChangeRecordTest extends TestCase
{
    use CreatesCompanies;
    use DatabaseTransactions;
    use TalksToAssistant;

    private Company $company;

    private User $actor;

    private Rehearsal $rehearsal;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('assistant_actions') || DB::table('cities')->count() === 0) {
            $this->markTestSkipped('Database tables missing.');
        }

        config(['mail.default' => 'array']);
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->switchOnAssistant(writes: ['*']);
        config(['assistant.daily_turns_per_user' => 10000]);
        $this->company = $this->createCompany();
        DB::table('companies')->where('id', $this->company->id)->update(['country_id' => DB::table('countries')->where('iso2', 'SA')->value('id')]);
        $this->actor = $this->named($this->createEmployee($this->company), 'مدير النظام');
        DB::table('users')->where('id', $this->actor->id)->update(['is_owner' => 1]);
        $this->named($this->createEmployee($this->company), 'سامي الحربي', $this->branchOf($this->actor));
        DB::table('management_hierarchies')->where('id', $this->branchOf($this->actor))->update(['name' => 'الرياض', 'is_first_branch' => 1]);
        $this->mainManagement((int) $this->branchOf($this->actor));
        DB::table('source_management_hierarchies')->insert(['name' => 'الإدارة العامة', 'company_id' => $this->company->id, 'type' => 'management']);
        $this->mainManagement((int) DB::table('management_hierarchies')->where(['company_id' => $this->company->id, 'name' => 'Branch'])->value('id'));
        Domain::query()->create(['domain' => Str::random(8).'.example.test', 'company_id' => $this->company->id]);
        foreach (DB::table('management_hierarchies')->where('company_id', $this->company->id)->orderBy('id')->get() as $place) {
            $parent = DB::table('management_hierarchies')->where('id', $place->parent_id)->value('path');
            DB::table('management_hierarchies')->where('id', $place->id)->update(['path' => ltrim("{$parent}.{$place->id}", '.')]);
        }
        $this->company->refresh();
        tenancy()->end();
        tenancy()->initialize($this->company);
        app()->setLocale('ar');
        foreach (['general_manager' => 'محاسب', 'engineer' => 'مهندس'] as $key => $title) {
            $type = JobType::query()->create(['name' => "وظائف {$title}", 'company_id' => $this->company->id, 'status' => 1]);
            JobTitle::query()->create(['name' => $title, 'type' => $key, 'company_id' => $this->company->id, 'job_type_id' => $type->id, 'status' => 1]);
        }

        $this->grantEverything();
        $this->rehearsal = app(Rehearsal::class)->as($this->actor->fresh());
    }

    /** @return array<string, array{list<class-string>}> what a group needs from another one comes first */
    public static function screens(): array
    {
        return [
            'people and projects' => [[People::class, Projects::class]],
            'human resources' => [[HumanResources::class]],
            'store' => [[Store::class]],
            'website' => [[Website::class]],
            'forums' => [[Forums::class]],
        ];
    }

    /** @param  list<class-string>  $groups */
    #[DataProvider('screens')]
    public function test_every_record_is_added_edited_and_deleted_and_nothing_else_changes(array $groups): void
    {
        $failures = [];
        array_intersect([Projects::class, Store::class], $groups) === [] || $this->seededLists();
        foreach ($groups as $group) {
            foreach (app($group)->records() as $record) {
                $failures = [...$failures, ...$this->rehearsal->failures($record)];
            }
        }

        $failures = [...$failures, ...$this->rehearsal->clearUp()];

        $this->assertSame([], $failures, implode("\n", $failures));
    }

    private function mainManagement(int $branchId): void
    {
        DB::table('management_hierarchies')->insert([
            'name' => 'إدارة', 'company_id' => $this->company->id, 'type' => 'management', 'parent_id' => $branchId, 'is_main' => 1,
        ]);
    }

    /** Lists that the app seeds, and a type with its two levels. */
    private function seededLists(): void
    {
        foreach (['social_icons', 'project_schemas', 'term_services', 'client_request_services', 'client_request_receiver_from', 'client_request_types'] as $table) {
            foreach (['الأول', 'الثاني'] as $name) {
                $row = ['name' => "{$table} {$name}", 'type' => Str::random(6), 'key' => Str::random(6), 'created_at' => now()];
                DB::table($table)->insert(array_intersect_key($row, array_flip(Schema::getColumnListing($table))) + ($table === 'social_icons' ? ['id' => (string) Str::uuid()] : []));
            }
        }
        $this->rehearsal->addLevels();
    }

    private function grantEverything(): void
    {
        foreach (app(RecordCatalog::class)->all() as $record) {
            $own = array_filter(array_map(fn (Field $field) => $field->endpoint, $record->fields));
            foreach ([...$record->routes, ...array_combine($own, $own)] as $action => $endpoint) {
                $allowed = match (true) {
                    $action === 'add' && $record->adder !== null => $record->adder->permissions([]),
                    default => app(ScreenRequest::class)->permissions($endpoint) ?: $record->permissionsFor($action),
                };
                $this->grant($this->actor, $allowed[0]);
            }
        }
    }
}

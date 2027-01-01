<?php

declare(strict_types=1);

namespace Modules\Assistant\Records\Groups;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Modules\ArchiveLibrary\Folder\Models\Folder;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Records\Field;
use Modules\Assistant\Records\Lookup;
use Modules\Assistant\Records\Lookups;
use Modules\Assistant\Records\Record;
use Modules\Assistant\Services\ProjectAccess;
use Modules\Assistant\Support\Words;
use Modules\ClientRequest\Models\ClientRequest;
use Modules\ClientRequest\Models\ClientRequestReceiverFrom;
use Modules\ClientRequest\Models\ClientRequestService;
use Modules\ClientRequest\Models\ClientRequestType;
use Modules\Project\ProjectType\Models\OrderPermitProcedure;
use Modules\Project\ProjectType\Models\OrderPermitTask;
use Modules\Project\ProjectType\Models\ProjectDistrict;
use Modules\Project\ProjectType\Models\ProjectManagement as ProjectSection;
use Modules\Project\ProjectType\Models\ProjectType;
use Modules\Project\ProjectType\Models\Schema;
use Modules\Project\TermServices\Models\TermServices;
use Modules\Project\TermSetting\Models\TermSetting;
use Modules\RoleAndPermission\Enums\Permission;
use Modules\TermServiceSetting\Models\TermServiceSetting;

/** Projects and their settings, the folders, and the requests of clients. */
class Projects
{
    public function __construct(private readonly Lookups $lookups, private readonly People $people, private readonly ProjectAccess $access) {}

    /** @return list<Record> */
    public function records(): array
    {
        $ofCompany = fn (string $model) => fn (Viewer $viewer) => $model::query()->where('company_id', $viewer->user->company_id);
        $project = new Lookup($this->access->projects(...));
        $projectType = $this->lookups->own(ProjectType::class);
        $ofProject = fn (string $model) => fn (Viewer $viewer) => $model::query()
            ->whereIn('project_id', $this->access->projects($viewer)->select('projects.id'));
        $ofType = fn (string $model) => fn (Viewer $viewer) => $model::query()
            ->whereIn('project_type_id', ProjectType::query()->where('company_id', $viewer->user->company_id)->select('id'));

        return [
            new Record('project', Record::routes('projects'), $this->access->projects(...), [
                Field::text('name')->needed(),
                Field::lookup('project_type', $this->types(fn () => null)),
                Field::lookup('sub_type', $this->types(fn (array $params) => $params['project_type_id'] ?? 0), 'sub_project_type_id')->follows('project_type_id'),
                Field::lookup('detailed_type', $this->types(fn (array $params) => $params['sub_project_type_id'] ?? 0), 'sub_sub_project_type_id')->follows('sub_project_type_id'),
                Field::lookup('manager', $this->lookups->employees()),
                Field::lookup('branch', $this->lookups->branches()),
                Field::lookup('management', $this->lookups->managements()),
                Field::number('project_value'),
                Field::choice('status', ['1' => 'active', '0' => 'inactive', '-1' => 'stopped'], default: '1'),
                ...array_map(fn (string $column) => Field::silent($column), [
                    'project_owner_type', 'project_owner_id', 'contract_id', 'contractual_engagement_id', 'project_tag_id', 'client_id',
                    'project_classification_id', 'cost_center_branch_id', 'currency_id', 'code_report',
                ]),
            ]),
            new Record('project_type', Record::routes('project-types'), fn (Viewer $viewer) => $ofCompany(ProjectType::class)($viewer)
                ->where(fn ($levels) => $levels->whereNull('parent_id')->orWhereHas('parent', fn ($parent) => $parent->whereNotNull('parent_id'))), [
                    Field::text('name'),
                    Field::lookup('parent', $this->subTypes(), 'parent_id'),
                    Field::yesNo('active', 'is_active', default: true),
                    Field::silent('icon'),
                    Field::silent('is_have_schema'),
                ]),
            new Record('project_sub_type', Record::routes('project-types/second-level', only: ['add', 'edit'])
                + Record::routes('project-types', only: ['delete']), $this->subTypes()->query, [
                    Field::text('name'),
                    Field::lookup('parent', $this->types(fn () => null), 'parent_id'),
                    Field::lookups('tabs', $this->lookups->shared(Schema::class), 'schema_ids', fn (ProjectType $type) => $type->schemas()->get()->modelKeys()),
                    Field::yesNo('active', 'is_active', default: true),
                    Field::silent('icon'),
                    Field::silent('reference_project_type_id'),
                ]),
            new Record('project_district', Record::routes('projects-districts'), $ofProject(ProjectDistrict::class), [
                Field::text('name'),
                Field::lookup('project', $project)->needed(),
            ]),
            new Record('project_section', Record::routes('project-managements'), fn (Viewer $viewer) => ProjectSection::query()
                ->whereIn('project_id', $this->access->withTab($viewer, 'project_section')->select('projects.id')), [
                    Field::text('name'),
                    Field::lookup('project', $project)->needed(),
                ], guard: function (string $action, ?ProjectSection $section, array $params, array $changed, Viewer $viewer): void {
                    $this->access->assertMay($action, 'project_section', [$params['project_id'], $section?->project_id], $viewer);
                }),
            new Record('permit_task', Record::routes('order-permit-tasks'), $ofType(OrderPermitTask::class), [
                Field::text('name')->needed(),
                Field::text('code'),
                Field::lookup('project_type', $projectType),
            ]),
            new Record('permit_procedure', Record::routes('order-permit-procedures'), $ofType(OrderPermitProcedure::class), [
                Field::text('code'),
                Field::text('description')->needed(),
                Field::lookup('project_type', $projectType),
            ], title: fn (OrderPermitProcedure $procedure) => Words::join([$procedure->code, $procedure->description])),
            new Record('term', Record::routes('term-settings'), $ofCompany(TermSetting::class), [
                Field::text('name'),
                Field::text('description'),
                Field::lookup('parent', $this->lookups->own(TermSetting::class), 'parent_id'),
                Field::lookup('project_type', $projectType),
                Field::lookups('services', $this->lookups->shared(TermServices::class), 'term_services_ids', fn (TermSetting $term) => $term->termServices()->get()->modelKeys()),
                Field::yesNo('active', 'is_active', default: true),
            ], guard: $this->lookups->guardTree(...)),
            new Record('term_group', Record::routes('term-service-settings'), $ofCompany(TermServiceSetting::class), [
                Field::text('name'),
                Field::lookups('terms', $this->lookups->own(TermSetting::class), 'term_setting_ids', fn (TermServiceSetting $group) => $group->termSettings()->get()->modelKeys()),
            ]),
            new Record('folder', Record::routes('folders', 'POST'), fn (Viewer $viewer) => $this->folders($viewer)
                // The first folder of a project belongs to the project itself.
                ->where(fn ($own) => $own->whereNull('project_id')->orWhereColumn('id', '!=', 'project_id')), [
                    Field::text('name'),
                    Field::lookup('parent', new Lookup($this->folders(...)), 'parent_id'),
                    Field::lookup('project', $project),
                    Field::choice('access', ['public', 'private'], 'access_type', 'public'),
                    Field::lookups('employees', $this->lookups->employees(), 'user_ids', fn (Folder $folder) => $folder->users()->get()->modelKeys(), []),
                    Field::silent('status', default: 1),
                ], permissions: ['add' => [Permission::FOLDER_CREATE()]], guard: $this->guardFolder(...)),
            new Record('client_request', ['edit' => 'PUT client-requests/{id}/full'] + Record::routes('client-requests'), $this->clientRequests(...), [
                Field::lookup('request_type', $this->lookups->shared(ClientRequestType::class), 'client_request_type_id'),
                Field::lookup('source', $this->lookups->shared(ClientRequestReceiverFrom::class), 'client_request_receiver_from_id'),
                Field::silent('client_type', default: 'individual'),
                Field::lookup('client', $this->people->clients())->onlyTo('add'),
                Field::text('content'),
                Field::lookup('branch', $this->lookups->branches()),
                Field::lookup('management', $this->lookups->managements()),
                Field::lookups('services', $this->lookups->shared(ClientRequestService::class), 'service_ids', fn (ClientRequest $request) => $request->services()->get()->modelKeys(), []),
                Field::silent('receiver_employee_ids', fn (ClientRequest $request) => $request->receiverEmployees()->get()->modelKeys()),
                ...array_map(fn (string $column) => Field::silent($column), [
                    'receiver_phone', 'receiver_email', 'receiver_broker_type', 'receiver_broker_id', 'receiver_employee_id',
                    'reject_cause', 'status_client_request', 'client_price_offer_status',
                ]),
            ], title: 'serial_number', detail: fn (ClientRequest $request) => [$request->client?->name]),
        ];
    }

    /**
     * A folder inside a project, at any depth, goes by the user's role there. Moving one touches both places.
     *
     * @param  array<string, mixed>  $params
     * @param  list<string>  $changed
     */
    private function guardFolder(string $action, ?Folder $folder, array $params, array $changed, Viewer $viewer): ?string
    {
        $above = function (?string $id) use (&$above): ?string {
            $folder = $id === null ? null : Folder::query()->find($id, ['id', 'parent_id', 'project_id']);

            return $folder === null ? null : ($folder->project_id ?? $above($folder->parent_id));
        };
        $this->lookups->guardTree($action, $folder, $params);
        $this->access->assertMay($action, 'folder', [$params['project_id'] ?? null, $above($params['parent_id'] ?? null), $above($folder?->id)], $viewer);

        return null;
    }

    /** @param  Closure  $parent  fn (array $params): the level above, null for the first one */
    private function types(Closure $parent): Lookup
    {
        return new Lookup(fn (Viewer $viewer, array $params) => ProjectType::query()
            ->where('company_id', $viewer->user->company_id)
            ->when($params !== [], fn ($query) => $query->where('parent_id', $parent($params))));
    }

    private function subTypes(): Lookup
    {
        return new Lookup(fn (Viewer $viewer) => ProjectType::query()
            ->where('company_id', $viewer->user->company_id)
            ->whereHas('parent', fn ($parent) => $parent->whereNull('parent_id')));
    }

    /** Not the ones that the system keeps for itself, nor the ones that were not shared with the viewer. */
    private function folders(Viewer $viewer): Builder
    {
        return Folder::query()->where('company_id', $viewer->user->company_id)
            ->where(fn ($kinds) => $kinds->whereNull('type')->orWhereNotIn('type', ['employee', Folder::TYPE_SYSTEM]))
            ->where('name', '!=', config('folder.official_documents_name', 'المستندات الرسمية'))
            ->whereNull('password')
            ->where(fn ($places) => $places->whereNull('project_id')
                ->orWhereIn('project_id', $this->access->withTab($viewer, 'folder')->select('projects.id')))
            ->where(fn ($visible) => $visible->where('access_type', 'public')
                ->orWhereHas('users', fn ($users) => $users->where('users.id', (string) $viewer->user->id)));
    }

    private function clientRequests(Viewer $viewer): Builder
    {
        $userId = (string) $viewer->user->id;

        return ClientRequest::query()->where('company_id', $viewer->user->company_id)
            ->when($viewer->branchIds !== null, fn ($query) => $query->where(fn ($visible) => $visible
                ->whereIn('branch_id', $viewer->branchIds)
                ->orWhere('created_by_user_id', $userId)
                ->orWhereHas('receiverEmployees', fn ($receivers) => $receivers->where('user_id', $userId))));
    }
}

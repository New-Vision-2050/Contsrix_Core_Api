<?php

declare(strict_types=1);

namespace Modules\Assistant\Records\Groups;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Exceptions\NotReady;
use Modules\Assistant\Records\Field;
use Modules\Assistant\Records\Lookup;
use Modules\Assistant\Records\Lookups;
use Modules\Assistant\Records\Record;
use Modules\Assistant\Services\EmployeeScope;
use Modules\Assistant\Services\ProjectAccess;
use Modules\Assistant\Support\Words;
use Modules\Project\ProjectManagement\Models\ProjectContractor;
use Modules\Project\ProjectManagement\Models\ProjectEmployee;
use Modules\Project\ProjectManagement\Models\ProjectNotification;
use Modules\Project\ProjectManagement\Models\ProjectNotificationType;
use Modules\Project\ProjectManagement\Models\ProjectProcedureSetting;
use Modules\Project\ProjectManagement\Models\ProjectRequirement;
use Modules\Project\ProjectType\Exceptions\SafetyException;
use Modules\Project\ProjectType\Models\OrderPermit;
use Modules\Project\ProjectType\Models\ProjectDistrict;
use Modules\Project\ProjectType\Models\ProjectManagement as ProjectSection;
use Modules\Project\ProjectType\Models\ProjectOrderPermit;
use Modules\Project\ProjectType\Models\SafetyRecord;
use Modules\RoleAndPermission\Enums\Permission;
use Modules\User\Models\User;

/**
 * What the tabs of one project hold. Who may change it is decided by the project too, see ProjectAccess.
 */
class InsideProjects
{
    public function __construct(
        private readonly Lookups $lookups,
        private readonly ProjectAccess $access,
        private readonly EmployeeScope $employees,
    ) {}

    /** @return list<Record> */
    public function records(): array
    {
        // Who has a role in the project may have it without changing projects, so ProjectAccess decides.
        $seesProject = array_fill_keys(['add', 'edit', 'delete'], [Permission::PROJECT_MANAGEMENT_VIEW()]);
        $contractor = new Lookup($this->of(ProjectContractor::class));
        $onNew = fn (string $value) => fn (array $params, bool $isNew) => $isNew ? $value : null;

        return [
            new Record('project_contractor', Record::routes('projects/{project}/project-contractors'), $this->of(ProjectContractor::class, 'project_contractor'), [
                $this->project('project'),
                Field::text('name'),
                Field::lookup('country', $this->lookups->countries(), default: fn (array $params, bool $isNew) => $isNew ? tenant('country_id') : null),
                Field::text('activity'),
                Field::email(),
                Field::text('commercial_register'),
                Field::text('tax_card'),
                Field::text('project_manager_name'),
                Field::phone('project_manager_phone'),
                Field::email('project_manager_email'),
                Field::text('safety_officer_name'),
                Field::email('safety_officer_email'),
                Field::silent('project_contractor_id'),
                Field::silent('project_manager_nationality'),
                // The screen's API replaces the whole list.
                Field::silent('representatives', fn (ProjectContractor $contractor) => $contractor->representatives()->get()
                    ->map->only(['name', 'mobile', 'nationality'])->all()),
            ], detail: $this->nameOfProject(...), permissions: $seesProject, guard: $this->guard('project_contractor'), within: 'project'),

            new Record('project_employee', ['add' => 'POST projects/employees/assign'] + Record::routes('projects/employees', only: ['delete']),
                $this->of(ProjectEmployee::class, 'project_employee'), [
                    $this->project('project_id'),
                    Field::lookups('employees', $this->outside(), 'user_ids', fn (ProjectEmployee $member) => [$member->user_id])->needed(),
                ],
                title: fn (ProjectEmployee $member) => $member->user?->name,
                detail: $this->nameOfProject(...),
                permissions: array_fill_keys(['add', 'delete'], [Permission::PROJECT_MANAGEMENT_VIEW()]),
                guard: $this->guard('project_employee'),
                within: 'project'),

            new Record('work_order', Record::routes('projects/{project}/order-permits'), $this->of(ProjectOrderPermit::class, 'work_order'), [
                $this->project('project'),
                Field::silent('project_id', default: fn (array $params) => $params['project']),
                Field::text('number', 'name'),
                Field::lookup('work_order_type', $this->lookups->shared(OrderPermit::class, fn (OrderPermit $type) => Words::join([$type->code, $type->description])), 'order_permit_id'),
                Field::silent('type', default: fn (array $params) => OrderPermit::query()->whereKey($params['order_permit_id'] ?? null)->value('type'))->follows('order_permit_id'),
                Field::date('assigned_date')->needed(),
                Field::lookup('contractor', $contractor)->needed(),
                Field::number('price')->needed(),
                Field::lookup('section', new Lookup($this->of(ProjectSection::class)), 'project_management_id'),
                Field::lookup('district', new Lookup($this->of(ProjectDistrict::class)), 'projects_district_id'),
                Field::lookup('employee', $this->members()),
                Field::date('permit_start_date', 'start_permit_date'),
                Field::date('permit_end_date', 'end_permit_date'),
                Field::text('executing_entity'),
                Field::number('target_drilling'),
                Field::number('achieved_drilling'),
                Field::number('target_extention'),
                Field::number('achieved_extention'),
                Field::text('details', 'description_details'),
                Field::text('notes', 'note_from_permit_to_departments'),
            ],
                detail: fn (ProjectOrderPermit $order) => [$order->orderPermit?->code, ...$this->nameOfProject($order)],
                permissions: $seesProject, savesPart: true, guard: $this->guard('work_order'), rows: 'work_orders', within: 'project'),

            new Record('document_requirement', Record::routes('projects/{project}/requirements'), $this->of(ProjectRequirement::class, 'document_requirement'), [
                $this->project('project'),
                Field::text('name', 'required_document_name'),
                Field::text('code', 'requirement_code'),
                Field::text('document'),
                Field::text('document_type'),
                // The screen offers the document types of the project, and the API takes any text.
                Field::silent('procedure_setting_id', default: fn (array $params) => ProjectProcedureSetting::query()
                    ->where('project_id', $params['project'] ?? null)
                    ->whereHas('procedureSetting', fn ($setting) => $setting->where('name', $params['document_type'] ?? null))
                    ->value('procedure_setting_id'))->follows('document_type'),
                Field::choice('repetition', ['once', 'daily', 'weekly', 'monthly']),
                Field::text('specialization'),
                Field::text('stage', default: $onNew('Owner')),
                Field::text('sending_entity', default: $onNew('Consultant')),
                Field::text('review_entity', default: $onNew('Contractor')),
                Field::number('completion_percentage'),
                Field::choice('evaluation_status', ['pending_acceptance', 'under_review', 'in_progress', 'approved', 'rejected']),
            ], title: 'required_document_name', detail: fn (ProjectRequirement $requirement) => [$requirement->requirement_code, ...$this->nameOfProject($requirement)],
                buttons: array_fill_keys(['add', 'edit', 'delete'], [Permission::PROJECT_REQUIREMENT_LIST()]),
                savesPart: true, guard: $this->guard('document_requirement'), rows: 'requirements', within: 'project'),

            new Record('safety_visit', Record::routes('projects/{project}/safety'), $this->of(SafetyRecord::class, 'safety_visit'), [
                $this->project('project'),
                Field::silent('morphable_type', default: 'project_order_permit'),
                Field::lookup('work_order', new Lookup($this->of(ProjectOrderPermit::class), detail: fn (ProjectOrderPermit $order) => [$order->orderPermit?->code]), 'morphable_id')->onlyTo('add'),
                Field::lookups('employees', $this->members(), 'assigned_user_ids', fn (SafetyRecord $visit) => [$visit->assigned_user_id])->onlyTo('add'),
                Field::date('date')->needed(),
                Field::text('time', read: fn (SafetyRecord $visit) => $visit->time === null ? null : substr($visit->time, 0, 5)),
                Field::lookup('contractor', $contractor),
                Field::text('consultant'),
                Field::text('consultant_engineer'),
            ],
                title: fn (SafetyRecord $visit) => $visit->morphable?->name ?? $visit->morphable?->notification_number,
                detail: fn (SafetyRecord $visit) => [$visit->date?->toDateString(), $visit->assignedUser?->name, ...$this->nameOfProject($visit)],
                permissions: $seesProject, savesPart: true, guard: $this->guardVisit(...), within: 'project'),

            new Record('maintenance_notification', Record::routes('projects/notifications'), fn (Viewer $viewer, array $params = []) => $this->of(ProjectNotification::class, 'maintenance_notification')($viewer, $params)
                ->where('project_notifications.company_id', $viewer->user->company_id)->where('status', '!=', 'draft'), [
                    $this->project('project_id'),
                    Field::text('number', 'notification_number'),
                    Field::lookup('notification_type', new Lookup(fn () => ProjectNotificationType::query()->where('is_active', true)->orderBy('sort_order'), 'name_ar'), 'notification_type_id',
                        read: fn (ProjectNotification $notification) => ProjectNotificationType::query()->where('name_ar', $notification->notification_type)->value('id'))->needed(),
                    Field::silent('notification_type', default: $this->notificationType('name_ar'))->follows('notification_type_id'),
                    Field::silent('type', default: $this->notificationType('type'))->follows('notification_type_id'),
                    Field::choice('severity', ['منخفض' => 'low', 'متوسط' => 'medium', 'عالي' => 'high'], default: 'منخفض'),
                    Field::lookup('contractor', $contractor)->needed(),
                    Field::lookups('employees', $this->members(), 'assigned_user_ids', fn (ProjectNotification $notification) => $notification->assigned_user_ids ?? [])->onlyTo('add'),
                    Field::number('latitude', param: 'task_latitude'),
                    Field::number('longitude', param: 'task_longitude'),
                    Field::number('radius', 250, 'location_radius'),
                    Field::date('date', 'task_date', default: fn () => now()->toDateString()),
                    Field::number('duration_hours', 4),
                    Field::text('description', 'work_description'),
                    Field::text('repair_point'),
                    Field::text('notes'),
                    // Left out, the API would reset these.
                    Field::silent('all_users_can_approve', fn (ProjectNotification $notification) => (int) $notification->all_users_can_approve),
                    Field::silent('site_status_type_id'),
                ],
                title: 'notification_number',
                detail: fn (ProjectNotification $notification) => [$notification->notification_type, ...$this->nameOfProject($notification)],
                permissions: [
                    'add' => [Permission::PROJECT_NOTIFICATION_CREATE(), Permission::PROJECT_MANAGEMENT_VIEW()],
                    'edit' => [Permission::PROJECT_NOTIFICATION_UPDATE()],
                    'delete' => [Permission::PROJECT_NOTIFICATION_DELETE(), Permission::PROJECT_MANAGEMENT_VIEW()],
                ],
                guard: $this->guardNotification(...), within: 'project'),
        ];
    }

    /** Named for a new record, and after that it stays. */
    private function project(string $param): Field
    {
        return Field::lookup('project', new Lookup($this->access->projects(...)), $param, read: fn (Model $record) => $record->getAttribute('project_id'))
            ->needed()->onlyTo('add');
    }

    /**
     * Those of the project that was named, or else of all the user's projects.
     *
     * @param  class-string<Model>  $model
     * @param  string|null  $type  the kind of record, when it is to be changed and not only pointed at
     */
    private function of(string $model, ?string $type = null): Closure
    {
        return fn (Viewer $viewer, array $params = []) => $model::query()
            ->whereIn('project_id', ($type === null ? $this->access->projects($viewer) : $this->access->withTab($viewer, $type))->select('projects.id'))
            ->when($this->projectIn($params), fn (Builder $query, string $project) => $query->where('project_id', $project));
    }

    /** People who work on the project. */
    private function members(): Lookup
    {
        return $this->people(fn (Builder $people, Builder $members) => $people->whereIn('users.id', $members));
    }

    /** People who can still be added to it. */
    private function outside(): Lookup
    {
        return $this->people(fn (Builder $people, Builder $members) => $people->whereNotIn('users.id', $members));
    }

    private function people(Closure $which): Lookup
    {
        return new Lookup(fn (Viewer $viewer, array $params) => ($project = $this->projectIn($params)) === null
            ? $this->employees->query($viewer)
            : $which($this->employees->query($viewer), ProjectEmployee::query()->where('project_id', $project)->select('user_id')),
            detail: Lookups::aboutEmployee(...));
    }

    /** @param  array<string, mixed>  $params */
    private function projectIn(array $params): ?string
    {
        return $params['project'] ?? $params['project_id'] ?? null;
    }

    private function notificationType(string $column): Closure
    {
        return fn (array $params) => ProjectNotificationType::query()->whereKey($params['notification_type_id'] ?? null)->value($column);
    }

    /** @return list<string|null> */
    private function nameOfProject(Model $record): array
    {
        return [$record->project?->name];
    }

    private function guard(string $type): Closure
    {
        return function (string $action, ?Model $record, array $params, array $changed, Viewer $viewer) use ($type): void {
            $this->access->assertMay($action, $type, [$this->projectIn($params)], $viewer);
        };
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  list<string>  $changed
     */
    private function guardVisit(string $action, ?SafetyRecord $visit, array $params, array $changed, Viewer $viewer): ?string
    {
        $this->guard('safety_visit')($action, $visit, $params, $changed, $viewer);
        throw_if($visit?->status === 'completed', fn () => new NotReady(($action === 'delete'
            ? SafetyException::cannotDeleteCompleted() : SafetyException::cannotModifyCompleted())->getMessage()));

        return null;
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  list<string>  $changed
     */
    private function guardNotification(string $action, ?ProjectNotification $notification, array $params, array $changed, Viewer $viewer): ?string
    {
        $this->guard('maintenance_notification')($action, $notification, $params, $changed, $viewer);
        // The API would write over that one.
        $number = Arr::get($params, 'notification_number');
        throw_if($action === 'add' && filled($number) && ProjectNotification::query()
            ->where(['company_id' => $viewer->user->company_id, 'notification_number' => $number])->exists(),
            new NotReady(__('assistant_records.number_taken')));

        return $action === 'add' ? __('assistant_records.warning.notification') : null;
    }
}

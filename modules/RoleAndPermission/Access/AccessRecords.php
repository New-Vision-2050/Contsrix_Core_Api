<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Access;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\Advance\AdvanceRequest\Models\AdvanceRequest;
use Modules\ArchiveLibrary\File\Models\File;
use Modules\ArchiveLibrary\Folder\Models\Folder;
use Modules\Attendance\Models\LeaveRequest;
use Modules\CompanyUser\Models\CompanyUser;
use Modules\EmployeeTask\Models\EmployeeTaskRequest;
use Modules\ProcedureSetting\Models\ProcedureSetting;
use Modules\ProcedureSetting\Models\ProcedureSettingStep;
use Modules\ProcedureSetting\Services\ActionTakerResolver;
use Modules\Process\Models\ProcessStep;
use Modules\Project\ProjectManagement\Models\AttachmentRequest;
use Modules\Project\ProjectManagement\Models\AttachmentRequestItem;
use Modules\Project\ProjectManagement\Models\ProjectEmployee;
use Modules\Project\ProjectManagement\Models\ProjectNotification;
use Modules\Project\ProjectManagement\Models\ProjectProcedureSetting;
use Modules\Project\ProjectManagement\Models\ProjectRequirement;
use Modules\Project\ProjectManagement\Models\ProjectRequirementSubmission;
use Modules\Project\ProjectType\Models\SafetyRecord;
use Modules\Shared\Media\Models\CustomMedia;
use Modules\Shared\ResourceShare\Models\ResourceShare;
use Modules\User\Models\User;

/**
 * The records that access rules name after an "@": which projects they belong to, and who takes part in them.
 */
class AccessRecords
{
    public const KINDS = [
        'task', 'notification', 'attachment-request', 'attachment-item', 'submission', 'safety', 'project-employee',
        'share', 'procedure', 'media', 'file', 'folder', 'file-move', 'archive', 'leave', 'advance',
    ];

    /** The fields that name files and folders. Every one that is sent is checked, as the route may read any of them. */
    private const FILE_FIELDS = ['file_ids', 'ids'];

    private const FOLDER_FIELDS = ['folder_id', 'parent_id'];

    public function __construct(private readonly ActionTakerResolver $approvers) {}

    /**
     * The projects of the records in the request. Empty when one of them is missing or is in no project.
     *
     * @return list<string>
     */
    public function projectIds(string $kind, Request $request): array
    {
        if ($kind === 'project') {
            return self::projectOfRequest($request, ['project', 'project_id', 'id']);
        }

        if ($kind === 'archive' || $kind === 'file-move') {
            return $this->projectsOfArchive($kind, $request);
        }

        $records = $this->find($kind, $request);
        $projectIds = array_map(fn (Model $record) => $this->projectOf($record), $records);

        return in_array(null, $projectIds, true) ? [] : array_values(array_unique($projectIds));
    }

    /**
     * The projects that the request names, in its route, its address and its fields. All of them: they can disagree, and
     * the code behind the route reads one of them.
     *
     * @param  list<string>  $parameters
     * @return list<string>
     */
    public static function projectOfRequest(Request $request, array $parameters = ['project', 'project_id']): array
    {
        $projectIds = self::valuesOf($request, ['project_id']);
        foreach ($parameters as $parameter) {
            if ($request->route()->hasParameter($parameter)) {
                return array_values(array_unique([...self::ids($request->route()->parameter($parameter)), ...$projectIds]));
            }
        }

        return $projectIds;
    }

    /**
     * What a request sends under these names, in its address (?user_id=) and in its body together. Laravel's `input()` lets
     * the body win and `query()` or `get()` the address, so a check has to fit both.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    public static function valuesOf(Request $request, array $names): array
    {
        $values = [];
        foreach ([$request->query(), $request->request->all(), $request->isJson() ? $request->json()->all() : []] as $sent) {
            foreach ($names as $name) {
                array_push($values, ...self::ids($sent[$name] ?? null));
            }
        }

        return array_values(array_unique($values));
    }

    /**
     * The project of a list, or of something new: the one that is named and the one of the folder it goes in. Moving a file
     * takes its own project and the one it goes to.
     *
     * @return list<string>
     */
    private function projectsOfArchive(string $kind, Request $request): array
    {
        $folders = $this->records(Folder::query(), self::valuesOf($request, self::FOLDER_FIELDS));
        $files = $kind === 'file-move' ? $this->find('file', $request) : [];
        if ($folders === null || ($kind === 'file-move' && ($files === [] || $folders === []))) {
            return [];
        }

        $projectIds = array_map(fn (Model $record) => $this->projectOf($record), [...$folders, ...$files]);

        return in_array(null, $projectIds, true)
            ? []
            : array_values(array_unique([...$projectIds, ...self::projectOfRequest($request)]));
    }

    /** Created it, is assigned to it, or approves a step of it. All the records, when the request names several. */
    public function takesPart(string $kind, Request $request, User $user): bool
    {
        if ($kind === 'any-project') {
            return ProjectEmployee::query()->withoutGlobalScopes()->where('user_id', (string) $user->id)->exists();
        }

        $records = $this->find($kind, $request);

        return $records !== [] && array_filter($records, fn (Model $record) => ! $this->isPartOf($record, $user)) === [];
    }

    /** The user is asked to approve a step of it. Having created it, or being assigned to it, is not enough. */
    public function isApprover(string $kind, Request $request, User $user): bool
    {
        $records = $this->find($kind, $request);

        return $records !== [] && array_filter($records, fn (Model $record) => ! $this->approvesRecord($record, $user)) === [];
    }

    /**
     * The permissions of the section that the file is uploaded in, for a file of the caller's company. CompanyRecords
     * has refused the files of other companies before this.
     *
     * @return list<string>
     */
    public function permissionsOfFile(Request $request): array
    {
        $file = $this->find('media', $request)[0] ?? null;
        $owner = $file?->model;
        $sections = $owner === null ? [] : config('api_access.files')[$owner::class] ?? [];

        return $sections[$file?->collection_name] ?? $sections['*'] ?? [];
    }

    /** @return list<string> */
    public static function ids(mixed $value): array
    {
        $ids = array_map(
            fn ($one) => $one instanceof Model ? (string) $one->getKey() : (is_scalar($one) ? (string) $one : ''),
            is_array($value) ? $value : [$value],
        );

        return array_values(array_unique(array_filter($ids, fn (string $id) => $id !== '')));
    }

    /** @return list<Model> empty when one of the records is missing */
    private function find(string $kind, Request $request): array
    {
        $id = fn (string $name = 'id') => $request->route()->parameter($name);

        [$query, $ids] = match ($kind) {
            'task' => [EmployeeTaskRequest::query(), $id()],
            'notification' => [ProjectNotification::query(), $id()],
            'attachment-request' => [AttachmentRequest::query(), $id()],
            'attachment-item' => [AttachmentRequestItem::query(), self::valuesOf($request, ['item_id'])],
            'submission' => [ProjectRequirementSubmission::query(), $id('submission')],
            'safety' => [SafetyRecord::query(), $id()],
            'project-employee' => [ProjectEmployee::query(), $id()],
            'share' => [ResourceShare::query(), $id() ?? self::valuesOf($request, ['share_id'])],
            'procedure' => [ProcedureSetting::query(), $id() ?? $id('procedureSettingId') ?? self::valuesOf($request, ['ids', 'ordered_ids', 'id'])],
            'media' => [CustomMedia::query(), $id()],
            'leave' => [LeaveRequest::query(), $id()],
            'advance' => [AdvanceRequest::query(), $id()],
            'file' => [File::query(), $id() ?? self::valuesOf($request, self::FILE_FIELDS)],
            'folder' => [Folder::query(), $id() ?? self::valuesOf($request, self::FOLDER_FIELDS)],
            default => throw new InvalidArgumentException("Unknown record [{$kind}] in an access rule."),
        };

        return $this->records($query, self::ids($ids)) ?? [];
    }

    /**
     * @param  list<string>  $ids
     * @return list<Model>|null null when one of them is missing
     */
    private function records(Builder $query, array $ids): ?array
    {
        // A project can belong to another company that shares it, so the rule decides and not the company scope.
        $records = $ids === [] ? [] : $query->withoutGlobalScopes()->whereKey($ids)->get()->all();

        return count($records) === count($ids) ? $records : null;
    }

    private function projectOf(Model $record): ?string
    {
        $projectId = match (true) {
            $record instanceof AttachmentRequestItem => $record->attachmentRequest?->project_id,
            $record instanceof ProjectRequirementSubmission => $record->project_id
                ?? ProjectRequirement::query()->find($record->project_requirement_id)?->project_id,
            $record instanceof ResourceShare => $record->shareable_id,
            $record instanceof ProcedureSetting => ProjectProcedureSetting::query()
                ->whereIn('procedure_setting_id', array_filter([$record->id, $record->parent_id]))
                ->value('project_id'),
            $record instanceof CustomMedia => null,
            $record instanceof File => $record->project_id ?? $this->projectOfFolder($record->folder_id),
            $record instanceof Folder => $record->project_id ?? $this->projectOfFolder($record->parent_id),
            default => $record->getAttribute('project_id'),
        };

        return $projectId === null ? null : (string) $projectId;
    }

    /** What is inside a project's folder is the project's, also when it doesn't say so itself (a copied file). */
    private function projectOfFolder(?string $folderId): ?string
    {
        for ($depth = 0; $folderId !== null && $depth < 20; $depth++) {
            $folder = Folder::query()->withoutGlobalScopes()->find($folderId, ['id', 'parent_id', 'project_id']);
            if ($folder === null || $folder->project_id !== null) {
                return $folder?->project_id;
            }
            $folderId = $folder->parent_id;
        }

        return null;
    }

    private function isPartOf(Model $record, User $user): bool
    {
        $me = (string) $user->id;

        return match (true) {
            $record instanceof EmployeeTaskRequest => in_array($me, [
                (string) $record->user_id,
                (string) $record->sender_user_id,
                (string) $record->approval_responsible_id,
                (string) $record->assignment_responsible_id,
            ], true) || $this->approves($record, $me),

            $record instanceof ProjectNotification => (string) $record->created_by_user_id === $me
                || in_array($me, array_map(strval(...), (array) $record->assigned_user_ids), true)
                || $this->hasStep([(string) $record->id], $me)
                || ($record->employeeTask !== null && $this->isPartOf($record->employeeTask, $user)),

            $record instanceof AttachmentRequest => (string) $record->created_by_user_id === $me
                || $this->hasStep([(string) $record->id], $me),

            $record instanceof AttachmentRequestItem => $record->attachmentRequest !== null
                && $this->isPartOf($record->attachmentRequest, $user),

            $record instanceof ProjectRequirementSubmission => $this->hasStep([(string) $record->id], $me),

            $record instanceof SafetyRecord => (string) $record->assigned_user_id === $me,

            $record instanceof File => $record->users()->where('user_id', $me)->exists()
                || ($record->employee_global_id !== null
                    && (string) $record->employee_global_id === (string) $user->global_company_user_id),

            // The papers that people upload themselves. The company adds the contract and the job offer.
            $record instanceof CustomMedia => ($record->model instanceof CompanyUser || $record->model instanceof User)
                && $this->isMe($record->model, $user),

            $record instanceof LeaveRequest || $record instanceof AdvanceRequest => (string) $record->user_id === $me
                || $this->hasStep([(string) $record->id], $me),

            default => false,
        };
    }

    private function approvesRecord(Model $record, User $user): bool
    {
        $me = (string) $user->id;

        return match (true) {
            $record instanceof EmployeeTaskRequest => $this->approves($record, $me),
            $record instanceof ProjectNotification => $this->hasStep([(string) $record->id], $me)
                || ($record->employeeTask !== null && $this->approves($record->employeeTask, $me)),
            default => $this->hasStep([(string) $record->getKey()], $me),
        };
    }

    /** The user is asked to approve the task, or one of the requests about it, now. */
    private function approves(EmployeeTaskRequest $task, string $me): bool
    {
        if ($this->hasStep([(string) $task->id], $me)) {
            return true;
        }

        $stepIds = [$task->current_procedure_step_id];
        foreach (['extensionRequests', 'approvalRequests', 'startRequests', 'endRequests'] as $requests) {
            array_push($stepIds, ...$task->{$requests}()->where('status', 'pending')->pluck('current_procedure_step_id')->all());
        }

        $context = $task->project_id ? ['project_id' => $task->project_id] : [];

        return ProcedureSettingStep::query()->whereIn('id', array_unique(array_filter($stepIds)))->get()->contains(
            fn (ProcedureSettingStep $step) => in_array($me, $this->approvers->resolveUsersForStep($step, (string) $task->user_id, $context), true)
                || $step->actionTakers()->where('user_id', $me)->exists()
        );
    }

    /** @param  list<string>  $recordIds */
    private function hasStep(array $recordIds, string $me): bool
    {
        return ProcessStep::query()
            ->whereHas('process', fn (Builder $process) => $process->whereIn('processable_id', $recordIds))
            ->where(fn (Builder $step) => $step
                ->where('assigned_user_id', $me)
                ->orWhereJsonContains('authorized_user_ids', $me))
            ->exists();
    }

    private function isMe(CompanyUser|User $owner, User $user): bool
    {
        return $owner instanceof User
            ? (string) $owner->id === (string) $user->id
            : (string) $owner->global_id === (string) $user->global_company_user_id;
    }
}

<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Access;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\ArchiveLibrary\File\Models\File;
use Modules\ArchiveLibrary\Folder\Models\Folder;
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
        'share', 'procedure', 'media', 'file', 'folder',
    ];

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

        $records = $this->find($kind, $request);
        $projectIds = array_map(fn (Model $record) => $this->projectOf($record), $records);

        return in_array(null, $projectIds, true) ? [] : array_values(array_unique($projectIds));
    }

    /**
     * The project the request names, in its route or its fields.
     *
     * @param  list<string>  $parameters
     * @return list<string>
     */
    public static function projectOfRequest(Request $request, array $parameters = ['project', 'project_id']): array
    {
        foreach ($parameters as $parameter) {
            if ($request->route()->hasParameter($parameter)) {
                return self::ids($request->route()->parameter($parameter));
            }
        }

        return self::ids($request->input('project_id'));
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

    /** The module that the record of a file belongs to: "UserInfo" for a certificate. */
    public function moduleOfFile(Request $request, User $user): ?string
    {
        $owner = ($this->find('media', $request)[0] ?? null)?->model;
        if ($owner === null || ! in_array($owner->getAttribute('company_id'), [null, $user->company_id], true)) {
            return null;
        }

        return explode('\\', $owner::class)[1] ?? null;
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
            'attachment-item' => [AttachmentRequestItem::query(), $request->input('item_id')],
            'submission' => [ProjectRequirementSubmission::query(), $id('submission')],
            'safety' => [SafetyRecord::query(), $id()],
            'project-employee' => [ProjectEmployee::query(), $id()],
            'share' => [ResourceShare::query(), $id() ?? $request->input('share_id')],
            'procedure' => [ProcedureSetting::query(), $id() ?? $id('procedureSettingId') ?? $request->input('ids')],
            'media' => [CustomMedia::query(), $id()],
            'file' => [File::query(), $id() ?? $request->input('file_ids') ?? $request->input('ids')],
            'folder' => [Folder::query(), $id()
                ?? $request->input('folder_id') ?? $request->input('parent_id')],
            default => throw new InvalidArgumentException("Unknown record [{$kind}] in an access rule."),
        };

        $ids = self::ids($ids);
        // A project can belong to another company that shares it, so the rule decides and not the company scope.
        $records = $ids === [] ? [] : $query->withoutGlobalScopes()->whereKey($ids)->get()->all();

        return count($records) === count($ids) ? $records : [];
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
            default => $record->getAttribute('project_id'),
        };

        return $projectId === null ? null : (string) $projectId;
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

            $record instanceof CustomMedia => $this->isOfMine($record->model, $user),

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

    /** A paper of the user's own profile. */
    private function isOfMine(?Model $owner, User $user): bool
    {
        if ($owner === null) {
            return false;
        }

        $mine = array_filter([(string) $user->id, (string) $user->global_company_user_id]);

        return in_array((string) $owner->getKey(), $mine, true)
            || in_array((string) $owner->getAttribute('user_id'), $mine, true)
            || in_array((string) $owner->getAttribute('global_id'), $mine, true);
    }
}

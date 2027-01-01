<?php

declare(strict_types=1);

namespace Modules\ProcedureSetting\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\ProcedureSetting\Models\ProcedureSetting;
use Modules\ProcedureSetting\Models\ProcedureSettingStep;
use Modules\Project\ProjectManagement\Models\ProjectProcedureSetting;

/**
 * Persists drag-and-drop ordering of procedure stages (procedure_settings.sort_order)
 * and of the steps inside a stage (procedure_setting_steps.step_order).
 *
 * Only the order columns change. Row ids never change, so process steps already
 * created from a template (they reference template_step_id) keep pointing at the
 * same step. Requests handled by the Process module are unaffected (they walk a
 * snapshot taken when they were created). The legacy employee-task flows resolve
 * the next step live by step_order, so reordering steps is refused while one of
 * them is waiting on a step of the stage (it could skip or repeat an approval).
 */
class ProcedureReorderService
{
    /**
     * @param  list<string>  $orderedIds  Stage ids in their new order (all must share the same parent).
     * @return list<ProcedureSetting>
     */
    public function reorderStages(array $orderedIds): array
    {
        $orderedIds = $this->assertUniqueIds($orderedIds);

        return DB::transaction(function () use ($orderedIds) {
            $stages = $this->stagesQuery(false)->whereIn('id', $orderedIds)->get();

            if ($stages->count() !== count($orderedIds)) {
                // Project procedures belong to the project's owner company, not the current tenant.
                $stages = $this->stagesQuery(true)
                    ->whereIn('id', $orderedIds)
                    ->where('type', ProjectProcedureSetting::PROCEDURE_TYPE)
                    ->get();
            }

            if ($stages->count() !== count($orderedIds)) {
                throw ValidationException::withMessages(['ids' => ['Some stages were not found.']]);
            }

            if ($stages->pluck('parent_id')->unique()->count() > 1 || $stages->pluck('company_id')->unique()->count() > 1) {
                throw ValidationException::withMessages(['ids' => ['Stages must belong to the same parent.']]);
            }

            $first = $stages->first();
            $siblings = $this->stagesQuery(true)
                ->where('company_id', $first->company_id)
                ->when(
                    $first->parent_id === null,
                    static fn ($q) => $q->whereNull('parent_id'),
                    static fn ($q) => $q->where('parent_id', $first->parent_id),
                )
                // The procedures of other projects keep their own order
                ->when(
                    $first->type === ProjectProcedureSetting::PROCEDURE_TYPE && $first->parent_id === null,
                    static fn ($q) => $q->whereIn('id', ProjectProcedureSetting::query()->withoutGlobalScopes()->select('procedure_setting_id')
                        ->whereIn('project_id', ProjectProcedureSetting::query()->withoutGlobalScopes()->select('project_id')
                            ->whereIn('procedure_setting_id', $orderedIds))),
                )
                ->when($first->work_flow_id !== null, static fn ($q) => $q->where('work_flow_id', $first->work_flow_id))
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get(['id']);

            $final = array_merge(
                $orderedIds,
                $siblings->pluck('id')->map(fn ($id) => (string) $id)->reject(fn ($id) => in_array($id, $orderedIds, true))->values()->all(),
            );

            foreach ($final as $index => $id) {
                $this->stagesQuery(true)->where('id', $id)->update(['sort_order' => $index + 1]);
            }

            return $this->stagesQuery(true)->whereIn('id', $final)->orderBy('sort_order')->get()->all();
        });
    }

    /**
     * @param  list<int|string>  $orderedIds  Step ids in their new order (all must belong to the stage).
     * @return list<ProcedureSettingStep>
     */
    public function reorderSteps(string $procedureSettingId, array $orderedIds): array
    {
        $orderedIds = array_map('intval', $this->assertUniqueIds($orderedIds));

        return DB::transaction(function () use ($procedureSettingId, $orderedIds) {
            $ownerCompanyId = ProcedureSetting::withoutGlobalScopes()
                ->where('id', $procedureSettingId)
                ->where('type', ProjectProcedureSetting::PROCEDURE_TYPE)
                ->value('company_id');

            $query = fn () => $ownerCompanyId !== null
                ? ProcedureSettingStep::withoutGlobalScopes()->where('company_id', $ownerCompanyId)
                : ProcedureSettingStep::query();

            $steps = $query()
                ->where('procedure_setting_id', $procedureSettingId)
                ->orderByRaw('(step_order IS NULL) ASC')
                ->orderBy('step_order')
                ->orderBy('id')
                ->get(['id']);

            $existing = $steps->pluck('id')->map(fn ($id) => (int) $id)->all();
            $unknown = array_diff($orderedIds, $existing);
            if ($unknown !== []) {
                throw ValidationException::withMessages(['ids' => ['Some steps do not belong to this stage.']]);
            }

            $this->assertNoLegacyRequestInFlight($existing);

            $final = array_merge($orderedIds, array_values(array_diff($existing, $orderedIds)));

            foreach ($final as $index => $id) {
                $query()->where('procedure_setting_id', $procedureSettingId)->where('id', $id)->update(['step_order' => $index + 1]);
            }

            return $query()
                ->where('procedure_setting_id', $procedureSettingId)
                ->orderBy('step_order')
                ->get()
                ->all();
        });
    }

    /**
     * @param  list<int>  $stepIds
     */
    private function assertNoLegacyRequestInFlight(array $stepIds): void
    {
        $tables = [
            'employee_task_requests',
            'employee_task_approval_requests',
            'employee_task_extension_requests',
            'employee_task_end_requests',
            'employee_task_start_requests',
        ];

        foreach ($tables as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'current_procedure_step_id')) {
                continue;
            }

            if (DB::table($table)->whereIn('current_procedure_step_id', $stepIds)->exists()) {
                throw ValidationException::withMessages([
                    'ids' => ['Cannot reorder steps while requests are waiting on one of them. Finish or cancel those requests first.'],
                ]);
            }
        }
    }

    private function stagesQuery(bool $withoutScopes)
    {
        return $withoutScopes ? ProcedureSetting::withoutGlobalScopes() : ProcedureSetting::query();
    }

    /**
     * @param  array<int, int|string>  $ids
     * @return array<int, string>
     */
    private function assertUniqueIds(array $ids): array
    {
        $ids = array_values(array_map('strval', $ids));
        if ($ids === [] || count($ids) !== count(array_unique($ids))) {
            throw ValidationException::withMessages(['ids' => ['ids must be a non-empty list without duplicates.']]);
        }

        return $ids;
    }
}

<?php

declare(strict_types=1);

namespace Modules\Assistant\Tools;

use App\Support\Permission\PermissionCheck;
use Modules\Assistant\Contracts\Tidies;
use Modules\Assistant\Contracts\Tool;
use Modules\Assistant\DTO\ToolResult;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Services\EmployeeScope;
use Modules\Assistant\Support\Day;
use Modules\Assistant\Support\Words;
use Modules\EmployeeTask\Enums\EmployeeTaskStatus;
use Modules\EmployeeTask\Models\EmployeeTaskRequest;
use Modules\RoleAndPermission\Enums\Permission;

class SearchTasksTool implements Tidies, Tool
{
    public function __construct(
        private readonly EmployeeScope $employees,
        private readonly PermissionCheck $permissions,
    ) {}

    public function name(): string
    {
        return 'search_tasks';
    }

    public function description(): string
    {
        return 'يبحث في مهام الموظفين ومهام المستخدم نفسه، ويرجع عددها وعنوان كل مهمة وصاحبها وحالتها.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'employee_name' => ['type' => 'string', 'description' => 'اسم صاحب المهمة، أو me لو المستخدم يقصد نفسه (عندي، مهامي)'],
                'day' => ['type' => 'string', 'description' => 'يوم المهمة: today أو yesterday أو tomorrow أو تاريخ بصيغة YYYY-MM-DD'],
                'status' => ['type' => 'string', 'enum' => EmployeeTaskStatus::values(), 'description' => 'pending = في انتظار الاعتماد، approved = معتمدة لم تبدأ، in_progress = جارية، paused = متوقفة مؤقتاً، completed = مكتملة'],
            ],
            'required' => [],
        ];
    }

    public function rules(): array
    {
        return [
            'employee_name' => ['nullable', 'string', 'max:100'],
            'day' => ['nullable', 'string', Day::rule(['today', 'yesterday', 'tomorrow'])],
            'status' => ['nullable', 'in:'.implode(',', EmployeeTaskStatus::values())],
        ];
    }

    /** "What tasks do I have tomorrow" is not everybody's. */
    public function tidy(array $arguments, Viewer $viewer, string $question): array
    {
        $isMine = preg_match('/\s(ورايا|وراي|عليا|مطلوب مني|مهامي|تاسكاتي|my tasks|do i have|for me)\s/u', ' '.preg_replace('/[^\p{L}\p{N}]+/u', ' ', Words::plain($question)).' ') === 1;

        $words = ' '.preg_replace('/[^\p{L}\p{N}]+/u', ' ', Words::plain($question)).' ';
        // "The tasks that are still being done" are not the ones that wait.
        $arguments = match (true) {
            preg_match('/\s(خلصت|خلصانه|اتقفلت|اتقفلوا|منتهيه|المنتهيه|completed|finished)\s/u', $words) === 1 => [...$arguments, 'status' => 'completed'],
            preg_match('/\s(لسه )?(بتتعمل|بيتعمل|شغالين عليها|جاريه|الجاريه|in progress)\s/u', $words) === 1 => [...$arguments, 'status' => 'in_progress'],
            default => $arguments,
        };

        return ($isMine && blank($arguments['employee_name'] ?? null)) || Words::meanTheUser($arguments['employee_name'] ?? null) ? [...$arguments, 'employee_name' => 'me'] : $arguments;
    }

    public function permissions(array $arguments): array
    {
        return [[Permission::EMPLOYEE_TASK_LIST(), Permission::EMPLOYEE_TASK_ADMIN_LIST()]];
    }

    public function fields(): array
    {
        return ['title' => false, 'employee' => true, 'day' => false, 'status' => false];
    }

    public function heading(array $arguments, ToolResult $result): string
    {
        return __('assistant.heading.tasks', ['total' => $result->total]);
    }

    public function line(array $row): string
    {
        return Words::join([$row['title'], $row['employee'], $row['day'], __("assistant.status.{$row['status']}")]);
    }

    public function run(array $arguments, Viewer $viewer): ToolResult
    {
        $employee = $arguments['employee_name'] ?? null;
        $seesOthers = $this->permissions->allowsAny([Permission::EMPLOYEE_TASK_ADMIN_LIST()]);
        $onlyMine = ! $seesOthers || Words::meanTheUser($employee);

        $query = EmployeeTaskRequest::query()->where('company_id', $viewer->user->company_id);
        $onlyMine
            ? $query->where('user_id', (string) $viewer->user->id)
            : $query->whereIn('user_id', $this->employees->query($viewer, ['name' => $employee])->select('users.id'));

        $query
            ->when($arguments['status'] ?? null, fn ($tasks, $status) => $tasks->where('status', $status))
            ->when($arguments['day'] ?? null, fn ($tasks, $day) => $tasks->whereDate('task_date', Day::resolve($day)));
        $total = $query->count();

        $rows = $query
            ->with('user:id,name,company_id')
            ->orderByDesc('task_date')
            ->limit(config('assistant.max_rows'))
            ->get()
            ->map(fn (EmployeeTaskRequest $task) => [
                'title' => $task->title,
                'employee' => $task->user?->name,
                'day' => substr((string) $task->getRawOriginal('task_date'), 0, 10) ?: null,
                'status' => $task->getRawOriginal('status'),
            ])
            ->all();

        return new ToolResult($total, $rows, note: $seesOthers ? null : 'own_tasks');
    }
}

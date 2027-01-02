<?php

declare(strict_types=1);

namespace Modules\Assistant\Tools;

use Illuminate\Support\Arr;
use Modules\Assistant\Contracts\Tidies;
use Modules\Assistant\Contracts\Tool;
use Modules\Assistant\DTO\ToolResult;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Services\EmployeeScope;
use Modules\Assistant\Support\Day;
use Modules\Assistant\Support\Words;
use Modules\Attendance\Models\LeaveRequest;
use Modules\RoleAndPermission\Enums\Permission;

class GetLeavesTool implements Tidies, Tool
{
    private const STATUSES = [
        LeaveRequest::STATUS_PENDING, LeaveRequest::STATUS_APPROVED,
        LeaveRequest::STATUS_REJECTED, LeaveRequest::STATUS_CANCELLED,
    ];

    private const SAID = [
        LeaveRequest::STATUS_CANCELLED => 'ملغي|ملغا|اتلغ|cancel',
        LeaveRequest::STATUS_REJECTED => 'مرفوض|اترفض|اتقال (ليها|عليها|لهم|ليهم) لا|rejected|declined|refused',
        LeaveRequest::STATUS_PENDING => 'معلق|متعلق|مستني|منتظر|لسه|محدش|pending|waiting',
        LeaveRequest::STATUS_APPROVED => 'موافق عليها|مقبول|معتمد|اتوافق|اتقبل|approved',
    ];

    public function __construct(private readonly EmployeeScope $employees) {}

    public function name(): string
    {
        return 'get_leaves';
    }

    public function description(): string
    {
        return 'يرجع طلبات إجازات الموظفين. من في إجازة في يوم معين: أرسل day مع status=approved. لو السؤال لم يذكر يوماً فلا ترسل day.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'day' => ['type' => 'string', 'description' => 'الإجازات التي تشمل هذا اليوم: today أو yesterday أو tomorrow أو تاريخ بصيغة YYYY-MM-DD'],
                'employee_name' => ['type' => 'string', 'description' => 'لو السؤال عن موظف معين'],
                'status' => ['type' => 'string', 'enum' => self::STATUSES, 'description' => 'pending = في انتظار الموافقة'],
            ],
            'required' => [],
        ];
    }

    public function rules(): array
    {
        return [
            'day' => ['nullable', 'string', Day::rule(['today', 'yesterday', 'tomorrow'])],
            'employee_name' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:'.implode(',', self::STATUSES)],
        ];
    }

    /**
     * "The leave requests that were refused": the model looks among the kinds of leave. Null when that is what
     * was asked for.
     *
     * @return array<string, string>|null what to look for here instead
     */
    public static function meantBy(string $question): ?array
    {
        $words = ' '.preg_replace('/[^\p{L}\p{N}]+/u', ' ', Words::plain($question)).' ';
        if (! preg_match('/^(?!.*(سياس|policy|policies|types?|categor|فئ|فءات|انواع|نوع|رسمي|تصنيف|رصيد|عطل)).*\s((ال)?(اجازات|طلب(ات)? (ال)?اجازه)|leave requests?|leaves)\s/u', $words)) {
            return null;
        }
        $status = Arr::first(array_keys(self::SAID), fn (string $status) => preg_match('/'.self::SAID[$status].'/u', $words) === 1);

        return $status === null ? [] : ['status' => $status];
    }

    public static function isOnOne(string $question): bool
    {
        return preg_match('/\s((واخد|واخده|ماخد|ماخده|في|اخد|اخدت) (ال)?|ب)(اجازه|عطله)\s|\son (leave|vacation)\s/u', ' '.preg_replace('/[^\p{L}\p{N}]+/u', ' ', Words::plain($question)).' ') === 1;
    }

    /** "Which request was approved": not the ones that wait. */
    public function tidy(array $arguments, Viewer $viewer, string $question): array
    {
        return [...$arguments, ...self::meantBy($question) ?? []];
    }

    public function permissions(array $arguments): array
    {
        return [[Permission::LEAVE_REQUEST_LIST()]];
    }

    public function fields(): array
    {
        return ['name' => true, 'leave' => false, 'from' => false, 'to' => false, 'days' => false, 'status' => false];
    }

    public function heading(array $arguments, ToolResult $result): string
    {
        $day = $result->summary['day'] ?? null;
        $key = match (true) {
            $day === null => 'leaves',
            ($arguments['status'] ?? null) === LeaveRequest::STATUS_APPROVED => 'on_leave',
            default => 'leaves_on',
        };

        return __("assistant.heading.{$key}", ['total' => $result->total, 'day' => $day === null ? null : Day::forPeople($day)]);
    }

    public function line(array $row): string
    {
        return Words::join([
            $row['name'], $row['leave'],
            __('assistant.period', ['from' => $row['from'], 'to' => $row['to']]),
            __("assistant.status.{$row['status']}"),
        ]);
    }

    public function run(array $arguments, Viewer $viewer): ToolResult
    {
        $day = isset($arguments['day']) ? Day::resolve($arguments['day']) : null;
        $people = $this->employees->query($viewer, ['name' => $arguments['employee_name'] ?? null]);

        $query = LeaveRequest::query()
            ->where('company_id', $viewer->user->company_id)
            ->whereIn('user_id', $people->select('users.id'))
            ->when($arguments['status'] ?? null, fn ($leaves, $status) => $leaves->where('status', $status))
            ->when($day, fn ($leaves) => $leaves->whereDate('start_date', '<=', $day)->whereDate('end_date', '>=', $day));
        $total = $query->count();

        $rows = $query
            ->with(['user:id,name,company_id', 'leavePolicy'])
            ->orderByDesc('start_date')
            ->limit(config('assistant.max_rows'))
            ->get()
            ->map(fn (LeaveRequest $leave) => [
                'name' => $leave->user?->name,
                'leave' => $leave->leavePolicy?->name,
                'from' => $leave->start_date?->toDateString(),
                'to' => $leave->end_date?->toDateString(),
                'days' => $leave->total_days,
                'status' => $leave->status,
            ])
            ->all();

        return new ToolResult($total, $rows, $day === null ? [] : ['day' => $day]);
    }
}

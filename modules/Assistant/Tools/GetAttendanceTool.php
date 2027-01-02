<?php

declare(strict_types=1);

namespace Modules\Assistant\Tools;

use Carbon\CarbonImmutable;
use Modules\Assistant\Contracts\Tidies;
use Modules\Assistant\Contracts\Tool;
use Modules\Assistant\DTO\ToolResult;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Services\EmployeeScope;
use Modules\Assistant\Support\Day;
use Modules\Assistant\Support\Franco;
use Modules\Assistant\Support\Words;
use Modules\Attendance\Models\Attendance;
use Modules\RoleAndPermission\Enums\Permission;

class GetAttendanceTool implements Tidies, Tool
{
    public function __construct(private readonly EmployeeScope $employees) {}

    public function name(): string
    {
        return 'get_attendance';
    }

    public function description(): string
    {
        return 'يرجع حضور الموظفين في يوم واحد: من حضر ومن تأخر ومن غاب.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'day' => ['type' => 'string', 'description' => 'اكتب today لليوم (النهاردة)، أو yesterday لأمس (امبارح)، أو تاريخ بصيغة YYYY-MM-DD'],
                'employee_name' => ['type' => 'string', 'description' => 'لو السؤال عن موظف معين'],
                'status' => ['type' => 'string', 'enum' => ['present', 'late', 'absent', 'holiday'], 'description' => 'لو السؤال عن حالة معينة: من حضر وكم حضر present، ومن غاب absent. من سأل هل فلان حضر لا ترسل الحالة'],
            ],
            'required' => ['day'],
        ];
    }

    public function rules(): array
    {
        return [
            'day' => ['required', 'string', Day::rule(['today', 'yesterday'])],
            'employee_name' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:present,late,absent,holiday'],
        ];
    }

    public function permissions(array $arguments): array
    {
        return [[Permission::EMPLOYEE_ATTENDANCE_VIEW()]];
    }

    public function fields(): array
    {
        return ['name' => true, 'job_title' => true, 'attendance' => true, 'branch' => false, 'clock_in' => false];
    }

    public function heading(array $arguments, ToolResult $result): string
    {
        $day = Day::forPeople($result->summary['day']);
        if (isset($arguments['status'])) {
            return __("assistant.heading.{$arguments['status']}", ['day' => $day, 'total' => $result->total]);
        }
        $counts = collect($result->summary['counts'])
            ->map(fn (int $count, string $status) => __("assistant.attendance.{$status}").' '.$count);

        return __('assistant.heading.attendance', ['day' => $day, 'counts' => $counts->isEmpty() ? 0 : Words::join($counts->all())]);
    }

    public function line(array $row): string
    {
        return Words::join([
            $row['name'], $row['branch'],
            __("assistant.attendance.{$row['attendance']}"),
        ]);
    }

    /** "On 16 December", said in January: nobody has come in on a day that is still to come. */
    /**
     * "Badr, did he come to work today?": the model looks up who he is. Null when it is not about a day at work.
     *
     * @return array<string, string>|null what to look for here instead
     */
    public static function meantBy(string $question): ?array
    {
        $words = ' '.preg_replace('/[^\p{L}\p{N}\/-]+/u', ' ', Words::plain(Franco::read($question) ?? $question)).' ';
        if (! preg_match('/\s(داوم|داومت|بصم|بصمت|حضر|حضرت|غايب|غايبه|غاب|غابت|باين|باينه|متاخر|متاخره|اتاخر|اتاخرت|اجا|اجت|(كان|كانت) (موجود|موجوده)|نزلت? (ال)?(شغل|دوام)|جه|جت|جا|مبانش|مظهرش|مجاش|مجتش|مجوش|ما (جاش|حضر|حضرش|جه|اجا)|محضرش|معطل|سجلت? (ال)?حضور|وصل بعد|(دخل|دخلت|وصل|وصلت) (ال)?(شركه|شغل|مكتب|دوام))\s/u', $words)) {
            return null;
        }
        $day = match (true) {
            preg_match('/\s(امبارح|انبارح|مبارح|امس|البارحه|البارح|yesterday)\s/u', $words) === 1 => 'yesterday',
            preg_match('/\s(النهارده|انهارده|اليوم|هلق|هسه|الحين|دلوقتي|today)\s/u', $words) === 1 => 'today',
            default => null,
        };

        return $day === null ? null : ['day' => $day];
    }

    public function tidy(array $arguments, Viewer $viewer, string $question): array
    {
        // "How was attendance today, who was late": the last of the two counts.
        if (in_array($arguments['status'] ?? null, [null, '', 'present', 'late'], true) && blank($arguments['employee_name'] ?? null)) {
            $who = ' '.preg_replace('/[^\p{L}\p{N}]+/u', ' ', Words::plain(Franco::read($question) ?? $question)).' ';
            $status = array_keys(array_filter([
                'late' => preg_match('/\s(مين|منو|مينو|منهو|شكون|who)\s(\S+\s)?(جا )?(متاخر\p{L}*|اتاخر\p{L}*|تاخر\p{L}*|late|(جا |جه )?معطل|(وصل|جه|جا|بصم) بعد (ال)?(معاد|ميعاد|موعد))\s/u', $who),
                'absent' => preg_match('/\s(مين|منو|مينو|منهو|شكون|who)\s(\S+\s)?(غايب\p{L}*|غاب\p{L}*|absent|مبانش|مظهرش|مجاش|مزوغ|كان مزوغ|(ما )?(جاش|حضر|حضرش))\s|\s(الناس|اللي)\s(\S+\s){0,4}و?(مجتش|مجوش|محضروش|مجاش)\s/u', $who),
            ]));
            $arguments = count($status) === 1 ? [...$arguments, 'status' => $status[0]] : $arguments;
        }

        $day = Day::resolve($arguments['day']);
        $isLongAgo = $day < Day::today()->subYear()->toDateString();
        // "24 November": the last one, and not one of years ago that nobody wrote.
        if ($isLongAgo && ! preg_match('/20\d\d|سن[هة]|عام|year/u', Words::plain($question))) {
            $last = CarbonImmutable::parse($day)->setYear(Day::today()->year);
            $arguments['day'] = $day = ($last > Day::today() ? $last->subYearNoOverflow() : $last)->toDateString();
        }

        return $day > Day::today()->toDateString() && ! in_array($arguments['day'], Day::COMING, true)
            ? [...$arguments, 'day' => CarbonImmutable::parse($day)->subYearNoOverflow()->toDateString()] : $arguments;
    }

    public function run(array $arguments, Viewer $viewer): ToolResult
    {
        $today = Day::today()->toDateString();
        $day = Day::resolve($arguments['day']);

        $people = $this->employees->query($viewer, ['name' => $arguments['employee_name'] ?? null]);

        // One day can hold several rows for one person (one per shift).
        $records = Attendance::query()
            ->where('company_id', $viewer->user->company_id)
            ->where('business_date', $day)
            ->whereIn('user_id', $people->select('users.id'))
            ->with(['user:id,name,company_id,global_company_user_id', 'user.userProfessionalData.jobTitle', 'user.userProfessionalData.branch:id,name'])
            ->orderBy('clock_in_time')
            ->get(['id', 'user_id', 'company_id', 'clock_in_time', 'is_late', 'is_absent', 'is_holiday'])
            ->groupBy(fn (Attendance $record) => (string) $record->user_id)
            ->map(fn ($shifts) => [
                'name' => $shifts->first()->user?->name,
                'job_title' => $shifts->first()->user?->userProfessionalData?->jobTitle?->name,
                'branch' => $shifts->first()->user?->userProfessionalData?->branch?->name,
                'attendance' => $this->statusOf($shifts),
            ]);

        $counts = $records->countBy('attendance');
        $asked = $arguments['status'] ?? null;
        $shown = $records->when($asked, fn ($rows) => $rows->where('attendance', $asked))->sortBy('name')->values();

        return new ToolResult(
            $shown->count(),
            $shown->take(config('assistant.max_rows'))->all(),
            [
                'day' => $day,
                'counts' => $counts->all(),
            ],
            $day === $today ? 'day_not_over' : null,
        );
    }

    /** Same order as the attendance screen: one attended shift makes the day attended. */
    private function statusOf($shifts): string
    {
        $attended = $shifts->filter(fn (Attendance $shift) => ! $shift->is_absent && ! $shift->is_holiday && $shift->clock_in_time);

        return match (true) {
            $attended->contains(fn (Attendance $shift) => (bool) $shift->is_late) => 'late',
            $attended->isNotEmpty() => 'present',
            $shifts->contains(fn (Attendance $shift) => (bool) $shift->is_holiday) => 'holiday',
            $shifts->contains(fn (Attendance $shift) => (bool) $shift->is_absent) => 'absent',
            default => 'not_recorded_yet',
        };
    }
}

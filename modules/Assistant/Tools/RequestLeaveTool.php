<?php

declare(strict_types=1);

namespace Modules\Assistant\Tools;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Modules\Assistant\Contracts\Tidies;
use Modules\Assistant\Contracts\WriteTool;
use Modules\Assistant\DTO\Proposal;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Exceptions\NotReady;
use Modules\Assistant\Support\Day;
use Modules\Assistant\Support\Picker;
use Modules\Assistant\Support\Words;
use Modules\Attendance\Models\LeaveRequest;
use Modules\Leave\LeaveRequest\DTO\CreateLeaveRequestDTO;
use Modules\Leave\LeaveRequest\Exceptions\LeaveRequestRefused;
use Modules\Leave\LeaveRequest\Requests\CreateLeaveRequestRequest;
use Modules\Leave\LeaveRequest\Services\LeaveRequestService;
use Modules\Leave\LeaveRequest\Services\UserLeavePolicyService;
use Modules\User\Models\User;

class RequestLeaveTool implements Tidies, WriteTool
{
    public function __construct(
        private readonly LeaveRequestService $leaves,
        private readonly UserLeavePolicyService $policies,
    ) {}

    public function name(): string
    {
        return 'request_leave';
    }

    public function title(array $arguments): string
    {
        return __('assistant.action.request_leave');
    }

    public function description(): string
    {
        return 'يجهز طلب إجازة للمستخدم نفسه فقط، لا لغيره. استدعها حتى لو المعروف اليوم فقط، وهي تسأل عن الناقص.';
    }

    public function parameters(): array
    {
        $day = 'today أو tomorrow أو اسم يوم بالإنجليزية مثل sunday أو تاريخ YYYY-MM-DD';

        return [
            'type' => 'object',
            'properties' => [
                'leave_type' => ['type' => 'string', 'description' => 'نوع الإجازة كما كتبه المستخدم'],
                'start' => ['type' => 'string', 'description' => "أول يوم: {$day}"],
                'end' => ['type' => 'string', 'description' => "آخر يوم، لو ذكره: {$day}"],
                'days' => ['type' => 'integer', 'description' => 'عدد الأيام، لو ذكره بدل آخر يوم'],
                'reason' => ['type' => 'string', 'description' => 'السبب كما كتبه المستخدم'],
            ],
            'required' => [],
        ];
    }

    public function rules(): array
    {
        return [
            'leave_type' => ['nullable', 'string', 'max:100'],
            'start' => ['nullable', 'string', Day::rule(Day::COMING)],
            'end' => ['nullable', 'string', Day::rule(Day::COMING)],
            'days' => ['nullable', 'integer', 'between:1,365'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /** "Nine days off from 14 January, quickly": the model leaves the day out now and then. */
    public function tidy(array $arguments, Viewer $viewer, string $question): array
    {
        // "باجر" is tomorrow, and no type of leave.
        if (preg_match('/(?<!بعد )(?<!عقب )(?<!\p{L})(بكره|بكرا|باكر|باجر|غدا|غدوه|tomorrow)(?!\p{L})/u', Words::plain($question), $found) && in_array($arguments['start'] ?? 'today', ['today', Day::today()->toDateString()], true)) {
            $arguments = [...$arguments, 'start' => 'tomorrow'];
        }
        if (isset($found[1]) && Words::plain($arguments['leave_type'] ?? null) === $found[1]) {
            unset($arguments['leave_type']);
        }

        return blank($arguments['start'] ?? null) && ($start = Day::in($question)) !== null ? [...$arguments, 'start' => $start] : $arguments;
    }

    public function permissions(array $arguments): ?array
    {
        return null;
    }

    public function prepare(array $arguments, Viewer $viewer, string $said): Proposal
    {
        if ($this->isForSomeoneElse($viewer, $said)) {
            throw new NotReady(__('assistant.leave.own_only'));
        }
        $assigned = collect($this->policies->listWithBalancesForUser($viewer->user))->pluck('policy')->keyBy('id');
        if ($assigned->isEmpty()) {
            throw new NotReady(__('assistant.leave.none_assigned'));
        }

        // The model fills in something where nobody gave a reason.
        if (preg_match('/^(غير (محدد|مذكور|معروف)|لم يذكر|لا يوجد|بدون|none|unknown|not .*)/u', Words::plain($arguments['reason'] ?? null))) {
            $arguments['reason'] = null;
        }

        // "Three days off for a trip", "off from tomorrow, trip": the model takes the trip for the type of leave.
        $type = $arguments['leave_type'] ?? null;
        $plain = preg_quote(Words::bare((string) $type), '/');
        $isReason = preg_match("/(عشان|علشان|بسبب|because of|for)\s+(ال)?{$plain}/u", Words::plain($said))
            || (Picker::matches($assigned->map->name, $type)->isEmpty() && ! preg_match("/(جازه|نوعها?|leave)\s+(ال)?{$plain}|{$plain}\s+leave/u", Words::plain($said)) && str_contains(Words::plain($said), Words::bare((string) $type)));
        if (filled($type) && blank($arguments['reason'] ?? null) && $isReason) {
            $arguments['reason'] = $type;
            $type = null;
        }

        $needs = [];
        $policyId = Picker::pick($assigned->map->name, $type, __('assistant.field.leave_type'), $needs);
        if (blank($arguments['start'] ?? null)) {
            $needs[] = __('assistant.leave.need_days');
        }
        if (blank($arguments['reason'] ?? null)) {
            $needs[] = __('assistant.field.reason');
        }
        if ($needs !== []) {
            throw NotReady::needs($needs);
        }

        $start = CarbonImmutable::parse(Day::resolve($arguments['start']));
        $end = match (true) {
            filled($arguments['end'] ?? null) => $this->lastDay($arguments['end'], $start),
            default => $start->addDays(($arguments['days'] ?? 1) - 1),
        };
        $payload = [
            'leave_policy_id' => (string) $policyId,
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'reason' => $arguments['reason'],
        ];

        try {
            $checked = $this->leaves->check($viewer->user, $this->dto($payload));
        } catch (LeaveRequestRefused $e) {
            throw new NotReady(__("assistant.leave.refused.{$e->rule}", $e->details));
        }

        $balance = $this->policies->balanceFor($viewer->user, $checked['policy'], $start->year);

        return new Proposal([
            ['label' => __('assistant.field.leave_type'), 'value' => $checked['policy']->name],
            ['label' => __('assistant.field.from'), 'value' => Day::forPeople($payload['start_date'], true)],
            ['label' => __('assistant.field.to'), 'value' => Day::forPeople($payload['end_date'], true)],
            ['label' => __('assistant.field.days'), 'value' => (string) $checked['total_days']],
            ['label' => __('assistant.field.balance'), 'value' => (string) $balance['available_days']],
            ['label' => __('assistant.field.reason'), 'value' => $payload['reason']],
        ], [...$payload, 'total_days' => $checked['total_days']]);
    }

    public function execute(array $payload, Viewer $viewer): string
    {
        Validator::make($payload, (new CreateLeaveRequestRequest)->rules())->validate();
        $leave = $this->leaves->create($viewer->user, $this->dto($payload));

        return __($leave->status === LeaveRequest::STATUS_APPROVED ? 'assistant.leave.approved' : 'assistant.leave.sent');
    }

    /**
     * "Request leave for Sami": the model makes it one of the user's own. A name after the reason
     * ("because of Sami's wedding") is part of the reason.
     */
    private function isForSomeoneElse(Viewer $viewer, string $said): bool
    {
        $request = preg_split('/\s(عشان|علشان|بسبب|لان|لاني|because)\s/u', Words::plain(Str::afterLast($said, "\n")))[0];
        preg_match_all('/(?<=^|\s)ل\s?(?:ال)?(?:موظفه? |زميلي |زميلتي )?(\p{L}{3,})/u', $request, $for);
        preg_match_all('/(?:اجازه|for) (?:for )?(\p{L}{3,})/u', $request, $next);
        // "Fatma is taking today off": hers, and not the user's.
        $words = [...$for[1], ...$next[1], Str::before(trim($request), ' ')];
        $isNamed = fn (string $name) => in_array(Str::before(Words::plain($name), ' '), $words, true);

        return $words !== [] && ! $isNamed($viewer->user->name)
            && User::query()->where('company_id', $viewer->user->company_id)->pluck('name')->contains($isNamed);
    }

    /** "From tomorrow to Sunday" is the Sunday after that start, not the Sunday after today. */
    private function lastDay(string $day, CarbonImmutable $start): CarbonImmutable
    {
        $end = CarbonImmutable::parse(Day::resolve($day));

        return $end->lt($start) && ! preg_match('/^\d/', $day) ? $start->next($day) : $end;
    }

    /** @param  array<string, mixed>  $payload */
    private function dto(array $payload): CreateLeaveRequestDTO
    {
        return new CreateLeaveRequestDTO($payload['leave_policy_id'], $payload['start_date'], $payload['end_date'], $payload['reason']);
    }
}

<?php

declare(strict_types=1);

namespace Modules\Assistant\Tools;

use Illuminate\Support\Arr;
use Modules\Assistant\Contracts\Tidies;
use Modules\Assistant\Contracts\Tool;
use Modules\Assistant\DTO\ToolResult;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Services\EmployeeScope;
use Modules\Assistant\Support\Words;
use Modules\RoleAndPermission\Enums\Permission;
use Modules\User\Models\User;

class SearchEmployeesTool implements Tidies, Tool
{
    /** Up to here it shows how to reach them too. */
    private const DESCRIBED = 3;

    public function __construct(private readonly EmployeeScope $employees) {}

    public function name(): string
    {
        return 'search_employees';
    }

    public function description(): string
    {
        return 'يبحث في موظفي الشركة ويرجع عددهم وأسماءهم. استخدمه لأي سؤال عن موظف أو عن عدد الموظفين، لا لتعديل موظف. يرجع جواله وإيميله أيضاً.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'description' => 'اسم الموظف أو جزء منه'],
                'branch' => ['type' => 'string', 'description' => 'اسم الفرع أو جزء منه'],
                'job_title' => ['type' => 'string', 'description' => 'المسمى الوظيفي أو جزء منه'],
                'status' => ['type' => 'string', 'enum' => ['active', 'inactive'], 'description' => 'لا ترسله إلا لو المستخدم طلب النشطين أو الموقوفين'],
            ],
            'required' => [],
        ];
    }

    public function rules(): array
    {
        return [
            'name' => ['nullable', 'string', 'max:100'],
            'branch' => ['nullable', 'string', 'max:100'],
            'job_title' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:active,inactive'],
        ];
    }

    public function permissions(array $arguments): array
    {
        return [$this->employees->permissions('LIST', Permission::USER_LIST())];
    }

    public function fields(): array
    {
        return ['name' => true, 'job_title' => true, 'status' => false, 'branch' => false, 'phone' => false, 'email' => false];
    }

    public function heading(array $arguments, ToolResult $result): string
    {
        return __('assistant.heading.employees', ['total' => $result->total]);
    }

    public function line(array $row): string
    {
        return Words::join([
            $row['name'], $row['job_title'], $row['branch'],
            $row['status'] === 'inactive' ? __('assistant.status.inactive') : null,
            $row['phone'] ?? null, $row['email'] ?? null,
        ]);
    }

    /** "Number Badr Alenezi" as a name: the words before it are not his. */
    public function tidy(array $arguments, Viewer $viewer, string $question): array
    {
        // "What does Yusuf Haddad work as": his name for a job title.
        $title = $arguments['job_title'] ?? null;
        if (filled($title) && blank($arguments['name'] ?? null) && str_contains(trim($title), ' ') && $this->employees->query($viewer, ['name' => $title])->exists()) {
            $arguments = [...Arr::except($arguments, 'job_title'), 'name' => $title];
        }
        // "The accountants in the branch of Dammam": one of the two gets lost.
        if (filled($arguments['job_title'] ?? null) && blank($arguments['branch'] ?? null) && preg_match('/\sفرع\s(?!ايه|مين|كام|ايش)(\p{L}{3,})/u', ' '.Words::plain($question), $found)) {
            $arguments['branch'] = Words::asWritten($found[1], $question);
        }
        $words = preg_split('/\s+/u', trim((string) ($arguments['name'] ?? '')), -1, PREG_SPLIT_NO_EMPTY);
        for ($at = 0; $at < min(3, count($words) - 1); $at++) {
            $name = implode(' ', array_slice($words, $at));
            if ($this->employees->query($viewer, ['name' => $name])->exists()) {
                return [...$arguments, 'name' => $name];
            }
        }

        // "telephone ra2ed el salem", read with other letters by the model: by the sound of what was written.
        $written = preg_match('/\p{Arabic}/u', $question) ? [] : preg_split('/\s+/u', trim($question), -1, PREG_SPLIT_NO_EMPTY);
        foreach ($words === [] ? [] : [4, 3, 2] as $length) {
            for ($at = 0; $at + $length <= count($written); $at++) {
                $name = implode(' ', array_slice($written, $at, $length));
                if ($this->employees->query($viewer, ['name' => $name])->count() === 1) {
                    return [...$arguments, 'name' => $name];
                }
            }
        }

        return $arguments;
    }

    public function run(array $arguments, Viewer $viewer): ToolResult
    {
        $query = $this->employees->query($viewer, $arguments);
        $total = $query->count();

        $rows = $query
            ->with([
                'userProfessionalData.jobTitle',
                'userProfessionalData.branch:id,name',
                ...$this->employees->withCompanyRow(),
            ])
            ->orderBy('name')
            ->limit(config('assistant.max_rows'))
            ->get()
            ->map(fn (User $user) => [
                'name' => $user->name,
                'job_title' => $user->userProfessionalData?->jobTitle?->name,
                'branch' => $user->userProfessionalData?->branch?->name,
                'status' => $this->employees->statusOf($user),
                // The employees screen has both in its table.
                ...($total <= self::DESCRIBED ? ['phone' => $user->phone, 'email' => $user->email] : []),
            ])
            ->all();

        return new ToolResult($total, $rows);
    }
}

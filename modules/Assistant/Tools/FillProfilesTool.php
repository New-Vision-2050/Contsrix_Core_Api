<?php

declare(strict_types=1);

namespace Modules\Assistant\Tools;

use Modules\Assistant\Contracts\WriteTool;
use Modules\Assistant\DTO\Proposal;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Exceptions\NotReady;
use Modules\Assistant\Models\Import;
use Modules\Assistant\Profiles\Employees;
use Modules\Assistant\Profiles\Filler;
use Modules\Assistant\Profiles\Sections;
use Modules\Assistant\Services\ImportService;
use Modules\User\Models\User;
use Throwable;

/** Fills employees' profiles from the files that the user uploaded to the chat. */
class FillProfilesTool implements WriteTool
{
    public function __construct(
        private readonly Sections $sections,
        private readonly Employees $employees,
        private readonly Filler $filler,
        private readonly ImportService $imports,
    ) {}

    public function name(): string
    {
        return 'fill_profiles';
    }

    public function title(array $arguments): string
    {
        return __('assistant_profile.title');
    }

    public function description(): string
    {
        return 'يملأ الملف الشخصي للموظفين من ملف رفعه المستخدم في المحادثة. تُستدعى لما يجيب المستخدم ملف مين، أو يطلب ترك قسم من غير حفظ.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'employee' => ['type' => 'string', 'description' => 'اسم صاحب الملف كما كتبه المستخدم'],
                'without' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => array_keys($this->sections->all())], 'description' => 'أقسام طلب المستخدم عدم حفظها'],
            ],
            'required' => [],
        ];
    }

    public function rules(): array
    {
        return [
            // The server writes it. Whatever the model says about it is replaced.
            'import' => ['nullable', 'uuid'],
            'employee' => ['nullable', 'string', 'max:150'],
            'without' => ['nullable', 'array'],
            'without.*' => ['string', 'in:'.implode(',', array_keys($this->sections->all()))],
        ];
    }

    /** It depends on the section and on the employee, so prepare() asks for each of them. */
    public function permissions(array $arguments): ?array
    {
        return null;
    }

    public function prepare(array $arguments, Viewer $viewer, string $said): Proposal
    {
        $import = Import::query()->where('user_id', $viewer->user->id)->whereKey($arguments['import'] ?? null)->first();
        $people = $import?->content['people'] ?? [];
        $notes = $import?->content['notes'] ?? [];
        if ($people === []) {
            throw new NotReady(implode("\n", $import?->content === null ? [__('assistant_profile.no_file')] : [__('assistant_profile.nothing_found'), ...$notes]));
        }

        $employees = $this->employees->for($viewer);
        $groups = $requests = $refused = $seen = [];
        $fields = 0;
        foreach ($people as $person) {
            $name = (string) ($person['data']['personal']['name'] ?? '');
            try {
                $employee = $this->whose($person, count($people) === 1, $employees, $arguments['employee'] ?? null, $said);
                throw_if(isset($seen[(string) $employee->id]), new NotReady(__('assistant_profile.twice', ['name' => $employee->name])));
            } catch (NotReady $e) {
                $groups[] = ['title' => ($name ?: __('assistant_profile.no_name_title'))." ({$person['source']})", 'lines' => [], 'notes' => [$e->getMessage()]];

                continue;
            }
            $seen[(string) $employee->id] = true;

            // The user may have named somebody else than the file does.
            $isAlike = $name === '' || ! preg_match('/\p{Arabic}/u', $name) || Employees::isAlike($name, (string) $employee->name);
            if (! $isAlike) {
                unset($person['data']['personal']['name']);
            }

            $filled = $this->filler->fill($employee, $person['data'], $person['said'], $viewer, $arguments['without'] ?? []);
            if ($filled['refused'] !== []) {
                $refused[] = $employee->id.': '.implode(', ', $filled['refused']);
                $filled['notes'][] = __('assistant_profile.refused', ['sections' => implode('، ', $filled['refused'])]);
            }
            if ($filled['requests'] === [] && $filled['notes'] === []) {
                $filled['notes'][] = __('assistant_profile.complete');
            }
            if (! $isAlike) {
                array_unshift($filled['notes'], __('assistant_profile.name_differs', ['name' => $name]));
            }
            $groups[] = ['title' => "{$employee->name} ({$person['source']})", 'lines' => $filled['lines'], 'notes' => $filled['notes']];
            $fields += count($filled['lines']);
            if ($filled['requests'] !== []) {
                $requests[] = ['name' => $employee->name, 'id' => (string) $employee->id, 'requests' => $filled['requests'], 'was' => array_column($filled['lines'], 'before')];
            }
        }

        if ($requests === []) {
            throw new NotReady(implode("\n", [
                ...(count($groups) === 1 ? [] : [__('assistant_profile.nothing_to_save')]),
                ...array_map(fn (array $group) => count($groups) === 1 ? implode("\n", $group['notes']) : "{$group['title']}: ".implode(' ', $group['notes']), array_slice($groups, 0, 15)),
                ...$notes,
            ]), refused: $refused);
        }

        return new Proposal([
            ['label' => __('assistant_profile.employees'), 'value' => (string) count($requests)],
            ['label' => __('assistant_profile.values'), 'value' => (string) $fields],
            ...(count($groups) === count($requests) ? [] : [['label' => __('assistant_profile.skipped'), 'value' => (string) (count($groups) - count($requests))]]),
        ], ['import' => $import->id, 'employees' => $requests], implode("\n", $notes) ?: null, $groups, $refused);
    }

    public function execute(array $payload, Viewer $viewer): string
    {
        $saved = $left = 0;
        $failed = [];
        $until = microtime(true) + config('assistant.import.save_seconds');
        foreach ($payload['employees'] as $employee) {
            if (microtime(true) > $until) {
                $left++;

                continue;
            }
            foreach ($employee['requests'] as $request) {
                try {
                    $this->filler->save($request['to'], $request['params']);
                    $saved++;
                } catch (Throwable $e) {
                    if (! $e instanceof NotReady) {
                        report($e);
                    }
                    $failed[] = "{$employee['name']}، {$this->filler->label($request['section'])}".($e instanceof NotReady ? ": {$e->getMessage()}" : '');
                }
            }
        }
        throw_if($saved === 0, new NotReady(__('assistant_profile.none_saved')));
        $this->imports->forget(Import::query()->findOrFail($payload['import']));

        return implode("\n", array_filter([
            $failed === []
                ? __('assistant_profile.done', ['count' => count($payload['employees']) - $left])
                : __('assistant_profile.done_in_part', ['failed' => implode(' | ', array_slice($failed, 0, 5)), 'count' => count($failed)]),
            $left === 0 ? null : __('assistant_profile.left', ['count' => $left]),
        ]));
    }

    /**
     * @param  array<string, mixed>  $person
     *
     * @throws NotReady
     */
    private function whose(array $person, bool $isOnly, Employees $employees, ?string $named, string $said): User
    {
        // The user says whose file it is. In a table of many each row has to say it.
        if ($isOnly) {
            $employee = filled($named) ? $employees->named($named) : $employees->mentionedIn($said);
            if ($employee !== null) {
                $owner = $employees->ownerOf($person['data']);
                throw_if($owner !== null && ! $owner->is($employee), new NotReady(__('assistant_profile.of_another', ['owner' => $owner?->name, 'name' => $employee->name])));

                return $employee;
            }
        }

        try {
            return $employees->of($person['data']);
        } catch (NotReady $e) {
            throw $isOnly ? new NotReady($e->getMessage()."\n".__('assistant_profile.whose')) : $e;
        }
    }
}

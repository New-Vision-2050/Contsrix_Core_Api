<?php

declare(strict_types=1);

namespace Modules\Assistant\Profiles;

use App\Support\Permission\PermissionCheck;
use Illuminate\Support\Collection;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Exceptions\NotReady;
use Modules\Assistant\Services\EmployeeScope;
use Modules\RoleAndPermission\Enums\Permission;
use Modules\User\Models\User;
use Modules\UserInfo\Contactinfo\Models\ContactInfo;

/**
 * Whose data is it? A number that belongs to one person decides, then the name. Only among the employees
 * whose profiles this user may edit: everybody else is as unknown as someone who does not exist.
 */
class Employees
{
    /** Each of them belongs to one person. */
    private const KEYS = ['identity' => 'identity.number', 'passport' => 'passport.number', 'job_code' => Columns::JOB_CODE, 'email' => 'contact.email', 'phone' => 'contact.phone'];

    /** @var Collection<string, array{user: User, name: string, keys: array<string, string>}> */
    private Collection $known;

    public function __construct(
        private readonly EmployeeScope $scope,
        private readonly PermissionCheck $permissions,
    ) {}

    /** @return static for one user. Who they may edit is read once. */
    public function for(Viewer $viewer): static
    {
        $employees = clone $this;
        $mayEditOthers = $this->permissions->allowsAny($this->scope->permissions('UPDATE', Permission::USER_UPDATE()));
        $users = $mayEditOthers
            ? $this->scope->query($viewer)->with(['companyUser' => fn ($person) => $person->without('users'), 'userProfessionalData'])->get()
            : User::query()->whereKey($viewer->user->id)->get();
        $contacts = ContactInfo::query()->where('company_id', $viewer->user->company_id)
            ->whereIn('global_id', $users->pluck('global_company_user_id'))->get(['global_id', 'email', 'phone'])->keyBy('global_id');

        $employees->known = $users->mapWithKeys(fn (User $user) => [(string) $user->id => [
            'user' => $user,
            'name' => Values::flat((string) $user->name),
            'keys' => array_map(self::key(...), [
                'identity' => (string) $user->companyUser?->identity,
                'passport' => (string) $user->companyUser?->passport,
                'job_code' => (string) $user->userProfessionalData?->job_code,
                'email' => (string) ($contacts[$user->global_company_user_id]->email ?? $user->email),
                'phone' => self::phone((string) ($contacts[$user->global_company_user_id]->phone ?? $user->phone)),
            ]),
        ]]);

        return $employees;
    }

    /**
     * @param  array<string, array<string, mixed>>  $data  one person, by section
     *
     * @throws NotReady when it is nobody, or can be two people
     */
    public function of(array $data): User
    {
        $owner = $this->ownerOf($data);
        if ($owner !== null) {
            return $owner;
        }

        $user = $this->named((string) ($data['personal']['name'] ?? ''));
        $identity = self::key((string) ($data['identity']['number'] ?? ''));
        $known = $this->known[(string) $user->id]['keys']['identity'];
        // Two people can have one name.
        throw_if($identity !== '' && $known !== '' && $identity !== $known, new NotReady(__('assistant_profile.other_identity', ['name' => $user->name])));

        return $user;
    }

    /**
     * The employee who already has one of these numbers.
     *
     * @param  array<string, array<string, mixed>>  $data
     *
     * @throws NotReady when they are of two people
     */
    public function ownerOf(array $data): ?User
    {
        $found = [];
        foreach (self::KEYS as $key => $field) {
            [$section, $name] = explode('.', $field);
            $value = self::key((string) ($data[$section][$name] ?? ''));
            $value = $key === 'phone' ? self::phone($value) : $value;
            $owners = $value === '' ? collect() : $this->known->filter(fn (array $one) => $one['keys'][$key] === $value);
            if ($owners->count() === 1) {
                $found[$key] = $owners->keys()->first();
            }
        }

        if (count(array_unique($found)) > 1) {
            throw new NotReady(__('assistant_profile.two_people', ['names' => $this->names(array_unique($found))]));
        }

        return $found === [] ? null : $this->known[reset($found)]['user'];
    }

    /** @throws NotReady */
    public function named(string $name): User
    {
        $wanted = self::words($name);
        throw_if($wanted === [], new NotReady(__('assistant_profile.no_name')));

        $exact = $this->known->filter(fn (array $one) => $one['name'] === implode(' ', $wanted));
        $found = $exact->isNotEmpty() ? $exact : $this->known->filter(fn (array $one) => self::isAlike($one['name'], $name));

        return match ($found->count()) {
            1 => $found->first()['user'],
            0 => throw new NotReady(__('assistant_profile.unknown', ['name' => $name])),
            default => throw new NotReady(__('assistant_profile.several', ['name' => $name, 'names' => $this->names($found->keys()->all())])),
        };
    }

    /** The one employee whose name is somewhere in what the user wrote. */
    public function mentionedIn(string $said): ?User
    {
        $said = self::words($said);
        $found = $this->known->filter(fn (array $one) => count($words = self::words($one['name'])) > 1 && array_diff($words, $said) === []);

        return $found->count() === 1 ? $found->first()['user'] : null;
    }

    /** "سامي الحربي" and "سامي محمد الحربي" can be one person. "سامي" alone can be anybody. */
    public static function isAlike(string $one, string $other): bool
    {
        [$one, $other] = [self::words($one), self::words($other)];

        return min(count($one), count($other)) > 1 && (array_diff($one, $other) === [] || array_diff($other, $one) === []);
    }

    /** @param  array<string>  $ids */
    private function names(array $ids): string
    {
        return implode('، ', array_map(fn (string $id) => $this->known[$id]['user']->name, array_slice($ids, 0, 5)));
    }

    /** @return list<string> */
    private static function words(string $name): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', Values::flat($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    private static function key(string $value): string
    {
        return Values::isEmpty($value) ? '' : preg_replace('/[\s\-]+/u', '', Values::flat($value));
    }

    /** "+966 50…", "00966 50…" and "050…" */
    private static function phone(string $value): string
    {
        $digits = preg_replace('/\D/', '', $value);

        return strlen($digits) < 8 ? '' : substr($digits, -9);
    }
}

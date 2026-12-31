<?php

declare(strict_types=1);

namespace Modules\Assistant\Services;

use App\Exceptions\CustomException;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Enums\TurnStatus;
use Modules\Assistant\Models\Turn;
use Modules\Company\CompanyCore\Models\Domain;
use Modules\Company\ManagementHierarchy\Models\UserCanAccessManagementHierarchy;
use Modules\User\Models\User;

/**
 * Who has the assistant, how much of it, and which branches they see.
 */
class AssistantAccess
{
    public function isOpenFor(User $user): bool
    {
        return config('assistant.enabled')
            && filled(config('assistant.service_secret'))
            && $this->companyHasIt($user);
    }

    /** The setting lists company ids or company domains, or * for all of them. */
    private function companyHasIt(User $user): bool
    {
        $companies = config('assistant.companies');

        return in_array('*', $companies, true)
            || in_array((string) $user->company_id, $companies, true)
            || Domain::query()->where('company_id', $user->company_id)->whereIn('domain', $companies)->exists();
    }

    public function remainingToday(User $user): int
    {
        $used = Turn::query()->where('user_id', $user->id)->where('created_at', '>=', now()->startOfDay())->count();

        return max(0, config('assistant.daily_turns_per_user') - $used);
    }

    public function assertCanStart(User $user): void
    {
        if (! $this->isOpenFor($user)) {
            // Not 403: the dashboard signs the user out on that.
            throw new CustomException('المساعد غير متاح لحسابك.', 404);
        }

        if ($this->remainingToday($user) === 0) {
            throw new CustomException('وصلت للحد اليومي لأسئلة المساعد. جرّب بكرة.', 429);
        }

        // For all companies together: the bill is one bill.
        $spent = (float) Turn::query()->withoutTenancy()->where('created_at', '>=', now()->startOfMonth())->sum('cost_usd');
        if ($spent >= config('assistant.monthly_cost_limit_usd')) {
            throw new CustomException('المساعد وصل لحد التكلفة الشهري.', 429);
        }

        $busy = Turn::query()->where('user_id', $user->id)
            ->where('status', TurnStatus::RUNNING)->where('expires_at', '>', now())->exists();
        if ($busy) {
            throw new CustomException('المساعد لسه بيرد على سؤالك اللي فات.', 409);
        }
    }

    public function viewer(User $user, string $provider): Viewer
    {
        return new Viewer($user, $this->branchIds($user), $provider !== 'local');
    }

    /** @return list<string>|null null = every branch */
    private function branchIds(User $user): ?array
    {
        if ($user->is_owner || $user->hasRole('super-admin')) {
            return null;
        }

        return UserCanAccessManagementHierarchy::query()
            ->where('user_id', $user->id)
            ->pluck('management_hierarchy_id')
            ->push($user->professionalData?->branch_id)
            ->filter()
            ->map(fn ($id) => (string) $id)
            ->unique()
            ->values()
            ->all();
    }
}

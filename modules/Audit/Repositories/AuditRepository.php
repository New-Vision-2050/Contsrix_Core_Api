<?php

declare(strict_types=1);

namespace Modules\Audit\Repositories;

use BasePackage\Shared\Repositories\BaseRepository;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Ramsey\Uuid\UuidInterface;
use Modules\Audit\Models\Audit;

/**
 * @property Audit $model
 * @method Audit findOneOrFail($id)
 * @method Audit findOneByOrFail(array $data)
 */
class AuditRepository extends BaseRepository
{
    public function __construct(Audit $model)
    {
        parent::__construct($model);
    }

    public function getAuditList(?int $page, ?int $perPage = 10): Collection
    {
        return $this->paginatedList([], $page, $perPage);
    }

    public function groupedBy()
    {
        $limit = (int) (request()->has('limit') ? request()->limit : 10);
        $limit = max(1, min($limit, 500));
        $user = auth()->user();
        $seesEveryone = $this->canSeeEveryonesActivity($user);

        $hasUserFilter = !$seesEveryone || (request()->has('user_id') && request()->user_id != "");
        $hasTypeFilter = request()->has('type') && request()->type != null && request()->type != "";

        $query = Audit::query();
        // Index hints are MySQL/MariaDB syntax; other drivers (e.g. sqlite in tests) skip this optimization.
        if (!$hasUserFilter && in_array($query->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            // Without a user filter MySQL drove the tenant scope's EXISTS from users into the
            // user_id indexes, then sorted every audit of the company (TEXT columns included)
            // by id: ~10s on production. Walk an index in id order instead and stop after $limit
            // rows: (event, id) when filtering by type (rare events like "deleted" took 2.4s on
            // the primary key), otherwise the primary key.
            $query->forceIndex($hasTypeFilter ? 'audits_event_id_index' : 'PRIMARY');
        }

        $audits = $query
            ->with('user:id,name,email')
            ->orderByDesc('id')
            ->whereNotIn('auditable_type', [
                'Modules\\Attendance\\Models\\Attendance',
                'Modules\\Attendance\\Models\\AppliedAttendanceConstraint',
            ])
            ->when(request()->has('user_id') && request()->user_id != "", function ($q) {
                $q->where('user_id', request()->user_id);
            })
            ->when(request()->has('type') && request()->type != null && request()->type != "", function ($q) {
                $q->where('event', request()->type);
            })
            ->when(!$seesEveryone, function ($q) use ($user) {
                $q->where('user_id', $user->id);
            })
            ->when(request()->has('time_from') && request()->time_from != null && request()->time_from != "", function ($q) {
                $q->whereDate('created_at', '>=', request()->time_from);
            })
            ->when(request()->has('time_to') && request()->time_to != null && request()->time_to != "", function ($q) {
                $q->whereDate('created_at', '<=', request()->time_to);
            })
            // The page shows no pagination, so skip paginate()'s COUNT(*) over the whole audits table.
            ->limit($limit)
            ->get();

        $this->preloadAuditables($audits);

        return $audits->groupBy(fn($pv) => $pv->created_at->format('Y-m-d'));
    }

    /**
     * Load the audited entities with one query per type instead of one find() per row.
     * AuditPresenter reads them from the "preloadedAuditable" relation.
     */
    private function preloadAuditables(Collection $audits): void
    {
        foreach ($audits->groupBy('auditable_type') as $type => $group) {
            if (!$this->isEloquentModel($type)) {
                continue;
            }

            try {
                $instance = new $type();
                $keyName = $instance->getKeyName();
                $entities = $type::query()
                    ->whereIn($keyName, $group->pluck('auditable_id')->unique()->values()->all())
                    ->get()
                    ->keyBy(fn(Model $entity) => (string) ($entity->getAttributes()[$keyName] ?? $entity->getKey()));
            } catch (\Throwable $e) {
                // Leave these rows to the presenter's own per-row lookup.
                report($e);
                continue;
            }

            foreach ($group as $audit) {
                $audit->setRelation('preloadedAuditable', $entities->get((string) $audit->auditable_id));
            }
        }
    }

    /**
     * Super admins, admins and the company owner see everyone's activity; others only their own.
     */
    private function canSeeEveryonesActivity($user): bool
    {
        return $user->hasRole("super-admin") || $user->hasRole("admin") || (bool) $user->is_owner;
    }

    private function isEloquentModel(string $class): bool
    {
        try {
            return class_exists($class) && is_subclass_of($class, Model::class);
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    public function getAudit(UuidInterface $id): Audit
    {
        return $this->findOneByOrFail([
            'id' => $id->toString(),
        ]);
    }

    public function createAudit(array $data): Audit
    {
        return $this->create($data);
    }

    public function updateAudit(UuidInterface $id, array $data): bool
    {
        return $this->update($id, $data);
    }

    public function deleteAudit(UuidInterface $id): bool
    {
        return $this->delete($id);
    }
}

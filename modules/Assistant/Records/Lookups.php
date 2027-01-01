<?php

declare(strict_types=1);

namespace Modules\Assistant\Records;

use Illuminate\Database\Eloquent\Model;
use Locale;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Exceptions\NotReady;
use Modules\Assistant\Services\EmployeeScope;
use Modules\Company\ManagementHierarchy\Models\ManagementHierarchy;
use Modules\Country\Models\City;
use Modules\Country\Models\Country;
use Modules\User\Models\User;

/** Lookups that several screens share. */
class Lookups
{
    public function __construct(private readonly EmployeeScope $employees) {}

    /**
     * Records of the viewer's own company.
     *
     * @param  class-string<Model>  $model
     * @param  array<string, mixed>  $where
     */
    public function own(string $model, string|\Closure $title = 'name', array $where = []): Lookup
    {
        return new Lookup(fn (Viewer $viewer) => $model::query()->where('company_id', $viewer->user->company_id)->where($where), $title);
    }

    /**
     * A list that is the same for every company.
     *
     * @param  class-string<Model>  $model
     */
    public function shared(string $model, string|\Closure $title = 'name'): Lookup
    {
        return new Lookup(fn () => $model::query(), $title);
    }

    public function employees(): Lookup
    {
        return new Lookup(fn (Viewer $viewer) => $this->employees->query($viewer), detail: self::aboutEmployee(...));
    }

    /** @return list<string|null> tells two people with one name apart */
    public static function aboutEmployee(User $employee): array
    {
        return [$employee->userProfessionalData?->jobTitle?->name, $employee->userProfessionalData?->branch?->name];
    }

    /** Only the branches the viewer may see. */
    public function branches(): Lookup
    {
        return $this->hierarchy('branch');
    }

    public function managements(): Lookup
    {
        return $this->hierarchy('management');
    }

    public function countries(): Lookup
    {
        return new Lookup(
            fn () => Country::query()->whereNotNull('iso2'),
            fn (Country $country) => Locale::getDisplayRegion("-{$country->iso2}", app()->getLocale()) ?: $country->name,
        );
    }

    /** Their names are English. There are 150 thousand, so only the company's own country, or the one that was named. */
    public function cities(): Lookup
    {
        return new Lookup(fn (Viewer $viewer, array $params) => City::query()
            ->where('country_id', $params['country_id'] ?? tenant('country_id')));
    }

    /** For a field that the screen fills from the city. */
    public function ofCity(string $column): \Closure
    {
        return fn (array $params) => City::query()->whereKey($params['city_id'] ?? null)->value($column);
    }

    /**
     * For records inside one another: one can't be moved into itself. The path of a tree would never end.
     *
     * @param  array<string, mixed>  $params
     */
    public function guardTree(string $action, ?Model $record, array $params): ?string
    {
        for ($above = $params['parent_id'] ?? null; $record !== null && $above !== null; $above = $record::query()->whereKey($above)->value('parent_id')) {
            throw_if((string) $above === (string) $record->getKey(), new NotReady(__('assistant_records.inside_itself')));
        }

        return null;
    }

    private function hierarchy(string $type): Lookup
    {
        return new Lookup(fn (Viewer $viewer) => ManagementHierarchy::query()
            ->where('company_id', $viewer->user->company_id)
            ->where('type', $type)
            ->when($viewer->branchIds !== null && $type === 'branch', fn ($query) => $query->whereIn('id', $viewer->branchIds)),
            detail: fn (ManagementHierarchy $place) => [ManagementHierarchy::query()->whereKey($place->parent_id)->value('name')]);
    }
}

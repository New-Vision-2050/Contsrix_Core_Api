<?php

declare(strict_types=1);

namespace Modules\Assistant\Profiles;

use Closure;
use Modules\Assistant\Records\Record;
use Modules\User\Models\User;

/** One card of the profile screen. */
final readonly class Section
{
    /**
     * @param  string  $key  also its label in assistant_profile.section
     * @param  Closure  $record  fn (User $employee): Record, with the route that saves it
     * @param  string  $permission  what the screen asks for, besides the permission of the route
     * @param  bool  $isOwn  employees may fill it for themselves, when they have the permission
     * @param  Closure|null  $isThere  fn (User $employee, array $params): bool. Only for a list: each entry is a new record
     */
    public function __construct(
        public string $key,
        private Closure $record,
        public string $permission,
        public bool $isOwn = true,
        private ?Closure $isThere = null,
    ) {}

    public function label(): string
    {
        return __("assistant_profile.section.{$this->key}");
    }

    public function isList(): bool
    {
        return $this->isThere !== null;
    }

    public function record(User $employee): Record
    {
        return ($this->record)($employee);
    }

    /** @param  array<string, mixed>  $params */
    public function isThere(User $employee, array $params): bool
    {
        return ($this->isThere)($employee, $params);
    }
}

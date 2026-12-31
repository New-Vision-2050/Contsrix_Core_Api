<?php

declare(strict_types=1);

namespace Modules\Assistant\DTO;

use Modules\User\Models\User;

/**
 * Whose eyes the assistant sees with.
 */
final readonly class Viewer
{
    /**
     * @param  list<string>|null  $branchIds  null = every branch of the company
     * @param  bool  $leavesServer  true when the answer goes to a model outside our server
     */
    public function __construct(
        public User $user,
        public ?array $branchIds,
        public bool $leavesServer,
    ) {}
}

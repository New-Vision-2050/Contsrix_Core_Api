<?php

declare(strict_types=1);

namespace Modules\Assistant\DTO;

final readonly class Proposal
{
    /**
     * @param  list<array{label: string, value: string, before?: string}>  $lines  the card
     * @param  array<string, mixed>  $payload  exactly what will be done, with what it replaces
     * @param  string|null  $warning  a side effect the user must know before confirming
     * @param  list<array{title: string, lines: list<array<string, string>>, notes: list<string>}>  $groups  one for each record, when it changes several
     * @param  list<string>  $refused  what was left out because the user has no permission for it, for our log
     */
    public function __construct(
        public array $lines,
        public array $payload,
        public ?string $warning = null,
        public array $groups = [],
        public array $refused = [],
    ) {}

    public function fingerprint(): string
    {
        return hash('sha256', json_encode($this->payload, JSON_THROW_ON_ERROR));
    }
}

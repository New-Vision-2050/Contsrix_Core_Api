<?php

declare(strict_types=1);

namespace Modules\Assistant\DTO;

final readonly class Proposal
{
    /**
     * @param  list<array{label: string, value: string, before?: string}>  $lines  the card
     * @param  array<string, mixed>  $payload  exactly what will be done, with what it replaces
     * @param  string|null  $warning  a side effect the user must know before confirming
     */
    public function __construct(
        public array $lines,
        public array $payload,
        public ?string $warning = null,
    ) {}

    public function fingerprint(): string
    {
        return hash('sha256', json_encode($this->payload, JSON_THROW_ON_ERROR));
    }
}

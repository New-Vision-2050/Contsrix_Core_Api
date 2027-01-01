<?php

declare(strict_types=1);

namespace Modules\Assistant\DTO;

final readonly class ToolResult
{
    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $summary
     * @param  string|null  $note  key under assistant.note: something the reader must know
     */
    public function __construct(
        public int $total,
        public array $rows,
        public array $summary = [],
        public ?string $note = null,
    ) {}
}

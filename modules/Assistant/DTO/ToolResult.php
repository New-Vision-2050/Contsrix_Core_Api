<?php

declare(strict_types=1);

namespace Modules\Assistant\DTO;

final readonly class ToolResult
{
    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $summary
     */
    public function __construct(
        public int $total,
        public array $rows,
        public array $summary = [],
    ) {}
}

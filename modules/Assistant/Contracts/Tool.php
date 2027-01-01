<?php

declare(strict_types=1);

namespace Modules\Assistant\Contracts;

use Modules\Assistant\DTO\ToolResult;
use Modules\Assistant\DTO\Viewer;

interface Tool
{
    public function name(): string;

    /** Read by the model. */
    public function description(): string;

    /** @return array<string, mixed> JSON schema, read by the model */
    public function parameters(): array;

    /** @return array<string, mixed> Laravel rules. The schema only guides the model, these decide. */
    public function rules(): array;

    /** @return list<string> the user needs one of them, the same ones the screen asks for */
    public function permissions(): array;

    /**
     * Every field that may reach the model. A field that is not here is dropped, so a new column
     * can't leak by accident.
     *
     * @return array<string, bool> field => may it also leave our server
     */
    public function fields(): array;

    /**
     * First line of the answer the server writes itself, without the model. Writing is the slowest
     * thing the local model does.
     *
     * @param  array<string, mixed>  $arguments  validated
     */
    public function heading(array $arguments, ToolResult $result): string;

    /**
     * One row in that answer.
     *
     * @param  array<string, mixed>  $row
     */
    public function line(array $row): string;

    /** @param  array<string, mixed>  $arguments  validated */
    public function run(array $arguments, Viewer $viewer): ToolResult;
}

<?php

declare(strict_types=1);

namespace Modules\Assistant\Contracts;

/** What the model knows about a tool, and who may use it. */
interface Definition
{
    public function name(): string;

    /** Read by the model. */
    public function description(): string;

    /** @return array<string, mixed> JSON schema, read by the model */
    public function parameters(): array;

    /** @return array<string, mixed> Laravel rules. The schema only guides the model, these decide. */
    public function rules(): array;

    /**
     * @param  array<string, mixed>  $arguments  validated
     * @return list<list<string>>|null the user needs one of each list, the same ones the screen asks for.
     *                                 Null: the tool only touches the user's own data.
     */
    public function permissions(array $arguments): ?array;
}

<?php

declare(strict_types=1);

namespace Modules\Assistant\Contracts;

use Modules\Assistant\DTO\Proposal;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Exceptions\NotReady;

/**
 * Changes something, in two steps: prepare() for the card the user reads, and execute() after the
 * user confirmed that card.
 */
interface WriteTool extends Definition
{
    /**
     * What it does, over the card and in a refusal: "إضافة موظف".
     *
     * @param  array<string, mixed>  $arguments  validated
     */
    public function title(array $arguments): string;

    /**
     * Checks everything and changes nothing. It runs again after the user confirms: the change goes
     * ahead only if the payload is still the same.
     *
     * @param  array<string, mixed>  $arguments  validated
     * @param  string  $said  what the user wrote in this chat. The model may not invent contact details.
     *
     * @throws NotReady
     */
    public function prepare(array $arguments, Viewer $viewer, string $said): Proposal;

    /**
     * Through the same service and rules as the screen.
     *
     * @param  array<string, mixed>  $payload  of the proposal
     * @return string what was done, for the user
     */
    public function execute(array $payload, Viewer $viewer): string;
}

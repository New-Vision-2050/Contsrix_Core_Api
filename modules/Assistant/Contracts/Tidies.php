<?php

declare(strict_types=1);

namespace Modules\Assistant\Contracts;

use Modules\Assistant\DTO\Viewer;

/** Puts right what the model mixes up in a call, before it runs. Within what the viewer may see. */
interface Tidies
{
    /**
     * @param  array<string, mixed>  $arguments  validated
     * @param  string  $question  what the user wrote
     * @return array<string, mixed>
     */
    public function tidy(array $arguments, Viewer $viewer, string $question): array;
}

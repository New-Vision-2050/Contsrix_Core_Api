<?php

declare(strict_types=1);

namespace Modules\Assistant\Exceptions;

use RuntimeException;

/** Something is missing or not possible. The message goes to the user as it is. */
class NotReady extends RuntimeException
{
    /** @param  list<string>  $needs  everything at once, so the user answers once */
    public static function needs(array $needs): self
    {
        return new self(implode("\n- ", [__('assistant.needs'), ...$needs]));
    }
}

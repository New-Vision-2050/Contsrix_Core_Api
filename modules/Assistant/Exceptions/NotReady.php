<?php

declare(strict_types=1);

namespace Modules\Assistant\Exceptions;

use RuntimeException;

/** Something is missing or not possible. The message goes to the user as it is. */
class NotReady extends RuntimeException
{
    /** @var array<int, array{0: string|null, 1: string}> param of the request, and what is wrong with it */
    public array $problems = [];

    /** @param  list<string>  $refused  what the user has no permission for, for our log */
    public function __construct(string $message, public readonly array $refused = [])
    {
        parent::__construct($message);
    }

    /**
     * @param  list<string>  $needs  everything at once, so the user answers once
     * @param  list<string|null>  $params  what each of them is about
     */
    public static function needs(array $needs, array $params = []): self
    {
        $notReady = new self(implode("\n- ", [__('assistant.needs'), ...$needs]));
        $notReady->problems = array_map(null, array_pad($params, count($needs), null), $needs);

        return $notReady;
    }
}

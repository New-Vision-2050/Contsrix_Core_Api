<?php

declare(strict_types=1);

namespace Modules\Leave\LeaveRequest\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A leave request that the policy does not allow. The API answers 422 with the message; code that
 * words the answer itself reads the rule and its numbers.
 */
class LeaveRequestRefused extends HttpException
{
    /** @param  array<string, int|float>  $details */
    public function __construct(public readonly string $rule, string $message, public readonly array $details = [])
    {
        parent::__construct(422, $message);
    }
}

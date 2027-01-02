<?php

declare(strict_types=1);

namespace Modules\Assistant\DTO;

/** One of the requests in a message, as the model understood it. It helps to read arguments and allows nothing. */
final readonly class Asked
{
    /**
     * @param  string  $ask  in short, in the user's words
     * @param  string  $do  show, add, edit, delete or leave
     * @param  bool  $isFirst  nothing was called for it yet
     */
    public function __construct(
        public string $ask,
        public string $do,
        public bool $isFirst,
    ) {}

    public static function from(mixed $sent): ?self
    {
        return is_array($sent) && is_string($sent['ask'] ?? null) && is_string($sent['do'] ?? null)
            ? new self(mb_substr($sent['ask'], 0, 500), $sent['do'], (bool) ($sent['is_first'] ?? false)) : null;
    }

    public function changes(): bool
    {
        return in_array($this->do, ['add', 'edit', 'delete'], true);
    }
}

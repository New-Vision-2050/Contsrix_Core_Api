<?php

declare(strict_types=1);

namespace Modules\Assistant\Services;

use Carbon\Carbon;
use Modules\Assistant\DTO\Expectation;

/**
 * The chats in Resources/chats: what a user writes, and what it has to lead to. One in four starts with a
 * star. Those are kept apart: nothing is changed because of what goes wrong there, so they show if what was
 * changed helps in general.
 */
class WrittenChats
{
    /**
     * @param  string|null  $folder  null: those in Resources/chats
     * @return list<array{id: string, group: string, isKept: bool, messages: list<array{0: string, 1: Expectation, 2: string}>}>
     */
    public function all(?string $folder = null): array
    {
        $chats = [];
        $group = '';
        foreach (glob(($folder ?? dirname(__DIR__).'/Resources/chats').'/*.txt') as $file) {
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                if (str_starts_with($line, '#')) {
                    $group = trim($line, '# ');

                    continue;
                }
                [$said, $wanted] = array_map(trim(...), explode('=>', ltrim($line, '-* '), 2));
                $id = substr(md5($group.$said), 0, $folder === null ? 6 : 8);
                $said = preg_replace_callback('/\{([^}]+)\}/', fn (array $found) => Carbon::parse($found[1])->toDateString(), $said);
                $message = [$said, Expectation::read($wanted), $wanted];
                if (str_starts_with($line, ' ')) {
                    $chats[array_key_last($chats)]['messages'][] = $message;

                    continue;
                }
                $chats[] = [
                    'id' => $id,
                    'group' => $group,
                    'isKept' => str_starts_with($line, '*'),
                    'messages' => [$message],
                ];
            }
        }

        return $chats;
    }
}

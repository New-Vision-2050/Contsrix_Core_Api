<?php

declare(strict_types=1);

namespace Tests\Feature\Assistant;

use Modules\Assistant\DTO\Expectation;
use Modules\Assistant\Services\RecordCatalog;
use Modules\Assistant\Services\Toolbox;
use Modules\Assistant\Services\WrittenChats;
use Tests\TestCase;

/** The chats that assistant:examine has with the model, and how it marks them. */
class WrittenChatsTest extends TestCase
{
    public function test_the_chats_ask_only_for_what_exists(): void
    {
        config(['assistant.writes' => ['*']]);
        $chats = app(WrittenChats::class)->all();
        $this->assertGreaterThanOrEqual(250, count($chats));
        $this->assertSame(count($chats), count(array_unique(array_column($chats, 'id'))));

        $catalog = app(RecordCatalog::class);
        foreach ($chats as $chat) {
            foreach ($chat['messages'] as [$said, $expected]) {
                if ($expected->action === null) {
                    $tool = app(Toolbox::class)->find($expected->tool);
                    $this->assertTrue($tool !== null || in_array($expected->tool, ['none', 'notcard', 'unsupported'], true), $said);
                    $known = $tool === null ? ['of'] : array_keys($tool->rules());
                } else {
                    $record = $catalog->find($expected->tool);
                    $this->assertNotNull($record, $said);
                    $known = ['of', 'project', ...array_column($record->offered($expected->action), 'name'), ...array_keys($record->adder?->rules() ?? [])];
                }
                $this->assertSame([], array_diff(array_keys($expected->values), ['outcome', ...$known]), $said);
            }
        }
    }

    public function test_marks(): void
    {
        $call = fn (string $tool, array $arguments, string $outcome = 'allowed') => [['tool' => $tool, 'arguments' => $arguments, 'outcome' => $outcome]];
        $edit = $call('change_record', ['action' => 'edit', 'type' => 'client', 'name' => 'شركة الافق', 'values' => ['phone' => '+966554440000']], 'proposed');
        $marks = fn (string $line, array $calls, bool $hasCard = false) => Expectation::read($line)->missedIn($calls, $hasCard);

        $this->assertNull($marks('edit client: of=شركة الأفق; phone=0554440000; outcome=proposed', $edit));
        $this->assertSame('phone is «+966554440000» and not «0554440001»', $marks('edit client: phone=0554440001', $edit));
        $this->assertSame('called change_record edit client', $marks('delete client', $edit));
        $this->assertSame('phone is «+966554440000»', $marks('edit client: phone!', $edit));
        $this->assertSame('made a card', $marks('notcard', $edit, true));
        $this->assertSame('called get_leaves', $marks('none', $call('get_leaves', [])));
        $this->assertSame('called nothing', $marks('get_leaves', []));
        $this->assertNull($marks('get_attendance: day=today/{today}; employee_name!', $call('get_attendance', ['day' => now()->toDateString()])));
    }
}

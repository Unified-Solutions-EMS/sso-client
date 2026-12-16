<?php

namespace Unified\SsoClient\Tests\Unit\Texts;

use PHPUnit\Framework\TestCase;
use Unified\SsoClient\Texts\TextKind;

class TextKindTest extends TestCase
{
    public function test_only_shift_reminders_start_off(): void
    {
        $defaults = array_map(static fn (TextKind $kind): bool => $kind->defaultEnabled(), TextKind::cases());

        $this->assertSame([
            'shift_reminders' => false,
            'schedule_changes' => true,
            'open_shift_alerts' => true,
            'dispatch_alerts' => true,
            'agency_messages' => true,
            'scheduled_reports' => true,
            'support_updates' => true,
            'chart_mentions' => true,
        ], array_combine(array_map(static fn (TextKind $kind): string => $kind->value, TextKind::cases()), $defaults));
    }

    public function test_effective_uses_stored_choices_and_defaults_for_the_rest(): void
    {
        $map = TextKind::effective(['shift_reminders' => true, 'agency_messages' => false, 'not_a_kind' => true, 'dispatch_alerts' => 'no']);

        $this->assertTrue($map['shift_reminders']);
        $this->assertFalse($map['agency_messages']);
        $this->assertTrue($map['dispatch_alerts']);
        $this->assertArrayNotHasKey('not_a_kind', $map);
        $this->assertCount(count(TextKind::cases()), $map);
    }

    public function test_effective_reads_json_and_null(): void
    {
        $this->assertFalse(TextKind::effective('{"schedule_changes":false}')['schedule_changes']);
        $this->assertFalse(TextKind::effective(null)['shift_reminders']);
        $this->assertTrue(TextKind::effective('not json')['open_shift_alerts']);
    }

    public function test_every_kind_has_wording_without_em_dashes(): void
    {
        foreach (TextKind::catalog() as $entry) {
            $this->assertNotSame('', $entry['label']);
            $this->assertNotSame('', $entry['description']);
            $this->assertStringNotContainsString('—', $entry['label'].$entry['description']);
        }
    }
}

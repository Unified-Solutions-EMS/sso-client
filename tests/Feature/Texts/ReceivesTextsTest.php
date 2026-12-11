<?php

namespace Unified\SsoClient\Tests\Feature\Texts;

use Illuminate\Support\Facades\Schema;
use Unified\SsoClient\Tests\Stubs\Models\TextingUser;
use Unified\SsoClient\Tests\TestCase;
use Unified\SsoClient\Texts\SyncedUserColumns;
use Unified\SsoClient\Texts\TextKind;

class ReceivesTextsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        SyncedUserColumns::flushSchemaCache();
    }

    protected function tearDown(): void
    {
        SyncedUserColumns::flushSchemaCache();
        parent::tearDown();
    }

    private function person(string $email, ?array $choices): TextingUser
    {
        return TextingUser::create(['name' => $email, 'email' => $email, 'text_preferences' => $choices]);
    }

    public function test_wants_text_falls_back_to_the_default(): void
    {
        $person = $this->person('a@example.com', null);

        $this->assertFalse($person->wantsText(TextKind::ShiftReminders));
        $this->assertTrue($person->wantsText(TextKind::AgencyMessages));
    }

    public function test_wants_text_follows_the_stored_choice(): void
    {
        $person = $this->person('a@example.com', ['shift_reminders' => true, 'agency_messages' => false]);

        $person = TextingUser::query()->findOrFail($person->id);

        $this->assertTrue($person->wantsText(TextKind::ShiftReminders));
        $this->assertFalse($person->wantsText(TextKind::AgencyMessages));
        $this->assertTrue($person->wantsText(TextKind::DispatchAlerts));
    }

    public function test_scope_for_a_kind_that_starts_on_keeps_everyone_but_those_who_turned_it_off(): void
    {
        $this->person('none@example.com', null);
        $this->person('empty@example.com', []);
        $this->person('other@example.com', ['shift_reminders' => true]);
        $this->person('on@example.com', ['agency_messages' => true]);
        $this->person('off@example.com', ['agency_messages' => false]);

        $emails = TextingUser::query()->wantsText(TextKind::AgencyMessages)->orderBy('email')->pluck('email')->all();

        $this->assertSame(['empty@example.com', 'none@example.com', 'on@example.com', 'other@example.com'], $emails);
    }

    public function test_scope_for_a_kind_that_starts_off_keeps_only_those_who_turned_it_on(): void
    {
        $this->person('none@example.com', null);
        $this->person('on@example.com', ['shift_reminders' => true]);
        $this->person('off@example.com', ['shift_reminders' => false]);
        $this->person('other@example.com', ['agency_messages' => true]);

        $emails = TextingUser::query()->wantsText(TextKind::ShiftReminders)->pluck('email')->all();

        $this->assertSame(['on@example.com'], $emails);
    }

    public function test_scope_without_the_column_uses_the_defaults(): void
    {
        Schema::table('users', fn ($table) => $table->dropColumn('text_preferences'));
        SyncedUserColumns::flushSchemaCache();

        TextingUser::create(['name' => 'A', 'email' => 'a@example.com']);

        $this->assertSame(1, TextingUser::query()->wantsText(TextKind::AgencyMessages)->count());
        $this->assertSame(0, TextingUser::query()->wantsText(TextKind::ShiftReminders)->count());
    }
}

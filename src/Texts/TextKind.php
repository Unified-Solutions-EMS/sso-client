<?php

declare(strict_types=1);

namespace Unified\SsoClient\Texts;

/**
 * Every kind of text message the platform can send a person, and whether
 * the person gets it before they choose. SSO shows one switch per case in
 * My Settings and sends each person's choices to every app; an app checks
 * the person's choice (`ReceivesTexts::wantsText()`) before it texts them.
 *
 * Sign-in, verification and two-step codes are not listed: they are always
 * sent. A new kind of text is added here first, then in the app that sends
 * it. Removing or renaming a case breaks stored choices, so cases are only
 * ever added.
 */
enum TextKind: string
{
    case ShiftReminders = 'shift_reminders';
    case ScheduleChanges = 'schedule_changes';
    case OpenShiftAlerts = 'open_shift_alerts';
    case DispatchAlerts = 'dispatch_alerts';
    case AgencyMessages = 'agency_messages';
    case ScheduledReports = 'scheduled_reports';
    case SupportUpdates = 'support_updates';
    case ChartMentions = 'chart_mentions';

    public function label(): string
    {
        return match ($this) {
            self::ShiftReminders => 'Shift reminders',
            self::ScheduleChanges => 'Schedule changes',
            self::OpenShiftAlerts => 'Open shift alerts',
            self::DispatchAlerts => 'Dispatch alerts',
            self::AgencyMessages => 'Messages from your agency',
            self::ScheduledReports => 'Scheduled reports',
            self::SupportUpdates => 'Support updates',
            self::ChartMentions => 'Tagged in a chart note',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::ShiftReminders => 'A text the evening before each day you work.',
            self::ScheduleChanges => 'When you are added to or taken off a shift, a swap changes, or a new schedule is posted.',
            self::OpenShiftAlerts => 'When your agency needs someone to pick up a shift.',
            self::DispatchAlerts => 'When your unit is dispatched, reassigned or cleared.',
            self::AgencyMessages => "Texts your agency's administrators send to staff.",
            self::ScheduledReports => 'Links to reports your agency schedules for you.',
            self::SupportUpdates => 'Alerts you picked on the Support page about your requests with Unified Solutions.',
            self::ChartMentions => 'When someone tags you in a note on a chart.',
        };
    }

    /**
     * Whether the person gets this kind before they choose. Kinds the
     * platform already sent before people could choose stay on; shift
     * reminders are new and must be asked for (James, 2026-12-10).
     */
    public function defaultEnabled(): bool
    {
        return $this !== self::ShiftReminders;
    }

    /**
     * Every kind with what the person gets: their stored choice where they
     * made one, the default otherwise. Unknown keys and non-boolean values
     * in the stored map are ignored.
     *
     * @param  array<string, mixed>|string|null  $stored
     * @return array<string, bool>
     */
    public static function effective(array|string|null $stored): array
    {
        $stored = self::normalize($stored);

        $map = [];

        foreach (self::cases() as $kind) {
            $map[$kind->value] = $stored[$kind->value] ?? $kind->defaultEnabled();
        }

        return $map;
    }

    /**
     * Only the explicit, known, boolean choices in a stored map.
     *
     * @param  array<string, mixed>|string|null  $stored
     * @return array<string, bool>
     */
    public static function normalize(array|string|null $stored): array
    {
        if (is_string($stored)) {
            $stored = json_decode($stored, true);
        }

        if (! is_array($stored)) {
            return [];
        }

        $choices = [];

        foreach (self::cases() as $kind) {
            if (is_bool($stored[$kind->value] ?? null)) {
                $choices[$kind->value] = $stored[$kind->value];
            }
        }

        return $choices;
    }

    /**
     * The catalog as a list, for settings screens.
     *
     * @return list<array{kind: string, label: string, description: string, default: bool}>
     */
    public static function catalog(): array
    {
        return array_map(static fn (self $kind): array => [
            'kind' => $kind->value,
            'label' => $kind->label(),
            'description' => $kind->description(),
            'default' => $kind->defaultEnabled(),
        ], self::cases());
    }
}

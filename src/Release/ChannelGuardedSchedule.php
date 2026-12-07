<?php

declare(strict_types=1);

namespace Unified\SsoClient\Release;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Collection;
use ReflectionClass;
use ReflectionProperty;

/**
 * The app's schedule, unchanged, except that on a release channel that may
 * not schedule (ScheduleGuard) nothing is ever due: `schedule:run` (and
 * `schedule:work`, which starts `schedule:run` every minute) does nothing,
 * while `schedule:list`, `schedule:test` and anything reading `events()`
 * see every entry as before.
 *
 * Laravel's console kernel builds a plain Schedule (`new Schedule`), so the
 * package cannot choose the class. SsoServiceProvider extends the container
 * binding instead: the kernel's schedule is copied into this subclass the
 * moment it is first resolved, before any `afterResolving` callback (the
 * package's own entries, Laravel 13's `withSchedule`) or `routes/console.php`
 * can add to it, so there is only ever one instance.
 */
class ChannelGuardedSchedule extends Schedule
{
    /**
     * Every instance property of the framework's Schedule, private ones
     * included, so a property added by a later Laravel release is carried
     * over too.
     */
    public static function fromSchedule(Schedule $schedule): static
    {
        $guarded = (new ReflectionClass(static::class))->newInstanceWithoutConstructor();

        foreach (self::scheduleProperties() as $property) {
            if ($property->isInitialized($schedule)) {
                $property->setValue($guarded, $property->getValue($schedule));
            }
        }

        return $guarded;
    }

    /**
     * @param  Application  $app
     * @return Collection<int, Event>
     */
    public function dueEvents($app)
    {
        if (! ScheduleGuard::allowsSchedule()) {
            return new Collection;
        }

        return parent::dueEvents($app);
    }

    /** @return list<ReflectionProperty> */
    private static function scheduleProperties(): array
    {
        $properties = [];
        $class = new ReflectionClass(Schedule::class);

        do {
            foreach ($class->getProperties() as $property) {
                if (! $property->isStatic() && $property->getDeclaringClass()->getName() === $class->getName()) {
                    $properties[] = $property;
                }
            }
        } while ($class = $class->getParentClass());

        return $properties;
    }
}

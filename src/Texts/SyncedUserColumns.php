<?php

declare(strict_types=1);

namespace Unified\SsoClient\Texts;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Writes the person's phone number, when it was verified, and their text
 * choices onto the local user, for both the sign-in sync and the
 * `user.created` / `user.updated` webhook. Each column is optional: one the
 * app does not have is skipped, so an app that never adopted it is untouched.
 */
final class SyncedUserColumns
{
    public const PHONE_NUMBER = 'phone_number';

    public const PHONE_VERIFIED_AT = 'phone_verified_at';

    public const TEXT_PREFERENCES = 'text_preferences';

    /**
     * Keyed by "connection.table.column"; the schema is stable within a process.
     *
     * @var array<string, bool>
     */
    private static array $columnSupport = [];

    /**
     * @param  array<string, mixed>  $values  only the keys the payload carried, by column name
     */
    public static function apply(Model $user, array $values): void
    {
        $updates = [];

        foreach ($values as $column => $value) {
            if (! self::has($user, $column)) {
                continue;
            }

            $updates[$column] = match ($column) {
                self::PHONE_VERIFIED_AT => self::timestamp($value),
                self::TEXT_PREFERENCES => self::preferences($user, $value),
                default => $value,
            };
        }

        if ($updates === []) {
            return;
        }

        $user->forceFill($updates);

        if ($user->isDirty()) {
            $user->save();
        }
    }

    public static function has(Model $model, string $column): bool
    {
        $key = ($model->getConnectionName() ?? '').'.'.$model->getTable().'.'.$column;

        return self::$columnSupport[$key] ??= Schema::connection($model->getConnectionName())
            ->hasColumn($model->getTable(), $column);
    }

    public static function flushSchemaCache(): void
    {
        self::$columnSupport = [];
    }

    private static function timestamp(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Every boolean choice SSO sent, including kinds this package version
     * does not know yet, so a newer kind is right as soon as the app updates
     * the package. Anything that is not a map of booleans stores nothing.
     *
     * @return array<string, bool>|string|null
     */
    private static function preferences(Model $user, mixed $value): array|string|null
    {
        if (! is_array($value)) {
            return null;
        }

        $choices = array_filter(
            $value,
            static fn (mixed $choice, mixed $kind): bool => is_string($kind)
                && preg_match('/^[a-z0-9_]{1,64}$/', $kind) === 1
                && is_bool($choice),
            ARRAY_FILTER_USE_BOTH,
        );

        if ($choices === []) {
            return null;
        }

        ksort($choices);

        return $user->hasCast(self::TEXT_PREFERENCES) ? $choices : json_encode($choices);
    }
}

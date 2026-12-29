<?php

declare(strict_types=1);

namespace Unified\SsoClient\Staff;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Unified\SsoClient\Training\TrainingAccounts;

/**
 * Unified team accounts in an agency's lists of people (DEV-899).
 *
 * Unified staff are real members of the agencies they support, so they sit
 * in `company_user` like everyone else and keep every access they have. What
 * changes is who an agency sees: a list of the agency's people (a users
 * page, a picker, a roster, a recipient list, a count) leaves Unified team
 * accounts out, so an administrator sees only their own people.
 *
 * Who counts (James, 2026-12-28): anyone holding a staff role in SSO
 * (`users.staff_roles`), or signing in with a Unified email address (the
 * billing services team work in agency data before they hold a staff role).
 *
 * Where it does not apply: inside one of Unified's own agencies
 * (`companies.is_internal`, mirrored from SSO), where everyone is shown.
 * That is how our team tests, and Unified Billing's people are its staff.
 *
 * This is a rule for lists only. It never decides access: sign-in,
 * membership, roles, `/admin` and impersonation still go through
 * `isStaff()` / `hasStaffRole()` and the membership tables.
 */
class UnifiedTeam
{
    /** `companies.is_internal`, written by the sign-in sync and company events. */
    public const INTERNAL_COLUMN = 'is_internal';

    public const STAFF_ROLES_COLUMN = 'staff_roles';

    /** @var list<string> */
    public const EMAIL_DOMAINS = ['unified-solutions.io', 'cloudpcr.net'];

    private const MISSING_COLUMN_RECHECK_SECONDS = 60;

    /** @var array<string, true> */
    private static array $columnPresent = [];

    /** @var array<string, int> */
    private static array $columnMissingAt = [];

    /**
     * Leave Unified team accounts out of a query over users, unless the
     * agency is one of Unified's own. Pass null for the agency to always
     * leave them out.
     *
     * Works on an Eloquent or a base query; `$usersTable` is the table or
     * alias the users rows carry in that query.
     *
     * @template TQuery of Builder|EloquentBuilder<*>
     *
     * @param  TQuery  $query
     * @param  Model|int|string|null  $company  the local company, or its local id
     * @return TQuery
     */
    public static function exclude(Builder|EloquentBuilder $query, Model|int|string|null $company, string $usersTable = 'users'): Builder|EloquentBuilder
    {
        if ($company !== null && self::isInternalAgency($company)) {
            return $query;
        }

        $staffRoles = $usersTable.'.'.self::STAFF_ROLES_COLUMN;
        $email = $usersTable.'.email';

        return $query
            ->where(fn ($q) => $q->whereNull($staffRoles)->orWhereJsonLength($staffRoles, 0))
            ->where(function ($q) use ($email): void {
                $q->whereNull($email)->orWhere(function ($notInternal) use ($email): void {
                    foreach (self::EMAIL_DOMAINS as $domain) {
                        $notInternal->where($email, 'not like', '%@'.$domain);
                    }
                });
            });
    }

    /**
     * Whether one loaded user is a Unified team account.
     */
    public static function isTeamAccount(Model $user): bool
    {
        return self::slugs($user->getAttribute(self::STAFF_ROLES_COLUMN)) !== []
            || self::isInternalEmail($user->getAttribute('email'));
    }

    /**
     * Whether a loaded user is left out of this agency's lists of people.
     *
     * @param  Model|int|string|null  $company  the local company, or its local id
     */
    public static function isHiddenIn(Model $user, Model|int|string|null $company): bool
    {
        if (! self::isTeamAccount($user)) {
            return false;
        }

        return $company === null || ! self::isInternalAgency($company);
    }

    public static function isInternalEmail(mixed $email): bool
    {
        if (! is_string($email)) {
            return false;
        }

        $domain = strtolower(trim(substr(strrchr($email, '@') ?: '', 1)));

        return in_array($domain, self::EMAIL_DOMAINS, true);
    }

    /**
     * Whether a local company is one of Unified's own agencies. False before
     * the package migration has run, so nothing is shown that was hidden.
     *
     * @param  Model|int|string|null  $company  the local company, or its local id
     */
    public static function isInternalAgency(Model|int|string|null $company): bool
    {
        if ($company === null || $company === '') {
            return false;
        }

        if ($company instanceof Model) {
            if (array_key_exists(self::INTERNAL_COLUMN, $company->getAttributes())) {
                return (bool) $company->getAttribute(self::INTERNAL_COLUMN);
            }

            if (! $company->exists) {
                return false;
            }

            $model = $company::class;
            $company = $company->getKey();
        } else {
            $model = TrainingAccounts::companyModel();
        }

        if (! class_exists($model) || ! self::tableHasColumn((new $model)->getTable(), self::INTERNAL_COLUMN)) {
            return false;
        }

        return (bool) $model::query()->whereKey($company)->value(self::INTERNAL_COLUMN);
    }

    /**
     * The change, if any, a company block from SSO asks of a local company
     * row: `[is_internal => bool]` or `[]`. `/api/user` sends `isInternal`,
     * webhook company blocks send `is_internal`; a block without either
     * leaves the stored value alone.
     *
     * @param  array<string, mixed>  $companyData
     * @return array<string, bool>
     */
    public static function companyUpdatesFor(Model $company, array $companyData): array
    {
        $value = null;

        foreach ([self::INTERNAL_COLUMN, 'isInternal'] as $key) {
            if (array_key_exists($key, $companyData) && (is_bool($companyData[$key]) || is_int($companyData[$key]))) {
                $value = (bool) $companyData[$key];
                break;
            }
        }

        if ($value === null || ! self::tableHasColumn($company->getTable(), self::INTERNAL_COLUMN)) {
            return [];
        }

        return (bool) $company->getAttribute(self::INTERNAL_COLUMN) === $value ? [] : [self::INTERNAL_COLUMN => $value];
    }

    /**
     * The staff roles a webhook user block states, or null when it does not
     * say. SSO sends `staff_roles` (slugs) beside `is_staff`; a block from
     * an older SSO carries only the boolean, which can clear the mark but
     * cannot name the roles.
     *
     * @param  array<string, mixed>  $userData
     * @return list<string>|null
     */
    public static function staffRolesFromUserBlock(array $userData): ?array
    {
        if (is_array($userData[self::STAFF_ROLES_COLUMN] ?? null)) {
            return self::slugs($userData[self::STAFF_ROLES_COLUMN]);
        }

        if (($userData['is_staff'] ?? null) === false) {
            return [];
        }

        return null;
    }

    /**
     * Whether storing these staff roles would change the user's row. A row
     * that has never been written (null) differs from "no roles", so it is
     * settled as an empty list once.
     *
     * @param  array<int, mixed>  $staffRoles
     */
    public static function staffRolesDiffer(Model $user, array $staffRoles): bool
    {
        $stored = $user->getAttribute(self::STAFF_ROLES_COLUMN);

        return $stored === null || self::slugs($stored) !== self::slugs($staffRoles);
    }

    /**
     * Store a user's staff roles. Returns whether the row changed.
     *
     * @param  array<int, mixed>  $staffRoles
     */
    public static function writeStaffRoles(Model $user, array $staffRoles): bool
    {
        if (! self::tableHasColumn($user->getTable(), self::STAFF_ROLES_COLUMN) || ! self::staffRolesDiffer($user, $staffRoles)) {
            return false;
        }

        $slugs = self::slugs($staffRoles);

        $user->forceFill([
            self::STAFF_ROLES_COLUMN => $user->hasCast(self::STAFF_ROLES_COLUMN) ? $slugs : json_encode($slugs),
        ])->save();

        return true;
    }

    /**
     * Only "the column is there" is remembered for the life of the process;
     * "not there" is asked again after a minute, so a long-running worker
     * started before the migration picks it up without a restart.
     */
    public static function tableHasColumn(string $table, string $column): bool
    {
        $key = "{$table}.{$column}";

        if (isset(self::$columnPresent[$key])) {
            return true;
        }

        $now = Carbon::now()->getTimestamp();
        $missingAt = self::$columnMissingAt[$key] ?? null;

        if ($missingAt !== null && $now - $missingAt < self::MISSING_COLUMN_RECHECK_SECONDS) {
            return false;
        }

        try {
            $present = Schema::hasColumn($table, $column);
        } catch (\Throwable) {
            $present = false;
        }

        if ($present) {
            self::$columnPresent[$key] = true;
            unset(self::$columnMissingAt[$key]);

            return true;
        }

        self::$columnMissingAt[$key] = $now;

        return false;
    }

    public static function flushSchemaCache(): void
    {
        self::$columnPresent = [];
        self::$columnMissingAt = [];
    }

    /**
     * @return list<string>
     */
    private static function slugs(mixed $value): array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        if (! is_array($value)) {
            return [];
        }

        $slugs = array_values(array_unique(array_filter($value, fn (mixed $slug): bool => is_string($slug) && $slug !== '')));
        sort($slugs);

        return $slugs;
    }
}

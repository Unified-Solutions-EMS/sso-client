<?php

declare(strict_types=1);

namespace Unified\SsoClient\Training;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Unified\SsoClient\SsoSessionState;

/**
 * Training accounts (DEV-413 in SSO, DEV-415 here): an agency SSO links to a
 * main agency so its people can practise without touching live calls,
 * patients or claims. SSO owns the link; this app keeps a copy on
 * `companies.training_for_sso_company_id` (the main agency's SSO id),
 * written by the sign-in sync and company events.
 *
 * Every read here is column-guarded: before the package migration has run
 * every company reads as not a training account, so nothing changes.
 */
class TrainingAccounts
{
    public const COLUMN = 'training_for_sso_company_id';

    /** The key SSO sends on `/api/user` companies[] and every webhook company block. */
    public const PAYLOAD_KEY = 'training_for_company_id';

    private const MISSING_COLUMN_RECHECK_SECONDS = 60;

    /** @var array<string, true> */
    private static array $columnPresent = [];

    /** @var array<string, int> */
    private static array $columnMissingAt = [];

    /**
     * What a company block says about the link: `[true, '216']` to set it,
     * `[true, null]` to clear it (an explicit null), `[false, null]` when the
     * block does not carry the key, which leaves the stored value alone.
     *
     * @param  array<string, mixed>  $companyData
     * @return array{0: bool, 1: ?string}
     */
    public static function linkFromPayload(array $companyData): array
    {
        foreach ([self::PAYLOAD_KEY, 'trainingForCompanyId'] as $key) {
            if (! array_key_exists($key, $companyData)) {
                continue;
            }

            $value = $companyData[$key];

            if ($value === null || $value === '') {
                return [true, null];
            }

            if (is_int($value) || (is_string($value) && ctype_digit($value))) {
                return [true, (string) $value];
            }

            // Not a value SSO sends; leave the stored link alone.
            return [false, null];
        }

        return [false, null];
    }

    /**
     * The attribute change, if any, a company block asks of a local company
     * row: `[COLUMN => value]` or `[]`.
     *
     * @param  array<string, mixed>  $companyData
     * @return array<string, ?string>
     */
    public static function updatesFor(Model $company, array $companyData): array
    {
        [$present, $value] = self::linkFromPayload($companyData);

        if (! $present || ! self::tableHasColumn($company->getTable())) {
            return [];
        }

        $stored = $company->getAttribute(self::COLUMN);
        $stored = $stored === null || $stored === '' ? null : (string) $stored;

        return $stored === $value ? [] : [self::COLUMN => $value];
    }

    /**
     * Whether a local company is a training account.
     *
     * @param  Model|int|string|null  $company  the local company, or its local id
     */
    public static function isTraining(Model|int|string|null $company): bool
    {
        return self::mainSsoCompanyId($company) !== null;
    }

    /**
     * The SSO id of the main agency a local company is the training account
     * of, or null.
     *
     * @param  Model|int|string|null  $company  the local company, or its local id
     */
    public static function mainSsoCompanyId(Model|int|string|null $company): ?string
    {
        if ($company === null || $company === '') {
            return null;
        }

        if ($company instanceof Model) {
            if (! self::tableHasColumn($company->getTable())) {
                return null;
            }

            if (! array_key_exists(self::COLUMN, $company->getAttributes()) && $company->exists) {
                $company = $company->getKey();
            } else {
                return self::normalize($company->getAttribute(self::COLUMN));
            }
        }

        $model = self::companyModel();

        if (! class_exists($model) || ! self::tableHasColumn((new $model)->getTable())) {
            return null;
        }

        return self::normalize($model::query()->whereKey($company)->value(self::COLUMN));
    }

    public static function isTrainingSsoCompany(int|string|null $ssoCompanyId): bool
    {
        if ($ssoCompanyId === null || $ssoCompanyId === '') {
            return false;
        }

        $model = self::companyModel();

        if (! class_exists($model) || ! self::tableHasColumn((new $model)->getTable())) {
            return false;
        }

        return self::normalize($model::query()
            ->where('sso_company_id', (string) $ssoCompanyId)
            ->value(self::COLUMN)) !== null;
    }

    /**
     * The company selected in this web session, as its local id, or null
     * outside a web request (queue worker, scheduled command, a request with
     * no session such as token-authenticated mobile calls).
     */
    public static function sessionCompanyId(): int|string|null
    {
        try {
            if (! app()->bound('request') || ! request()->hasSession()) {
                return null;
            }

            $id = app(SsoSessionState::class)->getSelectedCompanyId();
        } catch (\Throwable) {
            return null;
        }

        return $id === null || $id === '' ? null : $id;
    }

    /** Whether the company selected in this web session is a training account. */
    public static function currentIsTraining(): bool
    {
        return self::isTraining(self::sessionCompanyId());
    }

    /** @return class-string<Model> */
    public static function companyModel(): string
    {
        return (string) config('sso.training.company_model', 'App\\Models\\Company');
    }

    /**
     * Only "the column is there" is remembered for the life of the process;
     * "not there" is asked again after a minute, so a long-running worker
     * started before the migration picks it up without a restart.
     */
    public static function tableHasColumn(string $table): bool
    {
        if (isset(self::$columnPresent[$table])) {
            return true;
        }

        $now = Carbon::now()->getTimestamp();
        $missingAt = self::$columnMissingAt[$table] ?? null;

        if ($missingAt !== null && $now - $missingAt < self::MISSING_COLUMN_RECHECK_SECONDS) {
            return false;
        }

        try {
            $present = Schema::hasColumn($table, self::COLUMN);
        } catch (\Throwable) {
            $present = false;
        }

        if ($present) {
            self::$columnPresent[$table] = true;
            unset(self::$columnMissingAt[$table]);

            return true;
        }

        self::$columnMissingAt[$table] = $now;

        return false;
    }

    public static function flushSchemaCache(): void
    {
        self::$columnPresent = [];
        self::$columnMissingAt = [];
    }

    private static function normalize(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : (string) $value;
    }
}

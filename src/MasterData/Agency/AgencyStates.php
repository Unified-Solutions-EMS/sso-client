<?php

declare(strict_types=1);

namespace Unified\SsoClient\MasterData\Agency;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Unified\SsoClient\MasterData\Support\ChildRowPolicy;

/**
 * The states an agency reports to and what each state knows it by: SSO's
 * `agency.states`, one row per company and state in the package-owned
 * `sso_agency_states`. AgencyMirror writes it beside whatever the bound
 * AgencyProjection writes, so an app with its own agency tables needs no
 * projection change.
 *
 * An app opts in by publishing the table
 * (`vendor:publish --tag=sso-master-data-agency-states`); without it nothing
 * here runs.
 *
 * Every column comes from SSO and SSO sends the whole set each time, so a
 * state it stops listing is deleted (the `delete` case of ChildRowPolicy: a
 * pure mirror table the package owns). An app keeps its own per-state data
 * (reporting rules, credentials) in its own table keyed by company and
 * state, never on these rows or by their id.
 */
class AgencyStates
{
    public const TABLE = 'sso_agency_states';

    public static function installed(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /**
     * The company's reporting states in SSO's order, the home state first.
     * Empty until SSO has sent them (or the table is not published), which
     * does not mean the agency reports nowhere: read the agency row then.
     *
     * @return Collection<int, array{state: string, state_name: string|null, is_home: bool, state_agency_id: string|null, agency_number: string|null, agency_name: string|null, custom_values: array<string, array{value: mixed, nv: string|null}>}>
     */
    public static function forCompany(int $localCompanyId): Collection
    {
        if (! self::installed()) {
            return collect();
        }

        return DB::table(self::TABLE)
            ->where('company_id', $localCompanyId)
            ->orderBy('sort_order')
            ->get()
            ->map(fn (object $row): array => [
                'state' => (string) $row->state,
                'state_name' => $row->state_name,
                'is_home' => (bool) $row->is_home,
                'state_agency_id' => $row->state_agency_id,
                'agency_number' => $row->agency_number,
                'agency_name' => $row->agency_name,
                'custom_values' => json_decode((string) $row->custom_values, true) ?: [],
            ]);
    }

    /**
     * Makes the company's rows exactly SSO's list. Rows are matched by state,
     * so a kept state keeps its row and an unchanged one is not written.
     *
     * @param  array<int, mixed>  $states
     */
    public static function replace(int $localCompanyId, array $states): void
    {
        $wanted = [];

        foreach (array_values($states) as $index => $state) {
            $code = is_array($state) ? self::text($state['state'] ?? null) : null;

            if ($code !== null) {
                $wanted[$code] = self::columns($code, $state, $index);
            }
        }

        DB::transaction(function () use ($localCompanyId, $wanted): void {
            $existing = DB::table(self::TABLE)->where('company_id', $localCompanyId)->get()->keyBy('state');
            $removed = $existing->reject(fn (object $row): bool => isset($wanted[$row->state]))->pluck('id')->all();

            if ($removed !== []) {
                DB::table(self::TABLE)->where('company_id', $localCompanyId)->whereIn('id', $removed)->delete();
            }

            $changed = array_filter($wanted, fn (array $columns): bool => ! self::matches($existing->get($columns['state']), $columns));

            if ($changed !== []) {
                $now = now();

                // An upsert, because the apply lock fails open: two deliveries
                // may both find a new state missing.
                DB::table(self::TABLE)->upsert(
                    array_map(fn (array $columns): array => $columns + ['company_id' => $localCompanyId, 'created_at' => $now, 'updated_at' => $now], array_values($changed)),
                    ['company_id', 'state'],
                    ['state_name', 'is_home', 'state_agency_id', 'agency_number', 'agency_name', 'custom_values', 'sort_order', 'updated_at'],
                );
            }
        });
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private static function columns(string $code, array $state, int $index): array
    {
        $customValues = $state['custom_values'] ?? null;

        return [
            'state' => $code,
            'state_name' => self::text($state['state_name'] ?? null),
            'is_home' => (bool) ($state['is_home'] ?? false),
            'state_agency_id' => self::text($state['state_agency_id'] ?? null),
            'agency_number' => self::text($state['agency_number'] ?? null),
            'agency_name' => self::text($state['agency_name'] ?? null),
            'custom_values' => is_array($customValues) && $customValues !== [] ? json_encode($customValues) : null,
            'sort_order' => $index,
        ];
    }

    /**
     * @param  array<string, mixed>  $columns
     */
    private static function matches(?object $row, array $columns): bool
    {
        if ($row === null) {
            return false;
        }

        foreach ($columns as $column => $value) {
            if (! ChildRowPolicy::same($row->{$column}, $value)) {
                return false;
            }
        }

        return true;
    }

    private static function text(mixed $value): ?string
    {
        $text = is_scalar($value) ? trim((string) $value) : '';

        return $text === '' ? null : $text;
    }
}

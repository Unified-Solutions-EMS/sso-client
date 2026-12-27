<?php

declare(strict_types=1);

namespace Unified\SsoClient\MasterData\Facilities;

/**
 * The facility name crews and dispatchers see on screen (SSO's "Name crews
 * see", DEV-834): the agency's own name for it, else the facility's name,
 * except when that name came from another state's list and the state the
 * facility is in lists it too; then that state's name. The same rule as
 * SSO's Facility::crewName(). Every app's pickers go through here, so
 * CloudPCR's chart and Dispatch cannot show two names for one place.
 *
 * Screens only. Claims, printed charts and state files keep the facility's
 * name and each state's `state_codes[]` name.
 *
 * States are 2-digit FIPS codes, as SSO sends them.
 */
final class FacilityCrewName
{
    /**
     * Where forRow() reads each part of the rule on the package's standard
     * `facilities` table.
     */
    public const STANDARD_COLUMNS = [
        'name' => 'name',
        'display_name' => FacilityMirror::DISPLAY_NAME_COLUMN,
        'registry_state' => 'registry_state',
        'address_state' => 'address_state',
        'state_codes' => 'state_codes',
    ];

    /**
     * The same on CloudPCR's `dem_facility_entries`, which Dispatch reads
     * too, so both name the columns once, here.
     */
    public const DEM_COLUMNS = [
        'name' => 'dfacility_02',
        'display_name' => FacilityMirror::DISPLAY_NAME_COLUMN,
        'registry_state' => 'registry_state',
        'address_state' => 'dfacility_09',
        'state_codes' => 'state_codes',
    ];

    /**
     * For a mirrored row (query builder row or model). The query must select
     * every column of $columns the table has: a column that is missing reads
     * as empty, and the answer is then the facility's name.
     *
     * @param  string|null  $homeState  the agency's home state, used for a facility with no address state
     * @param  array{name: string, display_name: string, registry_state: string, address_state: string, state_codes: string}  $columns
     */
    public static function forRow(object $row, ?string $homeState = null, array $columns = self::STANDARD_COLUMNS): string
    {
        return self::resolve(
            name: (string) ($row->{$columns['name']} ?? ''),
            displayName: $row->{$columns['display_name']} ?? null,
            registryState: $row->{$columns['registry_state']} ?? null,
            addressState: $row->{$columns['address_state']} ?? null,
            stateCodes: $row->{$columns['state_codes']} ?? null,
            homeState: $homeState,
        );
    }

    /**
     * @param  mixed  $stateCodes  SSO's `state_codes[]`, decoded or as JSON text
     */
    public static function resolve(string $name, ?string $displayName, ?string $registryState, ?string $addressState, mixed $stateCodes, ?string $homeState = null): string
    {
        $own = self::text($displayName);

        if ($own !== null) {
            return $own;
        }

        $registryState = self::text($registryState);
        $located = self::text($addressState) ?? self::text($homeState);

        if ($registryState === null || $located === null || $located === $registryState) {
            return $name;
        }

        $stateCodes = is_string($stateCodes) ? json_decode($stateCodes, true) : $stateCodes;

        foreach (is_array($stateCodes) ? $stateCodes : [] as $entry) {
            if (is_array($entry)
                && (string) ($entry['state'] ?? '') === $located
                && ($entry['source'] ?? null) === 'listed'
                && ($entry['status'] ?? null) === 'accepts') {
                return self::text($entry['name'] ?? null) ?? $name;
            }
        }

        return $name;
    }

    private static function text(mixed $value): ?string
    {
        $text = is_scalar($value) ? trim((string) $value) : '';

        return $text === '' ? null : $text;
    }
}

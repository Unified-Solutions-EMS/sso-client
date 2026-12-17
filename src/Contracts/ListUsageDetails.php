<?php

declare(strict_types=1);

namespace Unified\SsoClient\Contracts;

/**
 * Optional: a short, counts-only line for each vehicle or location this app
 * holds, shown under the app's name in the "Used by" box on SSO's vehicle
 * and location pages ("12 service records", "4 shift templates").
 *
 * Whether the app holds a row is always answered by the package from the
 * mirror; this only adds the line. Bind it in AppServiceProvider::register():
 *
 *   $this->app->bind(ListUsageDetails::class, \App\Sso\ListUsage::class);
 *
 * No patient details, names or free text from records: counts and plain
 * nouns only. Lines are trimmed and cut to 120 characters. A provider that
 * throws costs only its lines; the answer still goes out.
 */
interface ListUsageDetails
{
    /**
     * @param  'vehicles'|'locations'  $entity
     * @param  int  $localCompanyId  resolved by the package from sso_company_id
     * @param  array<int, int>  $localIds  this app's row id keyed by the SSO id, only rows the app holds
     * @return array<int, string> the line keyed by the SSO id; leave a row out for no line
     */
    public function details(string $entity, int $localCompanyId, array $localIds): array;
}

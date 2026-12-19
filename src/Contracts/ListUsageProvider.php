<?php

declare(strict_types=1);

namespace Unified\SsoClient\Contracts;

/**
 * What in this app points at a vehicle or location from SSO's lists, for the
 * "Used by" box on SSO's vehicle and location pages. Having a copy is not
 * use: the mirrors copy every row. Bind it in AppServiceProvider::register():
 *
 *   $this->app->bind(ListUsageProvider::class, \App\Sso\ListUsage::class);
 *
 * There is no signed-in user here, so no tenant scope applies: filter every
 * query by $localCompanyId (§4a). If it throws, the app answers 503 and SSO
 * shows it as not checked, never as "not using it".
 */
interface ListUsageProvider
{
    /**
     * @param  'vehicles'|'locations'  $entity
     * @param  int  $localCompanyId  resolved by the package from sso_company_id
     * @param  array<int, int>  $localIds  this app's row id keyed by the SSO id, turned-off rows included
     * @return array<int, string>|null a short counts-only line ("2 units") keyed by the SSO id, for rows in use only; null when this app does not answer for that list. No patient details, names or record text.
     */
    public function usage(string $entity, int $localCompanyId, array $localIds): ?array;
}

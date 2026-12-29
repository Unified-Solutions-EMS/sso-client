<?php

namespace Unified\SsoClient;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Unified\SsoClient\Concerns\PrunesStaleCompanyMemberships;
use Unified\SsoClient\Contracts\SsoUserSynchronizerContract;
use Unified\SsoClient\Exceptions\CompanyLinkCollisionException;
use Unified\SsoClient\MasterData\Divisions\DivisionMirror;
use Unified\SsoClient\MasterData\MasterDataRegistry;
use Unified\SsoClient\MasterData\Personnel\Jobs\PullPersonnelRecord;
use Unified\SsoClient\MasterData\Personnel\PersonnelMirror;
use Unified\SsoClient\MasterData\Qualifications\QualificationMirror;
use Unified\SsoClient\Release\ReleaseChannel;
use Unified\SsoClient\Staff\UnifiedTeam;
use Unified\SsoClient\Texts\SyncedUserColumns;
use Unified\SsoClient\Training\TrainingAccounts;

class SsoUserSynchronizer implements SsoUserSynchronizerContract
{
    use PrunesStaleCompanyMemberships;

    /**
     * Cache of whether a company table carries a `timezone` column, keyed by
     * table name. The schema is stable within a process, so this avoids a
     * schema lookup on every login.
     *
     * @var array<string, bool>
     */
    private static array $timezoneColumnSupport = [];

    /**
     * Whether the qualifications mirror migration has run, memoized per
     * process for the same reason as the timezone column check.
     */
    private static ?bool $qualificationMirrorInstalled = null;

    /**
     * Whether the divisions mirror migration has run, memoized likewise.
     */
    private static ?bool $divisionMirrorInstalled = null;

    /**
     * Whether the personnel mirror migration has run, memoized likewise.
     */
    private static ?bool $personnelMirrorInstalled = null;

    /**
     * Synchronize the SSO user payload into local database records.
     *
     * Expects the normalized payload from the SSO /api/user endpoint:
     * {
     *   "user": { "id", "email", "displayName", "firstName", "lastName", "username", "legacySsoId",
     *             "phoneNumber", "phoneVerifiedAt", "textPreferences": { "<kind>": bool } },
     *   "companies": [ { "id", "name", "legacyTenantId", "roles": [...] } ],
     *   "selectedCompany": { "id", "name", "legacyTenantId", "roles": [...] },
     *   "staffRoles": [ "global-admin", ... ]
     * }
     *
     * `companies[].roles` carries the role names this user holds for the
     * requesting application (SSO resolves them per app). `staffRoles` carries
     * the user's global platform staff roles.
     *
     * @return array{0: Authenticatable, 1: mixed}
     */
    public function synchronize(array $payload): array
    {
        $userData = $payload['user'] ?? [];
        $companies = self::isStaff($payload)
            ? array_values(array_filter((array) ($payload['companies'] ?? []), 'is_array'))
            : self::companiesWithAppAccess($payload['companies'] ?? []);
        $selectedCompany = $payload['selectedCompany'] ?? null;

        $ssoUserId = $userData['id'] ?? null;
        $legacySsoId = $userData['legacySsoId'] ?? null;
        $email = $userData['email'] ?? null;
        $displayName = $this->resolveDisplayName($userData);
        $username = $userData['username'] ?? null;
        $phoneNumber = $userData['phoneNumber'] ?? null;
        $staffRoles = $payload['staffRoles'] ?? [];
        $contactColumns = self::contactColumns($userData);

        if (! $ssoUserId && ! $email) {
            Log::warning('SSO sync: No user ID or email in payload');

            return [null, null];
        }

        return DB::transaction(function () use ($ssoUserId, $legacySsoId, $email, $displayName, $username, $phoneNumber, $companies, $selectedCompany, $staffRoles, $contactColumns) {
            $user = $this->findOrCreateUser($ssoUserId, $legacySsoId, $email, $displayName, $username, $phoneNumber);

            $this->syncStaffRoles($user, $staffRoles);
            SyncedUserColumns::apply($user, $contactColumns);

            $localCompanies = $this->resolveCompanies($companies, $user);

            $this->attachUserToCompanies($user, $localCompanies);
            $this->syncRolesForCompanies($user, $companies, $localCompanies);
            $this->syncMirroredQualifications($user, $companies, $localCompanies);
            $this->syncMirroredDivisions($user, $companies, $localCompanies);
            $this->queueStalePersonnelPulls($user, $companies, $localCompanies);
            $this->pruneStaleCompanyMemberships(
                $user,
                array_values(array_map(static fn ($company) => $company->id, $localCompanies)),
            );

            foreach ($companies as $companyData) {
                $ssoCompanyId = $companyData['id'] ?? null;
                if ($ssoCompanyId !== null && isset($localCompanies[$ssoCompanyId])) {
                    $this->syncEnabledModules($localCompanies[$ssoCompanyId], $companyData);
                }
            }

            // Determine which local company is selected
            $selectedLocalCompany = null;
            if ($selectedCompany && isset($localCompanies[$selectedCompany['id']])) {
                $selectedLocalCompany = $localCompanies[$selectedCompany['id']];
            } elseif (count($localCompanies) === 1) {
                $selectedLocalCompany = reset($localCompanies);
            }

            return [$user->fresh(), $selectedLocalCompany];
        });
    }

    /**
     * The companies in an /api/user payload where the user may use THIS app.
     *
     * SSO answers for the app that asked: `appRole` is this app's role name in
     * the company, or null when the agency set the person to "No access" for
     * this app. A company with `appRole` null and no roles is dropped, so the
     * sign-in neither attaches nor keeps that membership (the prune removes an
     * existing one) and never grants the default User role. A payload from an
     * SSO that does not send `appRole` keeps every company, as before.
     *
     * @param  array<int, mixed>  $companies
     * @return array<int, array<string, mixed>>
     */
    public static function companiesWithAppAccess(array $companies): array
    {
        return array_values(array_filter($companies, static function (mixed $company): bool {
            if (! is_array($company)) {
                return false;
            }

            if (! array_key_exists('appRole', $company) || $company['appRole'] !== null) {
                return true;
            }

            return array_filter((array) ($company['roles'] ?? [])) !== [];
        }));
    }

    /**
     * True when SSO names at least one company for the user but none of them
     * gives the user any role in this app: the person exists and belongs to an
     * agency, and has been set to "No access" for this app everywhere. Never
     * true for Unified staff (see isStaff()).
     *
     * @param  array<string, mixed>  $payload
     */
    public static function deniesAppAccess(array $payload): bool
    {
        if (self::isStaff($payload)) {
            return false;
        }

        $companies = (array) ($payload['companies'] ?? []);

        return $companies !== [] && self::companiesWithAppAccess($companies) === [];
    }

    /**
     * Unified staff hold a platform staff role in SSO and reach every app's
     * admin surface on that alone; agencies never grant them an app role
     * (staff-only apps such as Public Website have no agency enablement at
     * all), so the "No access" refusal and the company filter do not apply.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function isStaff(array $payload): bool
    {
        return array_filter((array) ($payload['staffRoles'] ?? [])) !== [];
    }

    protected function resolveDisplayName(array $userData): string
    {
        $firstName = trim($userData['firstName'] ?? '');
        $lastName = trim($userData['lastName'] ?? '');
        $displayName = trim($userData['displayName'] ?? '');

        if ($displayName !== '') {
            // Handle "Last, First" format
            if (str_contains($displayName, ',')) {
                $parts = array_map('trim', explode(',', $displayName, 2));
                $displayName = ($parts[1] ?? '').' '.$parts[0];
            }

            return trim($displayName);
        }

        if ($firstName !== '' || $lastName !== '') {
            return trim("{$firstName} {$lastName}");
        }

        return $userData['email'] ?? $userData['username'] ?? 'SSO User';
    }

    protected function findOrCreateUser(
        int|string|null $ssoUserId,
        int|string|null $legacySsoId,
        ?string $email,
        string $displayName,
        ?string $username,
        ?string $phoneNumber = null
    ) {
        $userModel = $this->getUserModelClass();
        $user = null;

        // 1. Match by sso_id = new SSO user ID
        if ($ssoUserId) {
            $user = $userModel::where('sso_id', (string) $ssoUserId)->first();
        }

        // 2. Match by sso_id = legacy SSO ID (first login via new SSO)
        if (! $user && $legacySsoId) {
            $user = $userModel::where('sso_id', (string) $legacySsoId)->first();
        }

        // 3. Fallback: match by email
        if (! $user && $email) {
            $user = $userModel::where('email', $email)->first();
        }

        if ($user) {
            $updates = [];

            if ($displayName && $user->name !== $displayName) {
                $updates['name'] = $displayName;
            }

            if ($email && $user->email !== $email) {
                $updates['email'] = $email;
            }

            // Always update sso_id to the new SSO user ID
            if ($ssoUserId && $user->sso_id !== (string) $ssoUserId) {
                $updates['sso_id'] = (string) $ssoUserId;
            }

            if ($username && ($user->sso_username ?? null) !== $username) {
                $updates['sso_username'] = $username;
            }

            if ($user->isFillable('phone_number') && ($user->phone_number ?? null) !== $phoneNumber) {
                $updates['phone_number'] = $phoneNumber;
            }

            $updates['last_login_at'] = now();

            $user->forceFill($updates)->save();

            return $user;
        }

        // Create new user
        $createAttributes = [
            'name' => $displayName,
            'email' => $email ?? ($username ? "{$username}@sso.local" : Str::uuid().'@sso.local'),
            'password' => bcrypt(Str::random(40)),
            'sso_id' => $ssoUserId ? (string) $ssoUserId : null,
            'sso_username' => $username,
        ];

        $tempInstance = new $userModel;
        if ($phoneNumber !== null && $tempInstance->isFillable('phone_number')) {
            $createAttributes['phone_number'] = $phoneNumber;
        }

        $user = $userModel::create($createAttributes);

        $user->forceFill([
            'email_verified_at' => now(),
            'last_login_at' => now(),
        ])->save();

        return $user;
    }

    /**
     * Resolve every company in the payload to a local record, bulk-loading
     * existing rows up front so the work stays a handful of queries regardless
     * of how many companies the user belongs to.
     *
     * @param  array<int, array<string, mixed>>  $companies
     * @return array<int|string, object> keyed by the SSO company id
     */
    protected function resolveCompanies(array $companies, $user): array
    {
        $companyModel = $this->getCompanyModelClass();
        $companyTable = (new $companyModel)->getTable();
        // Memoized: the schema doesn't change between logins, so don't pay a
        // schema lookup on every sync.
        $syncsTimezone = self::$timezoneColumnSupport[$companyTable] ??= Schema::hasColumn($companyTable, 'timezone');
        // ReleaseChannel caches only "the column is there", so a worker that
        // started before the migration picks it up within a minute.
        $syncsReleaseChannel = ReleaseChannel::tableHasColumn($companyTable);

        $ssoIds = [];
        $tenantIds = [];
        $names = [];
        foreach ($companies as $companyData) {
            if (isset($companyData['id'])) {
                $ssoIds[] = $companyData['id'];
            }
            if (! empty($companyData['legacyTenantId'])) {
                $tenantIds[] = $companyData['legacyTenantId'];
            }
            $names[] = $companyData['name'] ?? 'Unknown Company';
        }

        $bySso = $ssoIds ? $companyModel::whereIn('sso_company_id', $ssoIds)->get()->keyBy('sso_company_id') : collect();
        $byTenant = $tenantIds ? $companyModel::whereIn('core_tenant_id', $tenantIds)->get()->keyBy('core_tenant_id') : collect();
        $byName = $names ? $companyModel::whereIn('name', $names)->get()->keyBy('name') : collect();

        $resolved = [];

        foreach ($companies as $companyData) {
            $ssoCompanyId = $companyData['id'] ?? null;
            $legacyTenantId = $companyData['legacyTenantId'] ?? null;
            $companyName = $companyData['name'] ?? 'Unknown Company';

            $company = null;
            if ($ssoCompanyId && $bySso->has($ssoCompanyId)) {
                $company = $bySso->get($ssoCompanyId);
            }
            if (! $company && $legacyTenantId && $byTenant->has($legacyTenantId)) {
                $company = $byTenant->get($legacyTenantId);
            }
            if (! $company && $byName->has($companyName)) {
                $company = $byName->get($companyName);
            }

            // SSO is the source of truth for company timezone. Apps that have
            // adopted the timezone column receive it here; others ignore it.
            $timezone = $companyData['timezone'] ?? null;

            // SSO also says which release (stable or beta) the agency runs in
            // this app. Absent or unknown leaves the local value alone.
            $releaseChannel = $syncsReleaseChannel ? ReleaseChannel::agencyValue($companyData['releaseChannel'] ?? null) : null;

            if ($company) {
                $updates = [];
                if (
                    $ssoCompanyId
                    && ($company->sso_company_id ?? null) != $ssoCompanyId
                    && $this->linkValueIsClaimable($companyModel, $company, 'sso_company_id', $ssoCompanyId, $ssoCompanyId)
                ) {
                    $updates['sso_company_id'] = $ssoCompanyId;
                }
                if (
                    $legacyTenantId
                    && ! $company->core_tenant_id
                    && $this->linkValueIsClaimable($companyModel, $company, 'core_tenant_id', $legacyTenantId, $ssoCompanyId)
                ) {
                    $updates['core_tenant_id'] = $legacyTenantId;
                }
                if ($syncsTimezone && $timezone && ($company->timezone ?? null) !== $timezone) {
                    $updates['timezone'] = $timezone;
                }
                if ($releaseChannel !== null && ($company->getAttribute(ReleaseChannel::COLUMN) ?? null) !== $releaseChannel) {
                    $updates[ReleaseChannel::COLUMN] = $releaseChannel;
                }
                // The main agency a training account is for: a missing key
                // leaves it alone, an explicit null clears it.
                $updates += TrainingAccounts::updatesFor($company, $companyData);
                // Whether the agency is one of Unified's own (DEV-899).
                $updates += UnifiedTeam::companyUpdatesFor($company, $companyData);
                if ($updates !== []) {
                    $company->forceFill($updates)->save();
                }
            } else {
                $company = $companyModel::create(array_merge([
                    'name' => $companyName,
                    'owner_id' => $user->id,
                    'sso_company_id' => $ssoCompanyId,
                    'core_tenant_id' => $legacyTenantId,
                ], $syncsTimezone && $timezone ? ['timezone' => $timezone] : []));

                // Not through create(): the app's Company model need not list
                // the package-managed column as fillable. Stable is the column default.
                if ($releaseChannel !== null && $releaseChannel !== ReleaseChannel::STABLE) {
                    $company->forceFill([ReleaseChannel::COLUMN => $releaseChannel])->save();
                }

                $mirrored = TrainingAccounts::updatesFor($company, $companyData)
                    + UnifiedTeam::companyUpdatesFor($company, $companyData);
                if ($mirrored !== []) {
                    $company->forceFill($mirrored)->save();
                }

                // Keep the lookup maps current so a later payload entry that
                // matches the same row reuses it instead of inserting twice.
                if ($ssoCompanyId) {
                    $bySso->put($ssoCompanyId, $company);
                }
                if ($legacyTenantId) {
                    $byTenant->put($legacyTenantId, $company);
                }
                $byName->put($companyName, $company);
            }

            if ($ssoCompanyId !== null) {
                $resolved[$ssoCompanyId] = $company;
            }
        }

        return $resolved;
    }

    /**
     * Decide whether the matched company row may take a unique link value
     * (`sso_company_id` / `core_tenant_id`) without colliding with another row.
     *
     * An app provisioned before SSO linked the agency's legacy tenant id ends
     * up with two local rows: the one SSO matches by `sso_company_id`, and an
     * older unlinked row that already owns the legacy tenant id. Stamping the
     * legacy id onto the matched row then violates the unique key, the
     * exception escapes the login transaction, and the SSO callback's catch-all
     * bounces the browser straight back into the SSO flow — an invisible
     * infinite redirect (Pelican Ambulance, UNI-416).
     *
     * Login wins. The stamp is skipped, both rows are left exactly as they are,
     * and the conflict is logged and reported so a human can merge them.
     * Merging rows automatically is far too destructive for a login path.
     */
    protected function linkValueIsClaimable(
        string $companyModel,
        $company,
        string $column,
        int|string $value,
        int|string|null $ssoCompanyId,
    ): bool {
        // Authoritative-sync context (DEV_GUIDELINES §4a): the value comes from
        // the verified SSO payload and the query is pinned to that one unique
        // value, so dropping tenant scopes cannot widen the result set.
        $conflicting = $companyModel::withoutGlobalScopes()
            ->where($column, $value)
            ->first();

        if (! $conflicting || (string) $conflicting->getKey() === (string) $company->getKey()) {
            return true;
        }

        $collision = CompanyLinkCollisionException::forColumn(
            $column,
            $value,
            $company->getKey(),
            $conflicting->getKey(),
            $ssoCompanyId,
        );

        Log::warning('SSO sync: company link collision, stamp skipped', $collision->context() + [
            'conflicting_row_is_linked_to_sso' => ($conflicting->sso_company_id ?? null) !== null,
        ]);

        // report() hands this to the host app's exception handler (Sentry in
        // every deployed app) without interrupting the login.
        report($collision);

        return false;
    }

    /**
     * Attach the user to every resolved company in a single existence check
     * plus a single bulk insert.
     *
     * @param  array<int|string, object>  $localCompanies
     */
    protected function attachUserToCompanies($user, array $localCompanies): void
    {
        if ($localCompanies === []) {
            return;
        }

        $companyIds = array_values(array_map(static fn ($company) => $company->id, $localCompanies));

        $alreadyAttached = DB::table('company_user')
            ->where('user_id', $user->id)
            ->whereIn('company_id', $companyIds)
            ->pluck('company_id')
            ->all();
        $alreadyAttached = array_flip($alreadyAttached);

        $now = now();
        $rows = [];
        foreach ($companyIds as $companyId) {
            if (! isset($alreadyAttached[$companyId])) {
                $rows[] = [
                    'company_id' => $companyId,
                    'user_id' => $user->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        if ($rows !== []) {
            DB::table('company_user')->insert($rows);
        }
    }

    /**
     * Sync the user's roles across every company at once: one query to load
     * existing roles, one upsert for the memberships, one delete for the
     * memberships that are no longer granted.
     *
     * @param  array<int, array<string, mixed>>  $companies
     * @param  array<int|string, object>  $localCompanies
     */
    protected function syncRolesForCompanies($user, array $companies, array $localCompanies): void
    {
        $desired = [];
        foreach ($companies as $companyData) {
            $ssoCompanyId = $companyData['id'] ?? null;
            if ($ssoCompanyId === null || ! isset($localCompanies[$ssoCompanyId])) {
                continue;
            }

            $names = array_values(array_unique(array_filter($companyData['roles'] ?? ['User'])));
            if ($names === []) {
                $names = ['User'];
            }

            $desired[$localCompanies[$ssoCompanyId]->id] = $names;
        }

        if ($desired === []) {
            return;
        }

        $roleModel = $this->getRoleModelClass();
        $companyIds = array_keys($desired);

        // The role->permission meaning is app-owned; trust whatever role names
        // SSO sends rather than whitelisting Admin/User.
        $roleNameUniverse = array_values(array_unique(array_merge(...array_values($desired))));

        // Use withoutGlobalScopes() to bypass any company/tenant scoping that
        // would add a conflicting WHERE clause during SSO sync.
        $roleMap = [];
        foreach (
            $roleModel::withoutGlobalScopes()
                ->whereIn('company_id', $companyIds)
                ->whereIn('name', $roleNameUniverse)
                ->get() as $role
        ) {
            $roleMap[$role->company_id][$role->name] = $role->id;
        }

        $now = now();
        $upsertRows = [];
        $keptPairs = [];
        $keptBindings = [];

        foreach ($desired as $companyId => $roleNames) {
            foreach ($roleNames as $roleName) {
                if (! isset($roleMap[$companyId][$roleName])) {
                    $role = $roleModel::withoutGlobalScopes()->create([
                        'name' => $roleName,
                        'guard_name' => 'web',
                        'company_id' => $companyId,
                    ]);
                    $roleMap[$companyId][$roleName] = $role->id;
                }

                $roleId = $roleMap[$companyId][$roleName];
                $upsertRows[] = [
                    'company_id' => $companyId,
                    'user_id' => $user->id,
                    'role_id' => $roleId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $keptPairs[] = '(?, ?)';
                $keptBindings[] = $companyId;
                $keptBindings[] = $roleId;
            }
        }

        DB::table('company_user_roles')->upsert($upsertRows, ['company_id', 'user_id', 'role_id'], ['updated_at']);

        // Drop memberships for these companies that are no longer granted.
        DB::table('company_user_roles')
            ->where('user_id', $user->id)
            ->whereIn('company_id', $companyIds)
            ->whereRaw('(company_id, role_id) NOT IN ('.implode(', ', $keptPairs).')', $keptBindings)
            ->delete();
    }

    /**
     * Mirror the user's qualifications in each company from
     * `companies[].qualifications` (SSO ids + names). The payload carries only
     * ACTIVE qualifications, so it replaces the user's assignments to active
     * SSO-linked rows and leaves assignments to inactive rows to the webhook
     * and resync path (which carry the full set) — a login never undoes a
     * webhook.
     *
     * No-op unless the app opted in (`sso.master_data.qualifications`) and ran
     * the mirror migration, and per company when the payload has no
     * `qualifications` key (an SSO that predates the field). A failure here is
     * reported and rolled back to a savepoint; it never fails the login.
     *
     * @param  array<int, array<string, mixed>>  $companies
     * @param  array<int|string, object>  $localCompanies
     */
    protected function syncMirroredQualifications($user, array $companies, array $localCompanies): void
    {
        $withQualifications = array_filter(
            $companies,
            static fn ($companyData): bool => is_array($companyData)
                && is_array($companyData['qualifications'] ?? null)
                && isset($companyData['id'], $localCompanies[$companyData['id']]),
        );

        if ($withQualifications === []) {
            return;
        }

        $registry = app(MasterDataRegistry::class);

        if (! $registry->enabled('qualifications')) {
            return;
        }

        $mirror = $registry->mirror('qualifications');

        if (! $mirror instanceof QualificationMirror || ! (self::$qualificationMirrorInstalled ??= $mirror->isInstalled())) {
            return;
        }

        try {
            DB::transaction(function () use ($mirror, $user, $withQualifications, $localCompanies): void {
                foreach ($withQualifications as $companyData) {
                    $localCompanyId = (int) $localCompanies[$companyData['id']]->id;
                    $ssoIds = $mirror->ensureFromLoginPayload($localCompanyId, $companyData['qualifications']);
                    $mirror->replaceUserAssignments($localCompanyId, (int) $user->id, $ssoIds, activeOnly: true);
                }
            });
        } catch (\Throwable $e) {
            Log::warning('SSO sync: qualifications mirror failed, login continues', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
            report($e);
        }
    }

    /**
     * Mirror the user's division in each company from `companies[].division`
     * ({id, name} or null). SSO sends it whether or not the division is still
     * turned on, the same value its webhooks and internal endpoint carry, so a
     * login and a webhook never disagree. Only a confirmed SSO-linked division
     * (or none) is ever replaced; see DivisionMirror.
     *
     * No-op unless the app opted in (`sso.master_data.divisions`) and ran the
     * mirror migration, and per company when the payload has no `division`
     * key (an SSO that predates the field). A failure is reported and rolled
     * back to a savepoint; it never fails the login.
     *
     * @param  array<int, array<string, mixed>>  $companies
     * @param  array<int|string, object>  $localCompanies
     */
    protected function syncMirroredDivisions($user, array $companies, array $localCompanies): void
    {
        $withDivision = array_filter(
            $companies,
            static fn ($companyData): bool => is_array($companyData)
                && array_key_exists('division', $companyData)
                && ($companyData['division'] === null || is_array($companyData['division']))
                && isset($companyData['id'], $localCompanies[$companyData['id']]),
        );

        if ($withDivision === []) {
            return;
        }

        $registry = app(MasterDataRegistry::class);

        if (! $registry->enabled('divisions')) {
            return;
        }

        $mirror = $registry->mirror('divisions');

        if (! $mirror instanceof DivisionMirror || ! (self::$divisionMirrorInstalled ??= $mirror->isInstalled())) {
            return;
        }

        try {
            DB::transaction(function () use ($mirror, $user, $withDivision, $localCompanies): void {
                foreach ($withDivision as $companyData) {
                    $mirror->syncFromLoginPayload((int) $localCompanies[$companyData['id']]->id, (int) $user->id, $companyData['division']);
                }
            });
        } catch (\Throwable $e) {
            Log::warning('SSO sync: divisions mirror failed, login continues', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
            report($e);
        }
    }

    public static function flushSchemaCache(): void
    {
        self::$timezoneColumnSupport = [];
        SyncedUserColumns::flushSchemaCache();
        ReleaseChannel::flushSchemaCache();
        self::$qualificationMirrorInstalled = null;
        self::$divisionMirrorInstalled = null;
        self::$personnelMirrorInstalled = null;
    }

    /**
     * Honour `companies[].personnel_updated_at`: when SSO's copy of this
     * person at a company is newer than the mirror's (or the mirror has no
     * row yet), queue a pull of that one record after the login commits, so
     * a dropped `person.updated` heals at the next sign-in. Nothing is
     * fetched inside the login transaction, the same hint queues at most one
     * pull per five minutes (an SSO that keeps answering an error must not
     * be asked on every request), and any failure here is logged and
     * ignored: a login never fails because of it.
     *
     * No-op unless the app opted in (`sso.master_data.personnel`), ran the
     * mirror migration, and SSO sends the key.
     *
     * @param  array<int, array<string, mixed>>  $companies
     * @param  array<int|string, object>  $localCompanies
     */
    protected function queueStalePersonnelPulls($user, array $companies, array $localCompanies): void
    {
        $ssoUserId = (string) ($user->sso_id ?? '');

        if (! ctype_digit($ssoUserId)) {
            return;
        }

        $withHint = array_filter(
            $companies,
            static fn ($companyData): bool => is_array($companyData)
                && is_string($companyData['personnel_updated_at'] ?? null)
                && isset($companyData['id'], $localCompanies[$companyData['id']]),
        );

        if ($withHint === []) {
            return;
        }

        try {
            $registry = app(MasterDataRegistry::class);

            if (! $registry->enabled('personnel')) {
                return;
            }

            $mirror = $registry->mirror('personnel');

            if (! $mirror instanceof PersonnelMirror || ! (self::$personnelMirrorInstalled ??= $mirror->isInstalled())) {
                return;
            }

            foreach ($withHint as $companyData) {
                $localCompanyId = (int) $localCompanies[$companyData['id']]->id;

                if (! $mirror->needsPull($localCompanyId, (int) $ssoUserId, $companyData['personnel_updated_at'])
                    || ! $this->claimPersonnelPull($localCompanyId, $ssoUserId, $companyData['personnel_updated_at'])) {
                    continue;
                }

                PullPersonnelRecord::dispatch($localCompanyId, $companyData['id'], (int) $ssoUserId)->afterCommit();
            }
        } catch (\Throwable $e) {
            Log::warning('SSO sync: personnel staleness check failed, login continues', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
            report($e);
        }
    }

    /**
     * Fails open: an unreachable cache queues the pull anyway.
     */
    private function claimPersonnelPull(int $localCompanyId, string $ssoUserId, string $hint): bool
    {
        try {
            return Cache::add("sso:personnel-pull:{$localCompanyId}:{$ssoUserId}:".sha1($hint), true, 300);
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * When the phone number was verified and the person's text choices, for
     * the keys this /api/user payload carries (an older SSO sends neither).
     * The number itself is written by findOrCreateUser().
     *
     * @param  array<string, mixed>  $userData
     * @return array<string, mixed>
     */
    protected static function contactColumns(array $userData): array
    {
        $columns = [];

        if (array_key_exists('phoneVerifiedAt', $userData)) {
            $columns[SyncedUserColumns::PHONE_VERIFIED_AT] = $userData['phoneVerifiedAt'];
        }

        if (array_key_exists('textPreferences', $userData)) {
            $columns[SyncedUserColumns::TEXT_PREFERENCES] = $userData['textPreferences'];
        }

        return $columns;
    }

    /**
     * Sync the user's global platform staff roles into the local users table.
     *
     * Staff roles are not company-scoped. They are stored as a JSON array on
     * the users table (column added by the package migration). No-op if the
     * column is absent so apps that have not migrated yet are unaffected.
     */
    protected function syncStaffRoles($user, array $staffRoles): void
    {
        UnifiedTeam::writeStaffRoles($user, $staffRoles);
    }

    /**
     * Sync enabled modules from the SSO payload to the local company record.
     *
     * Only updates if the company model has an `enabled_modules` attribute
     * and the SSO payload includes `enabledModules` for this company.
     */
    protected function syncEnabledModules($company, array $companyData): void
    {
        if (! array_key_exists('enabledModules', $companyData)) {
            return;
        }

        if (! $company->isFillable('enabled_modules') && ! $company->hasCast('enabled_modules')) {
            return;
        }

        $modules = $companyData['enabledModules'];

        if ($company->enabled_modules !== $modules) {
            $company->forceFill(['enabled_modules' => $modules])->save();
        }
    }

    /**
     * Override these in app-specific synchronizers if model classes differ.
     */
    protected function getUserModelClass(): string
    {
        return 'App\\Models\\User';
    }

    protected function getCompanyModelClass(): string
    {
        return 'App\\Models\\Company';
    }

    protected function getRoleModelClass(): string
    {
        return 'App\\Models\\Role';
    }
}

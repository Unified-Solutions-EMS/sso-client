# Webhooks

Moved verbatim from this repo's `CLAUDE.md` on 2026-11-30. Covers: The `POST /api/sso/provision` endpoint (`SsoWebhookController`): every event it handles, `device.revoked`, the silently acknowledged events, trial seed and purge verification, and the related handler rules.

Read when your task touches: `src/Http/SsoWebhookController.php`, any webhook event name (`user.*`, `company.*`, `trial.*`, `device.revoked`, `cad.migrate_data`), HMAC signature, provisioning, trial seed or purge.

---

## Webhook / provisioning endpoint (was CLAUDE.md "What this package provides")

- **Webhook / provisioning endpoint** — `POST /api/sso/provision` (`SsoWebhookController`), HMAC-verified
  in the controller, no CSRF/auth middleware. Handles `user.created/updated/deleted`,
  `company.updated/activated`, `user.company_role_changed`, `user.app_role_changed`, `user.staff_role_changed`,
  `user.company_switched` (DEV-423, see `training-accounts.md`), `user.impersonation.started/ended`, `user.logged_out`, `trial.seed_data`, `trial.purge_data`,
  `cad.migrate_data`, `training.clone` (corrected 2026-11-30: names checked against the `match` in
  `src/Http/SsoWebhookController.php`; this list used to say `user.role.changed`, `user.app_role.changed`,
  `user.staff_role.changed` and `impersonation.started/ended`, which the controller does not handle). Unknown events ack `{"status":"ok","action":"ignored"}` with a 200 rather than 500,
  so SSO can ship new events before any app handles them (pinned by `SsoWebhookUnknownEventTest`; the
  retired `personnel.*` names and `person.created` stay unknown, `person.updated|deactivated` go to the
  personnel mirror).
  **`user.created` / `user.updated` also carry the person's phone and text choices** (DEV-122):
  `upsertUser()` writes `phone_number`, `phone_verified_at` and `text_preferences` when the payload has the
  key and the app's `users` table has the column. See "Text message choices" in `auth-and-user-sync.md`.
  **Training accounts (DEV-415).** `company.updated` and `user.created` / `user.updated` (each company in
  the list) write SSO's `training_for_company_id` onto `companies.training_for_sso_company_id`: a missing key
  leaves it alone, an explicit null clears it. **`training.clone`** copies a main agency's setup into its
  training account by the app's allow list after SSO confirms the link (fail closed); `not_supported` when
  the app binds no cloner. Payload, answers and the two SSO endpoints it relies on: `training-accounts.md`.
  **`user.logged_out`** `{user:{id}, logged_out_at?}` queues a `force_logout` session action dated with
  `logged_out_at` (or the delivery `timestamp` when SSO does not send it). The dated row is kept for
  `max(session.lifetime, 480)` minutes so every session signed in before it ends (DEV-788); see
  `sessions-and-security.md`.
  **`device.revoked`** `{company:{id}, user:{id}, device:{id}}` ends the named user's sessions in this
  app: on the database session driver it deletes that user's `sessions` rows (which carry the OAuth
  tokens), and on every driver it queues a `force_logout` session action so a request already past the
  session read is bounced through SSO logout. Other users' sessions are untouched, an unknown device or
  user is still a 200, and storage errors are logged, never thrown. Apps need no code. The device-lock
  middleware and handshake on `feature/device-authorization` are separate and not on main.
  **`company.activated` marks the agency live wherever the app keeps that state (UNI-2600, UNI-2607).**
  SSO sends it to every app when a trial becomes a customer. The handler sets `companies.status =
  'active'` when that column exists and `companies.is_live = true` when that one does, in one save when
  both exist, and writes nothing when they already say so (compared on the raw values, so an enum cast on
  `status` does not force a write). An app with neither column answers 200
  `{"status":"ok","action":"company.activated","skipped":true,"reason":"no_status_column"}` and changes
  nothing (it used to force-fill the missing column and answer 500 on every activation). An unknown
  company is still a plain 200. Before UNI-2607 only Billing, CloudPCR and LMS set `is_live` on
  activation, so a converted agency stayed "not live" in every other app; a 2026-12-08 check of every
  app found that `is_live` drives nothing an agency sees there (staff user-count widgets, staff toggles,
  guards that stop demo-data commands touching a live company), so it is set unconditionally, with no
  per-app setting. Agencies converted before that release, and companies first created by the sign-in
  sync, still read `is_live = false` until backfilled; keep judging trials from SSO (§19), never from
  `is_live`. Nothing sets `is_live` back to false except the apps' own `company.deleted` handlers.
  Nothing else in the package listens to this event: trial purge verification asks SSO
  (`purge_pending`), not the local row. Billing, CloudPCR and LMS override `handleCompanyActivated()`
  in their own `AppWebhookController` (trial clean-up, the seeded agency identifier, the conversion
  date), so this handler does not run for them. The optional
  company columns the controller writes (`status`, `timezone`, `is_live` on a company created by
  `trial.seed_data`) are checked through `companyTableHas()`, cached per process;
  `release_channel` goes through `ReleaseChannel::tableHasColumn()`. Tests that change the companies
  table call `SsoWebhookController::flushSchemaCache()`.
  **`company.modules_updated` is acknowledged silently on purpose.** It falls through to the unknown-event
  200 ack in every app: enabled modules reach the local company through the login sync
  (`SsoUserSynchronizer`) and `company.updated`, so there is nothing to act on, and SSO needs the 200 to
  record the delivery. Do not add a handler without adding the missing sync first.
  **`trial.purge_data` is verified before it destroys anything.** The handler asks SSO's
  authoritative `GET /api/internal/companies/trials` (CORE_APP_API_KEY) whether the company is a
  current trial or in the response's `purge_pending` id list (the conversion flow flips
  `companies.status` to active before the queued purge webhook is delivered, so the trials list
  alone would reject every legitimate convert-and-erase purge). `TrialPurgeVerifier` fails closed:
  missing config, SSO unreachable, an error response, or a company on neither list skips the purge,
  logs a warning, and records a `trial.purge_blocked` security event — a malformed, replayed, or
  mistargeted delivery can no longer wipe a live customer. Against an SSO that predates
  `purge_pending`, conversion purges are skipped (data retained) until SSO ships the intent marker.
  **A seeder that is safe to repeat says so (UNI-1754).** `Contracts\RepeatableTrialSeeder` is a marker an
  app's `App\Services\TrialDataSeeder` implements only when a second `trial.seed_data` writes nothing,
  two overlapping ones write one set (shared-cache lock + guard re-read in the seed's transaction under a
  row lock), a seed that failed part way is completed by the next, and a company SSO no longer lists as a
  trial is never seeded. Every `trial.seed_data` answer carries `seed_repeatable` (`AppTrialJobs::seederIsRepeatable()`;
  true for an app with no seeder); SSO records it per app and only then re-sends the seed after a timeout
  or a 502/504, not just after the app's own 429/500/503.
  **Trial sample lists come from SSO** (`src/Trial/`, design `/Sites/docs/design/trial-seed-data-design.md`).
  SSO seeds the new trial's shared lists itself, then fans out. Payload contract (both keys are optional;
  without them the handlers do exactly what they did before, so an older SSO keeps working):
  - `trial.seed_data` adds `master_data: {ready: bool, counts: {divisions, locations, vehicles, facilities,
    medications, procedures, qualifications, agency, contacts, devices, state_configurations, ...: int},
    context: {...}}` (`counts` = active rows in SSO's list for the company when the fan-out was sent, keyed by
    registry entity, so a new entity needs no package code). When the key is present **and** this app has at least one mirror turned on and
    migrated, the handler queues `Trial\Jobs\SeedTrialAfterMasterDataSync` instead of the app's seeder (ack
    `master_data: "syncing"`). The job resyncs EVERY enabled, installed mirror for the company
    (`TrialMasterDataSync`: `MasterDataClient::snapshots()` fetches every plain snapshot at once in one
    `Http::pool`, then the `FetchesSnapshot` mirrors page theirs; only then do the mirrors `resync` one by one
    in `mirrors()` order, since locations point at divisions and so on), then checks each resynced
    entity's active linked rows against `counts` (entities absent from `counts` are not checked; counted
    entities this app does not mirror are ignored, the app seeds those locally). `ready !== true`, SSO
    unreachable / erroring, or a short list throws `TrialMasterDataNotReadyException` (`ShouldntReport`), so
    the queue retries: 6 tries, backoff 5/15/60/120/480 s (each retry logs `SSO trial seed: shared lists
    not mirrored yet, trying again` with the reason; SSO now sends the seed after its lists are complete, so the first
    waits are short: CloudPCR lost 32 s to a 30 s first wait on 2026-11-14); `failed()` logs and reports once. Only after the check passes does it run the app's seeder **inside this job** (`AppTrialJobs::seedNow()`:
    `dispatch_sync(RunTrialSeeder)` then report `seeded`, or report `failed` and rethrow; without the job class
    it calls `App\Services\TrialDataSeeder`), so there is no second queue hop (2026-11-13; was ~1 s plus
    queue wait). The app job's own `$tries` no longer apply on this path: a seeder failure fails this job
    (`$this->fail()`) instead of retrying the mirror + seed on a half-seeded trial. `$timeout = 300` so a
    slow seeder outlives a worker's default 60 s. It fails closed: the seeder never runs
    on lists SSO has not delivered. On a sync queue there is no retry; the throw makes the webhook answer
    500 and SSO records the delivery as failed.
  - **Seed status for SSO's setup bar (2026-11-13).** A trial admin's first dashboard load comes while the
    apps are still seeding, so SSO's welcome modal shows a setup bar and stays open until every app has
    reported. The webhook answer carries `seed_status`: `pending` when a seeder was queued (both the
    `master_data: syncing` path and a direct `RunTrialSeeder` dispatch), `seeded` when the seeder ran in the
    request, `skipped` when the app has none. A queued seeder is dispatched as a chain
    (`AppTrialJobs::seed()`): `RunTrialSeeder` then `Trial\Jobs\ReportTrialSeedStatus`, with `Trial\Jobs\ReportTrialSeedFailure` as the
    `catch` (an invokable object, never a closure: a serialized closure carries the app key's signature, and Account
    Manager's worker could not read one on 2026-11-14, so neither the seed nor the failure report ran), so SSO hears the outcome when the job really finishes;
    `SeedTrialAfterMasterDataSync::failed()` reports `failed` too. The report is
    `Trial\TrialSeedStatusReporter::report($ssoCompanyId, seeded|failed|skipped)` ->
    `POST {SSO_BASE_URL}/api/internal/companies/{id}/trial-seed-status {app_slug, status}` (bearer
    `CORE_APP_API_KEY`, 10 s, fail-silent: a refusal or an unreachable SSO is a warning in the log). SSO counts
    a step as finished on its own after ten minutes, so a lost report only delays the bar. An app on an
    older package answers no `seed_status`, and SSO counts its delivery as done. `RunTrialSeeder` must use
    the `Queueable` trait (every app's does) or the job is dispatched unchained and only the timeout
    finishes its step.
  - **`master_data.context` and `Trial\TrialContext`.** SSO sends where the trial is and what it seeded:
    `{state ('NY'), state_fips ('36'), city, county_fips ('36001'), zip, timezone (IANA), agency_name, phone,
    owner_user_id, fake_user_ids: [int], divisions: [name], stations: [{number, name, street, city, state,
    zip}], vehicles: [{unit_number, call_sign, type (ALS|BLS|Engine|Command|Rescue)}], units: [name],
    facilities: [{name, type}], people: [{user_id, first_name, last_name, licence, level}]}` (user ids are
    SSO user ids, not the UUIDs the seeder contract receives; fixture `tests/Fixtures/trial_seed_context.php`).
    `TrialContext::fromPayload($masterData): ?self` builds an immutable value object (null when the block is
    absent; missing keys read as null / `[]`, unknown keys ignored, entries without their name dropped, FIPS
    and ZIP keep leading zeros). Accessors `state()`, `stateFips()`, `city()`, `countyFips()`, `zip()`,
    `timezone()`, `agencyName()`, `phone()`, `ownerUserId()`, `fakeUserIds()`, `divisions()`, `stations()`,
    `vehicles()`, `units()`, `facilities()`, `people()`, plus `vehicleNames()`, `stationNames()`,
    `station(int $number): ?array` and `address(int $stationNumber = 1)` (`{street, city, state, zip,
    county_fips}`, blanks filled from the trial's own city / state / zip).
  - **A seeder opts in with `Contracts\ReceivesTrialContext`** (`withTrialContext(?TrialContext $context):
    void`); `TrialDataSeederContract::seed($company, $userSsoIds, $adminSsoId)` is unchanged and seeders that
    do not implement it run exactly as before. The context travels on every path (the webhook without
    mirrors, and `SeedTrialAfterMasterDataSync`, which carries the raw `master_data` and builds the context
    when it runs) into `AppTrialJobs::seed()`. Without `App\Jobs\RunTrialSeeder` it calls
    `withTrialContext()` (null when SSO sent none), then `seed()`. With it, it dispatches
    `RunTrialSeeder::dispatch($company, $userSsoIds, $adminSsoId, $context)`: a job whose constructor takes
    three arguments silently drops the fourth (PHP ignores extra arguments), so nothing changes until the app
    opts in. `TrialContext` holds only strings, ints and arrays, so it serializes with the job. **The opt-in in
    the app's job** (plus `use Unified\SsoClient\Trial\TrialContext;` and
    `use Unified\SsoClient\Contracts\ReceivesTrialContext;`):

    ```php
    // constructor: add a fourth parameter
    public ?TrialContext $context = null,

    // handle(), before $seeder->seed(...)
    if ($seeder instanceof ReceivesTrialContext) {
        $seeder->withTrialContext($this->context);
    }
    ```
  - **The rule for seeders: a seeder that needs a place or a name reads `TrialContext`, never a literal.**
    No hard-coded Columbus / Springfield, no local "Medic 1/2/3" list: cities, stations, vehicle and unit
    names, people come from the context. With an entity's mirror flag on, the seeder adopts the mirrored
    rows and never creates that list; with it off it creates its local rows with the context's names and
    place, so a trial looks the same in every app either way. A null context (older SSO) falls back to the
    app's own defaults.
  - `trial.purge_data` adds `master_data: {seeded: {divisions: [sso ids], locations: [...], vehicles: [...],
    qualifications: [...]}}` = the sample rows SSO actually hard-deleted (seeded and never edited). After
    `TrialPurgeVerifier` passes, a non-empty `seeded` queues `Trial\Jobs\PurgeTrialThenCleanMirrors` (ack
    `master_data: "cleaning"`; 3 tries, backoff 10/60 s): it runs the app's purger **in-process**
    (`dispatch_sync` of `App\Jobs\RunTrialPurger`, or `TrialDataPurger::purge()`), so extension rows are gone
    first, then `TrialMirrorCleaner` removes the mirrored rows. A purger that throws stops the job before the
    cleaner. The cleaner touches only the sample lists, in the order rotations, units, devices, contacts,
    vehicles, locations, divisions, qualifications (`TrialMirrorCleaner::ENTITIES`: what points at a row goes
    before the row); only entities this app mirrors (flag on, installed; others report `not_mirrored`); only
    rows linked to the listed SSO ids **in the one company the payload named**. Facilities, medications,
    procedures, the agency information and state configurations are never deleted (design D1), even if listed
    (they are left out of the report). **Personnel is not cleaned either**: the fake users' mirrored
    personnel rows are turned off (never deleted) when SSO sends `person.deactivated` or a complete personnel
    resync no longer lists them, because charts, eCrew and shift members hold those row ids. `user.deleted`
    deletes the local user; what happens to a personnel row then is the app's own foreign key. So after a
    purge the fake users' personnel rows remain, inactive, unless the app's purger removes them with the
    charts that name them. Vehicle crew-level / yearly-usage child rows go
    with their vehicle. Each row goes through `Trial\Contracts\TrialMirrorCleanupPolicy::decide()`
    (`Delete` / `Deactivate` / `Keep`; `beforeDelete()` runs inside the delete's transaction to remove
    app-owned child rows such as `dem_location_phones`). The bound `DefaultTrialMirrorCleanupPolicy` deletes,
    except a division a person (`company_user.division_id`), location or vehicle of the company still uses,
    a location a vehicle still calls home, or a vehicle a device of the company is still on, which is deactivated (Crew's locations cascade-delete with their
    division). Any delete the database refuses (foreign key) is deactivated instead. Apps bind their own policy
    (usually extending the default) in `AppServiceProvider::register()` for references the database cannot
    see, e.g. CloudPCR deactivating a `dem_vehicles` row a chart still names. App purgers must delete
    extension rows only, never `sso_*`-linked list rows.

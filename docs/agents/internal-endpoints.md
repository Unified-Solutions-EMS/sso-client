# Internal endpoints: agency status, settings rail, dashboard, health

Moved verbatim from this repo's `CLAUDE.md` on 2026-11-30. Covers: The `CORE_APP_API_KEY` routes the package registers for SSO to call: agency status, the settings rail, and the SSO dashboard widget and action endpoints.

Read when your task touches: `/api/internal/master-data/usage`, `ListUsageDetails`, `/api/internal/health`, `src/Health/**`, slow queries, scheduler heartbeat, `/api/internal/agency-status/*`, `/api/internal/settings/*`, `AgencyStatusProvider`, settings rail, `POST /api/sso/dashboard`, dashboard widgets, `dashboard_provider`, dashboard actions.

---

## Agency-status route and settings rail (was CLAUDE.md "What this package provides")

- **Agency-status route** — `GET /api/internal/agency-status/{ssoCompanyId}` behind `ValidateCoreApiKey`,
  registered by the package so apps never add the route. Apps implement `Contracts\AgencyStatusProvider`
  and bind it. See DEV_GUIDELINES §2a for the response contract and the HIPAA redaction boundary
  (redaction happens in the SSO MCP server, not in apps).
- **Settings rail** — `GET` / `PATCH /api/internal/settings/{ssoCompanyId}` behind `ValidateCoreApiKey`
  (`routes/settings.php`), read and written by SSO's central Settings page and the AI setup assistant.
  Apps implement `Contracts\SettingsProvider` (`schema()`, `values()`, `apply()`) and bind it; with
  nothing bound both routes answer 200 `supported: false`. GET returns `{app_slug, supported,
  provisioned, schema, values}` with schema defaults filled in for keys the provider leaves out.
  **Tenancy:** these routes have no session user, so `HasCompanyScope` protects nothing; the provider
  resolves the company from `companies.sso_company_id` itself and filters by that local id (§4a).
  `values()` returns `null` when the app has no such company: GET answers `provisioned: false,
  values: null` and PATCH answers `provisioned: false, results: {}` without calling `apply()`.
  PATCH takes `{patch: {key: value}, actor: {sso_user_id, name, source: sso|app|ai}}`
  (`sso_user_id` required for every source; an AI change names its approver) and always answers 200 with
  per-key `results` (`saved`, `invalid` + message, `blocked` + reason, `unknown_key`); 422 means the
  body shape is wrong. The package validates every key against the schema before calling `apply()`
  (values are validated alone, so cross-field rules don't apply; use `requires()` + `blocked()`), so
  `apply()` only sees known, valid keys and only the provider ever answers `blocked`. A key the
  provider forgets to report comes back `blocked`, never assumed saved. Values are never logged.
  `secret()` settings (integration tokens, passwords) are never returned: GET answers
  `{value: null, has_value: bool}` for them, and their `default` is never emitted or counted, so
  `has_value` means a stored value. On PATCH a non-empty string sets one, `null` clears it,
  and `""` or an absent key leaves it unchanged (dropped before validation, no result entry), so a form
  that round-trips the masked field can't blank a credential. The patch is read from the raw JSON body
  because apps' global `ConvertEmptyStringsToNull` would otherwise turn `""` into a clear.
  `atomic()` on a group (pay-period frequency + start date) tells the renderer to save the group's keys
  in one PATCH behind an explicit Save instead of per-field autosave; package validation stays per key.
  **`table` settings** (`SettingType::Table`) are a list of rows the agency manages from SSO (CloudPCR's
  Non-Agency Crew): `->table('non_agency_crew', 'Non-Agency Crew')->columns([['key' => 'last_name',
  'label' => 'Last name', 'type' => 'text'|'select'|'toggle', 'required' => bool, 'max' => int (text, default
  255), 'options' => [{value, label}] | 'options_from_values' => true], ...])` (`Settings\TableColumn`; keys
  are `[A-Za-z0-9_]`, `id` is reserved). Schema `toArray()` adds `columns: [{key, label, type, required,
  options, options_from_values, max}]` and `description` (the AI assistant's text: "A list of rows. Each row
  has an id and these columns: ...") to the usual fields; other types are unchanged. The default is
  `{rows: [], options: []}`. `values()` returns `{rows: [{id, <column>...}], options: {<column>: [{value,
  label}]}}` (`options` only for `options_from_values` columns: that company's choices) and GET passes it
  through. PATCH `{<key>: {rows: [{id?, <column>...}]}}` sends only the rows that change: the package reads
  `values()` once, validates each row (a row without `id` is a create and needs every `required` column; a
  row with `id` is an update and only the columns it sends are checked; selects must be in the static or
  that company's options; toggles boolean; text max), and `apply()` gets `{rows: [...]}` with `id` as int,
  only declared columns, `""` as null and toggles as bool. One bad row makes the whole key `invalid`
  ("Row 2: The selected Level is invalid.") and none of it is applied; other keys still apply. The package
  never deletes rows: turning one off is the app's `is_active` toggle column, if it declares one.
  `apply()` must call the app's own services so observers, webhooks and metrics still fire.

  ```php
  // app/Settings/Registry.php
  class Registry implements SettingsProvider
  {
      public function __construct(private AgencyPreferences $preferences) {}

      public function schema(): SettingsSchema
      {
          return SettingsSchema::make()
              ->group('alerts', 'Dispatch alerts')
              ->toggle('alerts.pre_pickup', 'Pre-pickup alert')->default(false)
              ->number('alerts.pre_pickup_minutes', 'Minutes before pickup')->rules('integer|min:1|max:120')
                  ->default(15)->requires('alerts.pre_pickup')
              ->group('numbering', 'Incident numbering')
              ->select('numbering.reset', 'Reset numbering', ['yearly' => 'Every year', 'never' => 'Never'])->danger()
              ->entity('dispatch.default_station', 'Default station', SettingEntity::Station)->requires('station')
              ->group('integrations', 'Integrations')
              ->text('integrations.bryx_token', 'Bryx API token')->rules('min:8')->secret()
              ->group('pay', 'Pay period')->atomic()
              ->select('pay.frequency', 'Pay period frequency', ['weekly' => 'Weekly', 'biweekly' => 'Every two weeks'])
              ->text('pay.start_date', 'Pay period start date')->rules('date');
      }

      public function values(int $ssoCompanyId): ?array
      {
          // No session user here: resolve by sso_company_id, then filter by that local id (§4a).
          $company = Company::query()->where('sso_company_id', $ssoCompanyId)->first();

          return $company ? $this->preferences->forCompany($company->id) : null;
      }

      public function apply(int $ssoCompanyId, array $patch, SettingsActor $actor): SettingsResult
      {
          $companyId = Company::query()->where('sso_company_id', $ssoCompanyId)->value('id');

          return $this->preferences->update($companyId, $patch, $actor); // app service returns per-key results
      }
  }

  // AppServiceProvider::register()
  $this->app->bind(SettingsProvider::class, \App\Settings\Registry::class);
  ```

  **Smoke test template.** Every app that binds a provider copies this into
  `tests/Feature/Settings/SettingsRailSmokeTest.php` (adjust the company factory and the patched key):

  ```php
  class SettingsRailSmokeTest extends TestCase
  {
      use RefreshDatabase;

      public function test_settings_rail_serves_a_valid_schema_and_applies_a_patch(): void
      {
          config(['app.core_api_key' => 'test-core-key']);
          Company::factory()->create(['sso_company_id' => 4242]);

          $get = $this->withToken('test-core-key')->getJson('/api/internal/settings/4242')
              ->assertOk()->assertJson(['supported' => true, 'provisioned' => true]);

          $settings = collect($get->json('schema.groups'))->flatMap(fn (array $group): array => $group['settings']);
          $this->assertSame($settings->count(), $settings->pluck('key')->unique()->count(), 'Setting keys must be unique');
          foreach ($settings as $setting) {
              if (in_array($setting['type'], ['select', 'multi_select'], true)) {
                  $this->assertNotEmpty($setting['options'], "{$setting['key']} has no options");
              }
              if ($setting['secret']) {
                  $this->assertNull($setting['default'], "{$setting['key']} is secret and must not carry a default");
              }
          }

          $key = $settings->firstWhere('type', 'toggle')['key']; // any key that is safe to write in tests
          $this->withToken('test-core-key')->patchJson('/api/internal/settings/4242', [
              'patch' => [$key => true],
              'actor' => ['sso_user_id' => 1, 'name' => 'Smoke test', 'source' => 'sso'],
          ])->assertOk()->assertJsonPath('results', [$key => ['status' => 'saved']]);

          $this->withToken('test-core-key')->getJson('/api/internal/settings/999999')
              ->assertOk()->assertJson(['provisioned' => false, 'values' => null]);
      }
  }
  ```

---

## Dashboard + action endpoints (was CLAUDE.md "What this package provides")

- **Dashboard + action endpoints** — `POST /api/sso/dashboard` (`config('sso.dashboard_provider')`
  implementing `DashboardDataProvider`) and `POST /api/sso/actions/{action}`
  (`config('sso.action_handlers')` map to `SsoActionHandler`), both HMAC-verified.
  Action handlers return `array|ActionResponse`. A plain array is a 200, as it always was. To answer
  with another status, either put an integer `http_status` (200-599) in the array (the controller
  uses it as the status and strips the key from the body) or return
  `Unified\SsoClient\Http\ActionResponse` — `ok(array)`, `notFound($message)` (404),
  `tooManyRequests($message, ?$retryAfterSeconds)` (429, sets `Retry-After`),
  `notImplemented($message)` (501, e.g. a missing third-party key), `error($status, $body)` (4xx/5xx
  only; `ok()` is the only 2xx path). Prefer `ActionResponse` in new handlers. Apps must not bind their
  own controller over `SsoActionController` to get statuses (CAD's `CadSsoActionController` existed
  only because this was missing).
  Every response a handler produced, whatever its status, carries `X-SSO-Action-Handled: 1`. The
  controller's own "unknown action" 404 and "handler class missing" 501 do not. Callers (SSO) must read
  a 404/501 WITHOUT that header as "this app doesn't offer the action" and WITH it as the handler's
  answer (e.g. "no such run", "not configured"). A handler that throws gets a generic
  `{"error": "Action failed"}` 500 (no header); the log records the action name, `sso_company_id` /
  `company_id` when present, and the exception, never the payload (it can carry PHI).

## Health endpoint (`GET /api/internal/health`, 2026-12-07)

The DevOps app's Health page asks every app for its own vital signs instead of relying on what Sentry samples.
Registered by the package (`routes/sso.php`, name `sso.health`) behind `ValidateCoreApiKey`, like agency status.
**Apps add nothing.** Code: `src/Health/*`. Tests: `tests/Feature/Health/*`.

**Always 200 JSON with `Cache-Control: no-store`.** An unhealthy app says so in the body (`ok: false` overall and
on the failing block); if the report itself cannot be built the answer is `{app_slug, ok: false, error, time}`.
Every failure is a fixed sentence (`HealthReport::ERRORS`, `TIMED_OUT`, `OUT_OF_BUDGET`, `DATABASE_DOWN`), never an
exception message, value, host, credential or user id.

```json
{
  "app_slug": "crew-scheduling", "channel": "stable", "version": "9f2c1e7", "environment": "production",
  "php": "8.4.14", "laravel": "13.44.1", "time": "2026-12-07T15:04:05Z", "ok": true, "duration_ms": 41.2,
  "database": {"ok": true, "latency_ms": 6.1, "connect_ms": 4.9, "query_ms": 0.8},
  "cache": {"ok": true, "latency_ms": 1.2, "store": "redis"},
  "queues": {"ok": true, "latency_ms": 2.3, "connection": "database", "driver": "database",
             "queues": {"default": {"waiting": 3, "delayed": 0, "reserved": 1, "oldest_waiting_seconds": 12, "capped": false}}},
  "failed_jobs": {"ok": true, "latency_ms": 1.0, "last_24h": 2, "capped": false, "newest_failed_at": "2026-12-07T14:31:00Z"},
  "scheduler": {"ok": true, "latency_ms": 0.2, "expected": true, "last_heartbeat_at": "2026-12-07T15:04:00Z", "seconds_since": 5, "overdue": false},
  "slow_queries": {"ok": true, "latency_ms": 0.6, "threshold_ms": 500, "window_hours": 24, "total_count": 17, "total_ms": 14210.4,
                   "distinct_statements": 4, "top": [{"sql": "select * from `shifts` where `company_id` = ? and `starts_at` > ?",
                   "context": "route: schedule.index", "count": 9, "total_ms": 8102.3, "avg_ms": 900.3, "max_ms": 1840.0, "p95_ms": 1840.0}]},
  "storage": {"ok": true, "latency_ms": 88.4, "disk": "private"}
}
```

**Checks, in order** (cheap first, the bucket write last). Each is timed against `sso.health.check_timeout_ms`
(500; storage `storage_timeout_ms` 1000) and the whole answer against `budget_ms` (2000): a check that overran is
`ok: false` with `TIMED_OUT`, checks not started once the budget is spent are `OUT_OF_BUDGET`. PHP cannot interrupt a
blocking call, so these limits are measured, not enforced, with one real exception: the database check runs on a
throwaway copy of the default connection with `PDO::ATTR_TIMEOUT => 1`, so an unreachable server costs about a second.
When the database check fails, `queues` (database driver) and `failed_jobs` are `DATABASE_DOWN` without being run.
- `database`: connect + `select 1` on that probe copy (purged afterwards).
- `cache`: put / get / forget of a random `sso:health:probe:*` key on the default store.
- `queues`: the default queue connection, each name in `sso.health.queues` (default `['default']`). **database**
  driver: counts read at most 10,000 rows through the `queue` index (`capped: true` beyond), oldest waiting job by
  primary key, age from `available_at`. **redis**: `LLEN` / `ZCARD` (Laravel 12+ through the queue's
  `pendingSize()` etc.; Laravel 11 from the same keys); oldest age needs Laravel 12+'s `createdAt` in the payload, so
  it is null on Laravel 11. **Every other driver** (sqs, beanstalkd, sync, null): all fields null, `ok: true`.
- `failed_jobs`: `database` / `database-uuids` failer only: newest 1,001 rows by primary key, counted inside 24 h
  (`capped: true` past 1,000) and the newest `failed_at`. Another failer driver or no table: the whole block is `null`.
- `scheduler`: reads the heartbeat (below). `expected: false` (and `ok` / `overdue` null) on a channel that may not
  schedule (Release\ScheduleGuard) or with `scheduler_heartbeat` off; overdue after `scheduler_overdue_seconds` (180)
  or when no heartbeat was ever written.
- `slow_queries`: the recorder's last 24 hourly slots (below); `null` when switched off.
- `storage`: write, read and delete `.sso-health/<random>.txt` on the default disk; `null` when `sso.health.storage`
  (`SSO_HEALTH_STORAGE_CHECK`) is false, for apps whose web process cannot write that disk.

`version` is `sso.health.version` (`LARAVEL_CLOUD_COMMIT_SHA`) else `sentry.release`, else null.

**Scheduler heartbeat.** `SsoServiceProvider::scheduleHealthHeartbeat()` adds an every-minute closure named
`sso:health-heartbeat` that writes `time()` to the cache key `sso:health:scheduler:<channel>` (channel in the key:
stable and beta share one cache). Registered only where `ScheduleGuard::allowsSchedule()`. An app test that counts
its schedule's entries sees one more on stable.

**Slow-query recorder (`Health\SlowQueryRecorder`).** A `QueryExecuted` listener registered in every app (switch:
`sso.health.slow_queries` / `SSO_HEALTH_SLOW_QUERIES`). Below `slow_query_ms` (`SSO_HEALTH_SLOW_QUERY_MS`, 500) it
does one float comparison: measured at about 190 to 380 ns per query on Laravel 11 to 13 (the test suite prints it,
`test_overhead_below_the_threshold_is_tiny`), against roughly 350 to 550 ns for Laravel's own event dispatch. A slow
query's SQL is normalized (`SqlNormalizer`: quoted strings, numbers, hex and, on MySQL, double-quoted tokens become
`?`; `IN (...)` and multi-row `VALUES` collapse; capped at 300 characters). Bindings are never read. Context is
`route: <name>` (or `METHOD /uri-pattern`), `command: <name>`, `job: <class>` or `unknown`. The buffer is written once
at the end of the request or command (`terminating`, once per application instance so each Octane request gets its
own), after each queue job, or after 50 slow queries, into the hourly cache slot `sso:health:slow-queries:<channel>:<YmdH>`
under a 1-second cache lock (on lock timeout a long-running process keeps the buffer for its next flush). A slot keeps
`slow_query_max_statements` (200) statements; the smallest by total time fold into an `other` total, so `total_count`
stays exact. The p95 is approximate (fixed buckets 100 ms to 60 s, never above the max). Nothing in it throws.

**How DevOps calls it.** One `GET {base}/api/internal/health` per app per sweep with `Authorization: Bearer
<CORE_APP_API_KEY>` (or `X-API-KEY`), timeout about 5 s. `{base}` is the deployment's own address: stable's
`APP_URL` / `RELEASE_STABLE_URL`, beta's `RELEASE_BETA_URL`, alpha's own address. Each answer names its `channel`.

## List usage (`POST /api/internal/master-data/usage`, DEV-451, 2026-12-17)

"Used by" on SSO's vehicle and location pages (Settings > Vehicles / Locations) asks each of the agency's apps
whether it holds the vehicle or location. Registered by the package (`routes/sso.php`, name `sso.master-data-usage`)
behind `ValidateCoreApiKey`. Code: `src/Http/ListUsageController.php`. Tests: `tests/Feature/MasterData/Usage/*`.
**Apps add nothing**: an app that mirrors the list answers from its mirror once it runs a package version with
this route. An app on an older package answers 404, which SSO shows as "could not be checked", never as "not using it".

Request (JSON body): `{"sso_company_id": 12, "entity": "vehicles" | "locations", "ids": [501, 502]}`, 1 to 500 SSO
ids. Anything else is a 422 `{error, fields}`.

Answer, 200:

```json
{"app_slug": "fleet-management", "entity": "vehicles", "keeps_list": true, "provisioned": true,
 "used": [{"id": 501, "detail": "12 service records"}, {"id": 502, "detail": null}]}
```

- `keeps_list` is `config("sso.master_data.<entity>")`. `false` means this app does not keep the list: SSO reads it
  as "not applicable", which is different from "keeps it and does not have it" (`keeps_list: true`, `used: []`).
- `provisioned: false` (with `used: []`) is a company this app does not have: a normal answer, not an error.
- `used` lists the asked SSO ids the app holds: rows of the local company resolved from `companies.sso_company_id`
  (the authoritative source, §4a; query builder, every read filtered by that id), linked through the mirror's SSO id
  column (`sso_vehicle_id` / `sso_location_id`, pending links included), turned on (the mirror's active column), and
  not soft-deleted where the table has `deleted_at` (CloudPCR). Read through the registry, so a bound projection
  (CloudPCR `dem_vehicles` / `dem_locations`, Fire, Fleet) is read the way it is written.
- `detail` is null unless the app binds `Contracts\ListUsageDetails`
  (`details(string $entity, int $localCompanyId, array $localIds): array`, `$localIds` = local id keyed by SSO id,
  held rows only; return a line keyed by SSO id). Counts and plain nouns only, never patient details, names or record
  text. The package drops lines for ids it did not pass, collapses whitespace and cuts to 120 characters. A provider
  that throws is logged (exception class only) and the answer goes out without lines.
- 503 `{app_slug, entity, error}` only when the list is switched on but the mirror migration has not run
  (`isInstalled()` false): the app cannot answer, and SSO shows it as not checked.

SSO side: `App\Services\AgencyLists\ListUsage` (vehicles and locations pages, a deferred prop), modelled on
`FacilityUsage`; it asks only the apps in its config list that the agency has, all at once with a short timeout.

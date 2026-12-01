# Internal endpoints: agency status, settings rail, dashboard

Moved verbatim from this repo's `CLAUDE.md` on 2026-11-30. Covers: The `CORE_APP_API_KEY` routes the package registers for SSO to call: agency status, the settings rail, and the SSO dashboard widget and action endpoints.

Read when your task touches: `/api/internal/agency-status/*`, `/api/internal/settings/*`, `AgencyStatusProvider`, settings rail, `POST /api/sso/dashboard`, dashboard widgets, `dashboard_provider`, dashboard actions.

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

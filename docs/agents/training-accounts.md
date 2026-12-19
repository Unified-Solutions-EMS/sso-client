# Training accounts (DEV-415)

Covers: the training link on the app's companies (`training_for_sso_company_id`, `isTraining()`), the
message stop for texts, emails and push notifications, the optional banner component, and the
`training.clone` contract with its allow list and shared test.

Read when your task touches: `src/Training/**`, `src/Concerns/KnowsTrainingAccount.php`,
`src/Contracts/SecurityMessage.php`, `src/Testing/AssertsTrainingClonePlan.php`, `training.clone`,
`training_for_company_id`, `<x-unified-training-banner />`, any code that sends a person a text,
email or push notification.

---

## What a training account is

SSO (DEV-413, sso main 7d737b4) links an agency to a **main agency** (`companies.training_for_company_id`
in SSO). The training account is where the agency's people practise; it is never internal, never a trial
purge target, and a main agency is never itself a training account. A main agency can have more than one
training account. Decided by James on 2026-12-16: no state submissions or real claims from a training
account, no override; training accounts never text, email or notify people (sign-in and security codes
excepted); the clone is a one-time copy without live patient data. The real pairs today are SSO 350 -> 216
and SSO 287 -> 227.

## The link on the app's companies

- **Column:** `companies.training_for_sso_company_id` (string 64, nullable, indexed), the main agency's
  **SSO** id. Package migration `2026_12_16_000000_add_training_for_sso_company_id_to_companies_table`,
  loaded automatically and guarded (`hasTable` / `hasColumn`), additive only, so `php artisan migrate`
  after the package update is all. It is added to a table literally named `companies`, like
  `release_channel`.
- **Where it comes from:** SSO sends `training_for_company_id` (snake case, also on `/api/user`) on every
  company block. The package writes it at sign-in (`SsoUserSynchronizer::resolveCompanies()`, both for a
  matched company and one it creates), on `company.updated`, and on `user.created` / `user.updated` for
  every company in the payload's list. **A missing key leaves the stored value alone; an explicit null
  clears it**; a value that is not an id (text, a list, a boolean) is ignored. `trainingForCompanyId`
  (camel) is accepted too. Logic: `Training\TrainingAccounts::linkFromPayload()` / `updatesFor()`.
- **A link made before this package release** lands at the next sign-in of anyone in that agency, the
  next user change SSO sends, the next `company.updated`, or a confirmed `training.clone` (which stores
  the link SSO confirmed). There is no backfill command: nothing moves existing records on its own.
- **Not synced by the package (checked 2026-12-16):** `is_internal` and `status` on sign-in and
  `company.updated`. `/api/user` and the webhook blocks carry them, but the package writes only `name`,
  `timezone`, `release_channel` and now the training link (plus `status` / `is_live` on
  `company.activated`). Apps that need `is_internal` read it themselves.
- **Asking:**
  - `use Unified\SsoClient\Concerns\KnowsTrainingAccount;` on the app's Company model:
    `$company->isTraining()`, `$company->trainingForSsoCompanyId()`, scopes `training()` / `notTraining()`.
  - Without the trait: `TrainingAccounts::isTraining($companyOrLocalId)`,
    `TrainingAccounts::mainSsoCompanyId(...)`, `TrainingAccounts::isTrainingSsoCompany($ssoId)`,
    `TrainingAccounts::currentIsTraining()` (the company selected in this web session).
  - Every read is column-guarded: before the migration runs, every company reads as live. The company
    model for the static helpers is `sso.training.company_model` (default `App\Models\Company`); an app
    whose model differs sets it. "Column present" is cached for the process, "absent" is asked again
    after a minute (the `release_channel` pattern). Tests flush with `TrainingAccounts::flushSchemaCache()`
    (also called by `SsoWebhookController::flushSchemaCache()`).

## Messages from a training account are stopped

One gate, `Training\TrainingMessages` (singleton). Sign-in, verification and two-step codes and password
reset links always go: put `Unified\SsoClient\Contracts\SecurityMessage` on the Notification or Mailable
class. Nothing else may carry it. Laravel's own `Illuminate\Auth\Notifications\ResetPassword` and
`VerifyEmail`, and any class extending them, always go too (`TrainingMessages::ALWAYS_SENT`), on the
notification path and the mail path (Patient-Portal sends both for patient accounts). CloudPCR's and
Fire's `Livewire/Settings/UsersPanel.php` send their own `WelcomeUserNotification` (temporary password
plus a reset link), not Laravel's `ResetPassword`, so it is stopped in a training session until the app
decides to mark it `SecurityMessage`.

**Most apps never reach the checks.** `anyTrainingAccount()` asks once per 30 seconds per process whether
any company here has the link (no query at all before the column exists). With none, every message, job
payload and email goes straight through: no per-agency lookup, no `company_user` join, no `lower(email)`
recipient query.

**Which agency a message comes from**, in order:

1. A company pinned with `app(TrainingMessages::class)->forCompany($company, fn () => ...)`.
2. A queued job dispatched while a **training account** was the current company: the package adds
   `unified_training_company_id` to its payload (`Queue::createPayloadUsing`) and pins it while the worker
   runs the job (`JobProcessing`, unpinned on `JobProcessed` / `JobExceptionOccurred` / `JobFailed`).
   A live agency's job payloads are left exactly as they were. This covers queued notifications and
   `Mail::queue()` too.
3. The company selected in the current web session (`selected_company_id`), which the Assistant tools set
   as well.
4. None of these: stopped only when **every** recipient belongs only to training accounts here (the
   notifiable user's `company_user` memberships; for mail, every To/Cc/Bcc address matched to a local
   user). An address that is not one of our people, or a person also in a live agency, gets the message.

Anything still unknown is **sent**: a live agency's message wrongly stopped is worse than one slipping
out of training. Every error inside the check sends the message and logs a warning. A stopped message logs
`Training account: message not sent` (`channel`, `message` class, `reason`, `company_id`; no recipient,
no content).

**Covered with no app code** (after `composer update` + `migrate`):

- Every Laravel notification on a channel other than `database` and `broadcast`
  (`sso.training.in_app_channels`): `mail`, Vonage, any custom SMS or push channel class. The bell and live
  screen updates still work in a training account. Listener on `NotificationSending` (answers `false`).
- Every email through Laravel's mailer (`Mail::send`, `Mail::queue`, Mailables, notification mail, the
  `twilio-comms` transport). Listener on `MessageSending`.
- Both, whenever rule 1, 2 or 3 names the agency, or rule 4 applies.
- `Notification::fake()` / `Mail::fake()` fire neither event, so app tests are unaffected.

**Needs the app to call the check** (one line each):

- **Anything sent without Laravel's mail or notification system**: the Twilio SDK, an HTTP call to SSO's
  `send-sms` / `send-sms-to-users`, the CRM push gateway, a fax service. Before sending:
  `if (app(TrainingMessages::class)->stops($companyOrLocalId)) { return; }`, or
  `stopsForCurrent()` where the agency is only known from the session or a pinned job,
  `stopsForSsoCompany($ssoId)` where only the SSO id is at hand, `stopsForUser($user)` for one person.
- **Scheduled commands and jobs not dispatched from a training session** that message people who are also
  in a live agency (staff, the billing team): wrap each agency's sends in `forCompany($company, fn () =>
  ...)`; jobs dispatched inside carry the agency on.

### What the 2026-12-16 survey found outside the automatic cover

Read-only survey of CloudPCR, Crew-Scheduling, HR, Billing, CAD and Truck-Checks (no push through
FCM/APNs/Expo/OneSignal anywhere; no app sends sign-in or two-step codes, SSO does):

| App | Send | Why not automatic | Fix |
|---|---|---|---|
| CloudPCR | Staff text blast, `Livewire/NotificationComponent.php` (Twilio SDK, already behind `TrialCommsGate` at about line 112) | raw Twilio | add the training check to `TrialCommsGate::blocksCompany()` |
| CloudPCR | Faxes, `Services/FaxageService.php`, `Services/DigitalForms/FormFaxSender.php` | raw HTTP; goes to facilities, not people | decide: a fax from training reaches a real hospital |
| CloudPCR, Fire | Welcome email with temporary password and reset link, `Notifications/WelcomeUserNotification.php` from `Livewire/Settings/UsersPanel.php` | covered, so it is **stopped** in a training session (it is not Laravel's `ResetPassword`) | decide whether it is a `SecurityMessage` |
| Crew-Scheduling | Every text, `Services/Sms/SmsClient.php` (Twilio SDK): blasts, shift assigned/removed, open-shift page, evening reminders (scheduled), swaps (mobile API, no session) | raw Twilio | one check in `SmsClient` on the context's `company_id` |
| Crew-Scheduling | Bulk publish, `Listeners/NotifyUsersOfBulkPublishing.php` from `Jobs/PublishTemplateShifts.php` | the event carries only user ids | pass the company, or `forCompany()` in the job |
| HR | Staff text blast, `Livewire/NotificationComponent.php` (Twilio SDK) | raw Twilio | `stops()` with the session company |
| Billing | Scheduled emails: `SendWeeklyPipelineEmail`, `SendStaffQaWeeklyEmail`, `SendTeamAuditWeeklyEmail`, `SendChartCheckDailyEmail`, `ScanMailAging`, `ScanRedTagAlerts` | command, no session; recipients are often in live agencies too | `forCompany($companyId, ...)` per agency |
| Billing | Payment dispute / refund notices from the Stripe webhook, `Services/Stripe/PaymentDisputeNotifier.php` | webhook, no session | `forCompany($account->company_id, ...)` |
| CAD | Crew trip texts, `Services/CrewSmsNotifier.php` -> `Jobs/SendCrewSms.php` (SSO `send-sms-to-users`) | raw HTTP (the job does carry the training company) | `stopsForCurrent()` in `SendCrewSms::handle()` or `stops($incident->company_id)` in the notifier |
| CAD | Push, `Jobs/SendIncidentAssignedPush.php`, `Jobs/SendIncidentNotePush.php` (CRM `/api/internal/push`) | raw HTTP | `stops($companyId)` in each job |
| Truck-Checks | Staff text blast, `Livewire/NotificationComponent.php` -> `Services/Sms/TwilioTextSender.php` | raw Twilio | `stops()` in `TwilioTextSender` |
| SSO, CRM | `send-sms`, `send-sms-to-users`, the push gateway | the payload names users, not an agency | optional central backstop on the receiving side |

Covered automatically there: Billing's web and Assistant sends, CAD's facility invite email, CloudPCR's and
Crew's and HR's in-app notifications (never stopped), every queued notification or mail dispatched from a
training session.

## Banner (optional component)

`<x-unified-training-banner />` (optional `:company`, extra attributes merge onto the strip) renders, for a
training account only: **"Training account: {agency}. Nothing here is a real call, patient or claim."**
`{agency}` is the main agency's name as this app has it, or the training account's own name when the app
has no copy of the main agency. It renders nothing for every other company. Inline styles (amber; `.dark`
variant), `role="status"`, so it works without the app's CSS build. The words come from
`Training\TrainingBanner::text($company = null)` / `agencyName()`, so DEV-423 (the banner in every app, the
switch links, the menu) reuses them, for example as an Inertia shared prop. This package does not mount the
banner anywhere.

## Training clone (`training.clone`)

SSO asks each app to copy the main agency's setup into its training account. The contract SSO (DEV-418)
and the apps (DEV-419 CloudPCR first) build against:

**Event** (`POST /api/sso/provision`, HMAC as every event):

```json
{
  "event": "training.clone",
  "timestamp": "2026-12-16T15:00:00Z",
  "clone_id": "any string SSO uses to match the reports (optional)",
  "company": {"id": 350, "name": "Advantage Care Training"},
  "main_company": {"id": 216, "name": "Advantage Care EMS"},
  "sso_id_map": {"divisions": {"501": "601"}, "vehicles": {"77": "91"}},
  "master_data": {"ready": true, "counts": {"divisions": 3}}
}
```

`company` is the training account (the only one written), `main_company` the agency copied from.
`sso_id_map` (optional) says which of SSO's own list rows became which when SSO copied its shared lists
for the training account, keyed by registry entity; `master_data` (optional, the `trial.seed_data` shape)
makes the job resync this app's enabled mirrors for the training account before copying, retrying while
SSO's lists are short.

**Answer** (always HTTP 200 unless the handler throws):

| `clone_status` | Body | Meaning |
|---|---|---|
| `not_supported` | `{"status":"ok","action":"training.clone","clone_status":"not_supported"}` | no `TrainingCloner` bound; nothing read, nothing written, SSO not called |
| `pending` | `{"status":"ok","action":"training.clone","clone_status":"pending","clone_repeatable":true}` | confirmed and queued; the job reports back |
| `skipped` | `{"status":"ok",...,"clone_status":"skipped","reason":"main_company_not_found"}` | this app has no copy of the main agency, so nothing to copy |
| `refused` | `{"status":"refused","action":"training.clone","clone_status":"refused","reason":...}` | nothing written; reasons below |

Refusal reasons: `invalid_payload` (an id missing or not a number), `same_company`, `sso_not_configured`,
`sso_unreachable` (includes any error answer, a 404 from an SSO without the endpoint included),
`not_a_training_account_of_main`, `main_is_training_account` (this app holds the main agency as a
training account), `not_migrated`, `training_company_not_found`. The three verification refusals also
record a `training.clone_blocked` security event (warning).

**Order in the handler:** payload check -> cloner bound? -> **confirm with SSO** -> local checks -> find
or create the training company (as `trial.seed_data` does) -> store the confirmed link on it -> queue
`Training\Jobs\CloneTrainingAccount` on the training account's release channel.

**Confirmation SSO must serve** (DEV-418 builds it; until then every clone is refused
`sso_unreachable`, fail closed): `GET {SSO_BASE_URL}/api/internal/companies/{training}/training-link`,
`CORE_APP_API_KEY` bearer, answering `{"company_id": 350, "training_for_company_id": 216}`
(`training_for_company_id` null for a company that is not a training account). Confirmed only when both
ids match the event (`Training\TrainingLinkVerifier`).

**Progress report SSO must accept** (like the trial seed status): `POST
{SSO_BASE_URL}/api/internal/companies/{training}/training-clone-status`, `CORE_APP_API_KEY` bearer, body
`{"app_slug": "cloudpcr", "clone_id": "...", "status": "cloned"|"failed", "counts": {"<table>":
{"copied": n, "already_copied": n, "left_out": n}}, "reason": "link_changed"|"error"}` (`counts` only on
`cloned`, `reason` only on `failed`). Fail-silent (`Training\TrainingCloneStatusReporter`).

**The job** (`CloneTrainingAccount`: 5 tries, backoff 10/60/120/480 s, timeout 600 s): re-reads the link
(training row still points at that main, main still not a training account) or reports `failed /
link_changed` and copies nothing; takes a shared-cache lock per training account (a second clone waits
30 s and tries again); resyncs mirrors when `master_data` came; runs the plan inside
`TrainingMessages::forCompany($training)`, so anything the copy triggers is quiet; reports `cloned`.

**Safe to repeat:** `sso_training_clone_rows` (package migration) records `(training_company_id,
table_name, source_id) -> target_id`, unique. A row copied before is never copied again (even if the
training account changed or removed its copy); something new at the main agency is copied by the next
run, once. SSO may re-send the event after a timeout.

### The allow list (`TrainingCloner`)

The app binds `Unified\SsoClient\Training\Contracts\TrainingCloner` in `AppServiceProvider::register()`
(or names the class in `sso.training.cloner`) and returns a `ClonePlan`. The package does the copying; the
app only declares it:

```php
public function plan(): ClonePlan
{
    return ClonePlan::make()
        ->skip('dem_vehicles', 'SSO owns the vehicle list; SSO copies it and the mirror brings it here.')
        ->copy('stations', fn (CloneTable $t) => $t
            ->columns(['name', 'number', 'street'])
            ->remapMirrored('division_id', 'divisions', 'sso_division_id', 'divisions', CloneTable::NULL)
            ->where(fn ($q) => $q->where('active', true)))
        ->copy('station_phones', fn (CloneTable $t) => $t
            ->childOf('station_id', 'stations')
            ->columns(['phone']))
        ->copy('form_settings', fn (CloneTable $t) => $t
            ->columns(['name'])
            ->remap('station_id', 'stations')
            ->transform('settings', fn ($value, CloneContext $c) => /* remap ids inside the JSON with $c->copyOf('stations', $id) */ $value)
            ->set('is_default', false))
        ->skip('incidents', 'Patient charts are live patient data and are never copied.');
}
```

- **Only named columns are copied.** The primary key and the company column never are, on a child table
  too: the plan refuses `columns`, `shared`, `remap`, `transform` or `set` on either. A child table that
  keeps a company column of its own is read only where it holds the main agency's id, and its copies
  always carry the training account's id. The copy gets a new key (`key('uuid', fn () => (string) Str::uuid())` for a non-incrementing one)
  and the training account's company id. `created_at` / `updated_at` are set to now when the table has
  them and the plan does not name them.
- **No id is copied as it is by accident.** `columns()` is for plain values. An id goes through `remap`
  / `remapMirrored`, or, when every agency shares what it points at (a platform code list, a state, a
  user), `shared($column, $reason)`; a blank reason is refused. The shared test enforces it (below).
- `remap($column, $table, $onMissing)`: an id of a row in a table copied **earlier in the plan**, swapped
  for its copy. `CloneTable::SKIP_ROW` (default) leaves the row out when there is no copy to point at;
  `CloneTable::NULL` writes null. A main agency's id is never copied across. A table pointing at itself
  (a parent row in the same table) is not supported yet.
- `remapMirrored($column, $table, $ssoColumn, $entity, ...)`: an id of a row in a list SSO owns; main's row
  -> its SSO id -> `sso_id_map[$entity]` -> the training account's row with that SSO id.
- `childOf($parentColumn, $parentTable)`: a table with no company column; only children of the main
  agency's copied parents are read, the parent column is remapped.
- `transform($column, fn ($value, CloneContext $c) => ...)`: `$c->copyOf($table, $id)`,
  `$c->trainingSsoId($entity, $id)`, `$c->mainCompanyId`, `$c->trainingCompanyId`; return
  `CloneContext::SKIP_ROW` to leave the row out.
- `set($column, $value)`, `where(fn (Builder $q) => ...)`, `companyColumn('agency_id')`.
- The runner reads the main agency with the query builder (no model events, no global scopes involved)
  and only inserts. It throws if the two companies are the same.
- `ClonePlan::PACKAGE_TABLES` (`company_user`, `company_user_roles`, `roles`,
  `company_user_qualifications`, `sso_training_clone_rows`) count as not copied, with reasons.

### The shared test every app with a cloner runs

```php
use Unified\SsoClient\Testing\AssertsTrainingClonePlan;

public function test_every_agency_table_is_decided_for_training_clones(): void
{
    $this->assertTrainingClonePlanCoversEveryTable(); // or (plan: ..., companyColumns: ['company_id', 'agency_id'])
}
```

It fails when a table with a company column (default `company_id`) is in neither list (listing every one,
so a new table has to be decided on), when a copied table or column does not exist, with no cloner
bound, and when an id would be copied as it is: a raw (`columns` or `shared`) column with a foreign key
(`Schema::getForeignKeys`) to a copied table or to any table with a company column, or any `columns()`
column ending in `_id` not declared with `shared($column, $reason)`. A not-copied table needs a reason: `skip()` refuses a blank one. Tested by
`tests/Feature/Training/TrainingClonePlanTest.php`.

## Tests

`tests/Feature/Training/`: `TrainingLinkSyncTest` (sign-in, `company.updated`, `user.updated`, missing vs
null, before the migration), `TrainingMessagesTest` (web session, security codes, recipients rule, pinned
company, a job queued from a training session in a real `queue:work`, errors send), `TrainingCloneTest`
(not supported, confirmation refusals, main never written, filters, remaps, repeat runs, link changed),
`TrainingClonePlanTest` (plan rules and the shared test), `TrainingBannerTest`.

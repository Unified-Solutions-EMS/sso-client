# Training accounts (DEV-415)

Covers: the training link on the app's companies (`training_for_sso_company_id`, `isTraining()`), the
message stop for texts, emails and push notifications, the training banner, the Switch to Training / Switch to
Live links and `user.company_switched` (DEV-423), and the
`training.clone` contract with its allow list and shared test.

Read when your task touches: `src/Training/**`, `src/Concerns/KnowsTrainingAccount.php`,
`src/Contracts/SecurityMessage.php`, `src/Testing/AssertsTrainingClonePlan.php`, `training.clone`,
`training_for_company_id`, `<x-unified-training-banner />`, `<x-unified-training-switch-links />`,
`TrainingSwitch`, `user.company_switched`, `switch_company`, any code that sends a person a text,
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

## Banner, Switch to Training and Switch to Live (DEV-415, DEV-423)

James asked on 2026-12-16 for a banner across the top of every page in a training account, in every
agency-facing app, and Switch to Training / Switch to Live in each app's user menu. SSO's own side is
DEV-421 (sso `TrainingSwitch`, `SwitchAccountController`, `Features/Training/TrainingBanner.tsx`).

### The banner comes with `<x-unified-assistant />`

- **Where:** the component every app already mounts for the Assistant draws it, from the server, in front
  of the widget's script tag. An app gets it by taking the package version; no page changes. It is drawn
  whether or not the Assistant is on (`sso.assistant.enabled`) and whether or not its script loads or SSO
  turns the Assistant off for the person, because it is plain server markup, not built by the widget.
- **Who:** a signed-in person whose selected company (`selected_company_id`) is a training account here.
  Words: **"Training account: {agency}. Nothing here is a real call, patient or claim."** (`{agency}` is
  the main agency's name as this app has it, or the training account's own name when the app has no copy
  of the main agency; SSO's own banner names the training account itself). A **Switch to Live** button
  shows only for people who also belong to the main agency here (`company_user`). There is no close
  button. Live accounts, signed-out pages and visitors get nothing at all (the component's output is
  byte for byte what it was).
- **Never:** in SSO (it draws its own) or the staff-only apps: `sso.training.apps_without_banner`, default
  `['sso', 'crm', 'devops']`, matched against `sso.app_slug`. Apps that published `config/sso.php` get the
  default without republishing.
- **Layout (why this way).** The banner takes real space at the top of the page instead of floating over
  it: an inline script right after the markup moves it to the first child of `<body>`, marks
  `<html data-unified-training>` and keeps `--unified-training-banner-height` on `<html>` equal to its
  height (a `ResizeObserver`; about 33 to 37 px on a wide screen, 53 to 81 px at 390 px where the words wrap).
  A floating strip would cover every app's top bar; taking space pushes an in-flow top bar (Crew's and
 any other `AppLayout` built the same way) down by itself. Two things a page can still do wrong, and what the package does:
  1. **A top bar pinned with `position: fixed` at the top** (CloudPCR's phone header, `fixed top-0`) would
     sit on the banner. The script finds a fixed element over the banner (probing three points across it,
     after layout, on resize and on page changes) and moves it down by the banner's height
     (`top: calc(var(--unified-training-banner-height, 0px) + <its own top>)`, marked
     `data-unified-training-offset`). Full-height layers (over 40% of the window: drawers, scrims, the
     Assistant) are left alone. A shell that offsets itself with the variable is not touched.
  2. **A shell sized to the window** (`h-screen` / `h-[100dvh]` body with a child at `h-full`, or a main at
     `h-[calc(100vh-3rem)]`) now runs past the bottom of the window by the banner's height: the last
     strip of the sidebar or list is cut off, and a full-height map loses its bottom edge. Only a
     training account is affected. The app fixes it with the variable (below), in the pull request that
     takes the version. Overlays the app pins under its own top bar (`fixed top-12` menus) need the same.
  Without JavaScript at all the banner stays fixed across the top of the window (it then covers the top
  bar; no Unified app works without JavaScript). It also survives Livewire `wire:navigate` (the new page's
  banner replaces the old one) and Inertia visits (it sits outside the Inertia root). Verified 2026-12-19
  in real built copies of Crew-Scheduling (Inertia, Laravel 13) and CloudPCR (Blade and Livewire, Laravel
  11) at 390, 768 and 1440 wide.
- **`<x-unified-training-banner />` (the optional component, DEV-415)** draws the same banner where the
  app puts it (optional `:company`; extra attributes merge onto the strip), sets the same variable, and
  does not move itself. One banner per page: whichever of the two components renders first draws it and the
  other renders nothing for that request (`TrainingBanner::DRAWN` request attribute), so an app that mounts
  both never shows two.
- Code: `Training\TrainingSwitch` (the state), `Training\View\Components\TrainingBanner::claim()`,
  `resources/views/components/training-banner.blade.php`, `Training\TrainingBanner::text()` /
  `sentence()` for the words.

### The menu links

`Training\TrainingSwitch::current()` (or `::for($user, $companyOrLocalId)`) answers for the signed-in
person and the selected company, from this app's synced tables only:

| Selected company | Person also belongs to | Link |
|---|---|---|
| a training account | its main agency | **Switch to Live** |
| a main agency | one of its training accounts | **Switch to Training** |
| a main agency | several of its training accounts | **Switch to {name}**, one each, by name |
| anything else, or a staff-only app | | none |

Every link is `{SSO_BASE_URL}/switch-account?to={ssoCompanyId}&app={sso.app_slug}` (`TrainingSwitch::url()`),
a plain link: SSO moves the person at once for a page load from a unified-apps.com app and asks first for
anything else, re-checks that the move is allowed (refusing with "That account is not available."), sends
them back to this app in the other account, and this app signs in again through the usual SSO handshake
(no password). SSO, not this app, is the authority: a stale local copy can at worst show a link SSO turns down.

- **Inertia apps:** in `HandleInertiaRequests::share()` add
  `'training' => fn () => \Unified\SsoClient\Training\TrainingSwitch::current()->toArray()`. Shape:
  `{is_training: bool, banner: string|null, live: {name, url}|null, links: [{label, url}]}`. Render
  `training.links` in the user menu (desktop and phone) as plain `<a href>` items.
- **Blade / Livewire apps:** `<x-unified-training-switch-links class="...the menu item classes..." />`
  in the user menu: one `<a>` per link with those classes, nothing when there is no link.
- **What it reads (checked 2026-12-19):** `companies.training_for_sso_company_id` (written at sign-in, on
  `company.updated`, `user.created` / `user.updated`, as above) and `company_user`, which the sign-in sync and
  user webhooks keep to the companies where the person has a role in **this** app (SSO leaves out
  companies with No access here). That is exactly what SSO's switch also requires to land in this app, so
  nothing is missing. Not known locally: whether SSO can sign either company in (suspended agencies) and
  impersonation limits; SSO refuses those. A person in a pair who has never signed in to this app since
  the link was made has the link already (company events carry it) but their own `company_user` rows only
  as fresh as their last sign-in or user webhook.
- **Cost:** with no training account anywhere in the app (`TrainingMessages::anyTrainingAccount()`,
  memoized 30 s per process) neither the banner nor the links run a query. Otherwise one to three small
  queries per page.

### Other open sessions follow the switch (`user.company_switched`)

SSO sends `user.company_switched` `{user, company, from_company_id, switched_at}` to the apps of the agency
the person moved to (HMAC as every event, same `/api/sso/provision` endpoint, nothing new). The app the
person switched from moves by the sign-in handshake. This event moves their **other** sessions here
(another browser, a phone): the handler queues a `switch_company` session action and each session still on
the old account moves on its next page, the way a role change reaches every open session
(`EnforceSsoSessionActions`, `sessions-and-security.md`). Answers (always 200):
`{"status":"ok"}`; `{"status":"ignored","reason":"not_a_member"}` when the person has no access to the named
company here (they stay where they are); `unknown_user_or_company`; `unknown_from_company` (also when
`from_company_id` is null); `older_than_queued` (a late delivery of an earlier switch).

Known limit: the payload does not say whether a staff member made the switch while impersonating, so the
impersonated person's own sessions here on the old account move too (only ever within their own pair).
SSO could add `impersonating` to the payload if that matters.

### What each app does in the pull request that takes the version

1. `composer update unified/sso-client --prefer-dist` (and `php artisan migrate` if DEV-415's migration has
   not run yet). The banner then appears in training accounts on every page that mounts
   `<x-unified-assistant />`.
2. Add the two menu links: the Inertia shared prop plus the menu items, or the Blade component, as above.
   CloudPCR and Billing do this with DEV-416 and DEV-417.
3. Offset what is sized to the window, with `var(--unified-training-banner-height, 0px)` (0 in a live
   account, so live pages do not change):
   - a shell child at `h-full` inside an `h-screen` / `h-[100dvh]` body: `h-[calc(100%-var(--unified-training-banner-height,0px))]`
     (CloudPCR `layouts/app.blade.php`: `<div class="flex h-full">`; University the same);
   - a main at `h-[calc(100vh-3rem)]`: `h-[calc(100vh-3rem-var(--unified-training-banner-height,0px))]`
     (Crew `AppLayout.tsx`, also `md:h-[calc(100vh-5.75rem)]`);
   - overlays pinned under the top bar, `fixed top-12`: `top-[calc(3rem+var(--unified-training-banner-height,0px))]`
     and their `max-h-[calc(100vh-3rem)]` likewise (Crew's phone menu);
   - full-screen pages and maps sized with `100vh` (CloudPCR's chart, CAD's dispatch board): the same
     subtraction. Check each at 390, 768 and desktop in a training account.
4. **University and the wiki** do not mount `<x-unified-assistant />`. Each adds one line as the first
   child of `<body>` in its signed-in layouts: `<x-unified-training-banner />`
   (University `resources/views/layouts/app.blade.php`; the wiki `resources/views/components/layouts/wiki.blade.php`
   and `components/layouts/training.blade.php`). University's body is `h-screen overflow-hidden` with
   `<div class="flex h-full">`, so it also takes the step 3 offset on that div; the wiki's body scrolls and
   needs nothing else. They add the menu links like any Blade app.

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
`TrainingClonePlanTest` (plan rules and the shared test), `TrainingBannerTest`, `TrainingSwitchTest` (banner from
`<x-unified-assistant />`, with and without the Assistant, the button, staff-only apps, unknown company, one
banner when both components are mounted, menu links and the Inertia shape, no query without training
accounts), `CompanySwitchedWebhookTest` (other sessions move once on a page load, non-members and unknown
companies refused, late deliveries, the app's own role loader, Inertia full reload, impersonation).

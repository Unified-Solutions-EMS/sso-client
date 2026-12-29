# Unified Solutions — Dev Team Guidelines

Living document. Conventions for how we build across the Unified Solutions platform. Everyone working in `/Sites/*` should follow these unless there's a deliberate, documented exception.

Owner: James Kenworthy. Amend via PR to this file when a pattern changes or something new is decided.

**Canonical copy:** `docs/DEV_GUIDELINES.md` in the `Unified-Solutions-EMS/sso-client` repo. Every app repo carries a synced copy at its root (`DEV_GUIDELINES.md`, loaded from the repo's `CLAUDE.md`) so agents working from a single repo inherit these rules without the rest of the workspace. After editing the canonical copy, re-sync the app-repo copies (James's workspace has `/Sites/sync-dev-guidelines.sh` for this). On app-specific detail the repo's own `CLAUDE.md` wins; on platform-wide policy this file wins.

---

## 1. Platform map

- **SSO** (`/sso`) — hub. Users, companies, roles, OAuth (Passport), webhook dispatch. Laravel 13 + Inertia 3 + React 19 + Tailwind 4 + Octane (cutover 2026-10-06; Filament and Livewire removed). Staff `/admin` is React too.
- **CloudPCR** (`/cloudpcr`) — ePCR. Laravel 11 + Filament 3 + Livewire 3 + Alpine. Owns the legacy SQL Server connection.
- **HR** (`/HR`) — personnel system of record. Does not connect to the legacy SQL Server (§9).
- **CAD** (`/CAD`) — dispatch. Laravel 13 + Inertia 3 + React 19; Livewire and its Blade form components were removed in DEV-405 (on `alpha` since 2026-12-23, reaching stable with that release). CAD has no sign-in page of its own; `/login` only hands over to SSO.
- **Fleet-Management**, **Crew-Scheduling**, **Fire**, **CheckSheets**, **Drug-Tracking**, **Truck-Checks** — other downstream apps.

SSO is the source of truth for users + companies. Every other app is a consumer.

---

## 2. Auth and integration

- **User auth across apps:** OAuth2 Authorization Code via Passport in SSO. Apps use the `unified/sso-client` Composer package; verify its version is pinned in every app's `composer.json`.
- **Server-to-server:** Shared symmetric keys, not OAuth.
    - `CORE_APP_API_KEY` — same value in every app. Used to authenticate internal cross-app HTTP calls (e.g. SSO → CloudPCR's `/api/internal/*`).
    - `SSO_WEBHOOK_SECRET` — one value per app, NOT shared across apps. It must equal that app's `applications.webhook_secret` row in SSO (generated per application; `/admin` application secret actions or `php artisan applications:mint-credentials {slug}` print it). SSO HMAC-signs every webhook (and its signed calls to the app) with the receiving app's own secret, and the app verifies with `config('sso.webhook_secret')`. Apps never sign webhooks to each other with it.
- **New internal endpoint checklist:**
    1. Route under `/api/internal/*` (or `/api/integrations/*` for long-standing integrations).
    2. Middleware that validates `X-API-KEY` / `Authorization: Bearer` against `CORE_APP_API_KEY`.
    3. Document the endpoint in the receiving app's CLAUDE.md and in `MIGRATION_TOOLS.md` if it's part of migration.

### 2a. Agency-status contract (Assistant / coding-agent surface)

Every app exposes one shared endpoint that lets SSO ask "what's the state of company X inside your app?" The SSO MCP server composes responses from all 14 apps to give the Unified Assistant and the coding agent a unified view of a customer.

- **Route (provided by `unified/sso-client`):** `GET /api/internal/agency-status/{ssoCompanyId}` — `CORE_APP_API_KEY` auth via the package's `ValidateCoreApiKey` middleware. Apps do not register the route themselves.
- **Per-app work:**
    1. Implement `Unified\SsoClient\Contracts\AgencyStatusProvider` in `App\Sso\<App>AgencyStatusProvider`.
    2. Bind it in `AppServiceProvider::register()`:
       `$this->app->bind(AgencyStatusProvider::class, <App>AgencyStatusProvider::class);`
    3. Confirm `config('app.core_api_key')` is wired to `CORE_APP_API_KEY` env.
- **Response shape:** `app_slug`, `is_active`, `last_activity_at` (ISO 8601), `active_user_count` (30-day), `app_version`, `health` (`ok` / `degraded` / `down` / `unknown` + `open_incidents`), `depends_on` (array of app slugs), `extension` (app-specific blob). Use the `AgencyStatusResponse::active(...)` and `::notProvisioned(...)` factories — don't hand-construct.
- **`is_active=false` is a normal answer**, not an error. If the company has no presence in this app, return `AgencyStatusResponse::notProvisioned(...)` with HTTP 200.
- **`depends_on` matters.** Truck-Checks depends on Crew-Scheduling and Fleet-Management; CloudPCR depends on Billing; etc. Declare it so the SSO MCP can auto-pull related apps' status when the Assistant asks about one. Don't lie about dependencies — under-declared means the Assistant gives partial answers, over-declared means wasted fanout.
- **HIPAA:** the `extension` blob may contain PHI/PII (patient counts, run summaries, etc. are fine; patient identifiers, run sheet text, attachments are not). Apps return raw data; the SSO MCP server is the redaction boundary before anything reaches the Assistant's model or an external coding agent. **Don't redact at the app level** — that loses information SSO might legitimately need.
- **Tenancy:** see §4a — looking up the local company by `sso_company_id` is the canonical "authoritative source" case. `withoutGlobalScopes()` is allowed as long as the very next clause filters by `company_id`.
- **No SQL Server needed:** the endpoint is a sync MySQL read with no `pdo_sqlsrv` requirement, so it works the same on every app.

### 2a.1 Health contract (DevOps Health page)

- **Route (provided by `unified/sso-client`):** `GET /api/internal/health`, `CORE_APP_API_KEY` auth through `ValidateCoreApiKey`. **Apps add nothing**: no route, no binding, no env (optional: `SSO_HEALTH_STORAGE_CHECK=false` when the web process cannot write the default disk).
- **Answer:** always 200 JSON within about 2 s: `app_slug`, `channel`, `version`, `environment`, `php`, `laravel`, `time`, overall `ok`, then one block per check (`database`, `cache`, `storage`, `queues`, `failed_jobs`, `scheduler`, `slow_queries`). A failing check is `{ok: false, error: <fixed sentence>}`; a driver that cannot tell answers `null`. No PHI, SQL values, job payloads, exception messages, hosts or user ids, ever.
- **Slow queries** are exact counts from a package listener (threshold `SSO_HEALTH_SLOW_QUERY_MS`, default 500), independent of Sentry's sampling. **The scheduler heartbeat** exists only on channels allowed to schedule; beta and alpha report `expected: false`.
- The DevOps app calls each deployment once per sweep at its own base URL. Detail: the package's `docs/agents/internal-endpoints.md`.

### 2b. Roles & permissions (RBAC)

Platform-wide RBAC has two axes. **SSO is authoritative for identity, role assignment, and the role-name catalog; each app owns what a role *means*.**

- **Universal role-name catalog** lives in SSO (`roles` rows with `company_id IS NULL`: Admin, User, Billing, …). Managed by Global Admins in `/admin`. Apps do not invent role names; agencies do not either (yet).
- **Per-app assignment:** SSO stores one role per `(user, company, application)` in `user_application_roles`. Agency admins assign these in SSO's `/system` user manager (per-app selectors + "set all" shortcut). So a user can be Admin in HR but User in CloudPCR.
- **Role → permission mapping is app-owned.** Each app maps role names → Spatie permissions in its own code (`database/seeders/RolesAndPermissionsSeeder.php` from an app-local `app/Authorization/RoleMap.php`), right next to the `$user->can('…')` checks it protects. SSO never stores permissions.
- **Staff roles** (Global Admin, Liaison, Support, Billing Ops, Read-only, Impersonate Staff) are global, stored in SSO (`staff_roles` / `user_staff_roles`), assigned to any user in `/admin`. They **replace email-domain gating**: `canAccessPanel()` and any "is this Unified staff?" check use `isStaff()` / `hasStaffRole()`, never an `@unified-solutions.io` string match. Impersonation (SSO `/admin/companies/{id}` → Users → Impersonate) is Global Admin only, and a staff-role target additionally requires the actor to hold **Impersonate Staff** (`User::canImpersonate()`), so a handful of named people can reproduce bugs internal users report. **Staff role ≠ cross-tenant data access** — it grants admin-panel reach only; it must NOT bypass `HasCompanyScope` in user-facing HTTP paths (see §4a).
    - **Documented exception — clinical-roster import hygiene.** When keeping Unified internal accounts out of an *agency's clinical roster* (NEMSIS `dem_personnel`) during legacy/Core personnel imports, matching the internal email domains **is** allowed, because `staff_roles` is unreliable for legacy-imported users (it is only populated once SSO syncs a staff-role assignment, which many internal accounts never had). Use the single shared helper `User::isInternalStaffEmail()` (matches `@unified-solutions.io` / `@cloudpcr.net`), not ad-hoc `str_ends_with` calls. This exception is **import-time roster hygiene only** — it must never be used for access/authorization decisions, which still go through `isStaff()`.
    - **Documented exception — two-step verification for internal accounts (James, 2026-11-23, UNI-1793).** SSO holds every Unified internal account to the staff two-step rule (an authenticator app from the staff date; a text message alone does not count): anyone with a staff role **or** an internal email address (`User::isInternalStaffEmail()`, so the billing services team, who sign in with Unified addresses and work in agency data before they hold a staff role, are covered). The email match here **only ever adds a sign-in requirement**; it never grants access, reach or a staff surface. Access, `/admin` and every "is this Unified staff?" decision still go through `isStaff()` / `hasStaffRole()`, and impersonation stays tied to `canImpersonate()`. The durable fix for an internal account is assigning the right staff role, not widening this match.
    - **Documented exception: leaving Unified team accounts out of an agency's lists of people (James, 2026-12-28, DEV-899).** Unified staff are real members of the agencies they support and keep every access they have, but an agency sees only its own people: every list of people an agency sees (a users page, a people picker, a roster, a crew or recipient list, a count of users or administrators, a text or email sent by role or to everyone) leaves out anyone with a staff role **or** an internal email address, because many internal accounts hold no staff role. The exception to the exception: inside an agency SSO marks internal (`companies.is_internal`, mirrored to every app by the package) everyone is shown, since that is how our team tests and Unified Billing's people are its staff. Use the shared call only: `User::query()->agencyPeople($company)` on a query that already filters by membership, `UnifiedTeam::exclude($query, $company, 'users')` for a joined or base query, `$user->isHiddenFromAgencyLists($company)` for one person (`Unified\SsoClient\Staff\UnifiedTeam`, `SyncsCompanyRoles`). No app writes its own copy. It is a rule for lists only: it never removes a membership, never decides access, sign-in or impersonation, and never hides a name on a record the person really worked on (crew on a chart, posted by, uploaded by) or a saved value that already names them. Staff `/admin` pages show everyone.
    - **Approvals under impersonation.** SOP approvals (SSO `/system` → SOPs) are refused while impersonating: activating an SOP adopts the agency's own policy text, which only the agency can decide. "Set up an app" plans may be approved while impersonating, because they make the same settings and qualification changes staff can already make through the Settings and Qualifications tabs, and "set it up for me on a call" is the main onboarding use. The approval records both people (the staff approver, plus "as user {id}" for the impersonated admin), and any change flagged as needing extra care (`danger`) cannot be confirmed while impersonating, so a change that fans out to everyone at the agency still needs the agency's own click.

**Per-app consumer rules (`unified/sso-client`):**
- Set `SSO_APP_SLUG` (or `config('sso.app_slug')`) to this app's registry slug.
- `use Unified\SsoClient\Concerns\SyncsCompanyRoles` on the `User` model (requires Spatie `HasRoles`). It provides `loadRolesForCompany()`, `hasRoleInCompany()`, `companyRoleNames()`, and staff helpers `isStaff()/hasStaffRole()/isGlobalAdmin()` reading the package-managed `users.staff_roles` column. Delete any hand-rolled copies.
- Call `$user->loadRolesForCompany($companyId)` after login / company switch / impersonation so Spatie answers for the active tenant. A role change SSO sends while the person is signed in (`user.app_role_changed`, or a changed role or removed company inside `user.updated`) is applied by the package on their next request (No access to the selected company sends them back through SSO to pick another), so apps add nothing for it; an app's own `loadRolesForCompany()` override is the one called.
- **Check permissions, not role names** in new code: `$user->can('schedule.manage')`, not `hasRoleInCompany('Admin', …)`. Role names are an assignment detail; permissions are the contract.
- `/api/user` sends `companies[].roles` (this app's role names), `companies[].appRole`, and top-level `staffRoles`. The package syncs roles into `company_user_roles` and staff roles into `users.staff_roles`. The `['Admin','User']` whitelist is gone — any role name SSO sends flows through.

### 2c. Security events (attack monitoring)

Every app reports security events to SSO's `security_events` table via the sso-client `SecurityEvents` facade — the attack-monitoring counterpart of the metrics pipeline. SSO evaluates alert rules over the stream and notifies staff.

- **Zero config for wired apps:** endpoint derives from `SSO_BASE_URL` (`/api/internal/security-events/ingest`, `CORE_APP_API_KEY` auth); app key falls back to `METRICS_APP_KEY` → `SSO_APP_SLUG`.
- **Auto-recorded by the package** (no per-app work): `auth.failed_login` / `auth.lockout` / `auth.password_reset` (Laravel auth events), `internal_api.auth_failed` (`ValidateCoreApiKey` rejections), `webhook.signature_failed` (HMAC endpoints).
- **App-emitted events:** call `SecurityEvents::info|warning|critical('event.name', [...])` for domain signals — the load-bearing ones are cross-tenant enumeration (`tenant.cross_scope_404` when a model-bound route 404s on another tenant's id) and PHI-volume signals (`phi.export`, `phi.bulk_view`) at export/download choke points. Context must not contain PHI — record counts and ids, never patient data.
- **Severities:** `info` (audit trail), `warning` (alert on velocity rules), `critical` (alerts immediately — reserve for guaranteed-true-positives like honeytokens).
- **Honeytokens:** `SECURITY_HONEYTOKEN_KEYS` = comma-separated decoy API keys (plant where an attacker would harvest them; never valid credentials); `SECURITY_CANARY_EMAILS` = decoy account emails. Any use records a critical event. Don't reuse a honeytoken value across apps once tripped — rotate it.
- **Repeats are grouped (2026-12-08).** The package sends the first occurrence of an event at once, then counts identical repeats (same event, severity, route, source address, agency, user and cause) in the shared cache and sends one summary with `count`, `first_occurred_at` and `last_occurred_at` when the window (default 5 minutes) ends. Critical events, honeytokens and canary logins are never grouped, and SSO's velocity rules sum `count`, so alerting is as strong as with single events. A cache error, a non-shared cache or a sync queue falls back to sending every event on its own.
- Recording is best-effort and fail-silent, same contract as Metrics: it must never break the calling request — the send job swallows every failure because on a sync queue it runs inside the request. Recording defaults to OFF while running unit tests (real HTTP from app suites is noise); tests of the pipeline itself set `config(['security.enabled' => true])`.

### 2d. Unified Assistant (does tasks, answers questions, reaches our team)

One assistant for the whole platform, mounted in every app through `unified/sso-client`. It **does tasks** an agency admin asks for ("put John in the C shift paramedic slot", "add UPMC Hamot to our facilities") and, since 2026-11-16, opens for **every signed-in member of the agency**: crews, dispatchers and billers get how-do-I answers and **Talk to our team**, never changes. It is the only help surface on the platform: Intercom was removed from every app on 2026-11-19, so how-do-I questions are answered by the Assistant from the wiki, and anything it cannot finish goes to **Talk to our team** (a person answers in the same conversation, and by email if the user has stepped away). Reach follows roles, decided by SSO: `full` (agency administrator or staff), `apps` (administrator inside some apps: those apps' tools only), `none` (everyone else: questions and our team only, no app tools, no files until our team has the thread, a per-agency daily ceiling on model turns). The model runs in SSO only; apps expose tools and SSO calls them as the acting user. Package details (routes, contract classes, actor preparation, wire format) live in the sso-client `CLAUDE.md`.

- **Every app mounts the drawer:** `<x-unified-assistant />` (root `app.blade.php` for Inertia apps, main layout for Blade apps). Apps with no tools still get it: SSO's tools, how-do-I answers and Talk to our team work everywhere. No app mounts `<x-intercom-widget />` any more. Needs `SSO_APP_SLUG` and `CORE_APP_API_KEY`, nothing else.
- **Widget fixes ship from SSO.** Every app's `/assistant/widget.js` fetches and caches SSO's copy of the bundle for an hour, so a drawer fix is deployed by deploying SSO; no package bump across the apps. The `dist/assistant.js` committed in sso-client is SSO's own copy and each app's fallback while SSO is unreachable.
- **Tools are app-owned and authorize as the UI does.** Implement `Unified\SsoClient\Contracts\AssistantToolProvider`; each `AssistantTool` checks `$actor->user->can('…')`, acts immediately, returns a customer-facing `summary` and an `undo` call where one tool call reverses it, and returns `confirm(...)` only for changes the app's own UI treats as needing extra care (every write tool accepts an optional boolean `confirmed`). Tool results are read by the model, so no secrets; PHI only when the tool's job needs it. Never log tool `args`.
- **The Assistant never shows internal ids (James, 2026-12-22: "the assistant shouldn't ever report internal numbers to an agency since they wouldn't make any sense to that agency").** It names things the way people see them on screen: unit number, trip number, chart number, a person's name. A bare number or name a tool receives from the model is the value people see, never an internal id: tools look it up by exact visible name or number first, several matches ask "which one?" by name, and there is no fallback to an internal id. Internal ids reach the model only in a clearly marked reference field whose description says it is only for passing back to another action (CAD's `unit_ref`, values like `active_unit_id:N`, is the reference implementation), and never appear in a tool `summary`, a `failed()` message, a confirmation question or a "which one?" option. Each app keeps a test that scans its tools' rendered text for internal ids (CAD's `CadAssistantUnitNumberInNameTest` is the reference), and SSO's prompt carries the same rule. Why: a dispatcher asked for unit 42 and the Assistant acted on the unit whose internal number was 42 (DEV-668, DEV-327).
- **The Assistant never deletes (James, 2026-11-20: "all deletes should be handled by the person requesting it, we should instruct them on how to do it and explain that the agent can't delete for security reasons").** No tool in any app deletes a record, hard or soft: not a visible tool, not a hidden tool, and not a tool that exists only as another tool's `undo`. An add whose only reversal would be a delete has **no Undo** (drop the `undo`, say so in its description), unless the app's own UI has a real non-destructive reversal (deactivate, archive with restore, turn off), which the undo may use. Not deletes, and fine as tools: unassigning someone from a shift or slot, cancelling with the record kept, deactivating or turning off, clearing a setting back to what it was, stock adjustments, restoring a previous value.
- **One read-only `how_to_delete` per app** (SSO's own is `how_to_delete`; an app's is offered as `{slug}__how_to_delete`). It takes what the person wants to delete (an enum of the things that app's own screens can delete, plus free text), changes nothing, and returns a message that starts with exactly "I can't delete things for you. That is a security measure, so deleting stays with you.", then the numbered steps with the real on-screen page and button names (and a link to the page when it can), then the non-destructive alternative the Assistant can do when there is one. A thing the app's UI cannot delete either gets "it can't be deleted" and what can be done instead. Its description makes the model call it for any delete, remove or get-rid-of request in that app.
- **SSO enforces it platform-wide.** The prompt says the Assistant never deletes anything in any app (the staff-only CRM Assistant is the one exception, below); a delete request goes to the app's `how_to_delete` (loading the app's catalog on demand; the tool budget keeps the app in focus's `how_to_delete` even when its whole catalog does not fit), or, for an app with none yet, the opening sentence plus the steps from the guide (`find_help`). It never claims it deleted something and never hands a delete request to our team just because it cannot do it (`hand_off_to_help` turns a `cannot_do` delete request back). The nightly self-check has delete cases (SSO, Crew Scheduling, CloudPCR) that fail on a hand-off or a reply saying something was deleted.
- **Identity is never trusted from the browser.** The widget talks only to its own app's `/assistant/*` proxy, which stamps `sso_user_id` / `sso_company_id` / `app_slug` / `impersonating` from the session. SSO decides who is in (any member of the company; bootstrap answers `enabled: false` for anyone else) and how far the Assistant goes for them (`reach` on the bootstrap); the app does not.
- **Threads and suggestions are SSO's.** Each admin has a current thread plus previous ones (bootstrap lists them, `?conversation=ID` reopens one, `DELETE /assistant/conversation` starts a new one) and SSO sends the "Things I can do" suggestion pills; the proxy forwards the thread id (`conversation` query, `conversation_id` body) and stamps nothing else from the browser.
- **First run is announced until the admin does something.** When SSO's bootstrap says `intro.show`, the widget badges the launcher and, after 1.5 s, shows a small callout above it ("Meet your Assistant", button text from `intro.cta`); the X hides it for the tab only, and SSO keeps sending it on every login until it records the admin's first message. No app code.
- **What our team writes is announced until it is read (James, 2026-12-08).** A teammate's reply, a Halligan update or our team marking a conversation resolved badges the launcher with a count and, after 1.5 s, shows a callout with the sender, the tag and a short excerpt, plus **View reply** (or **View**) to open that conversation. It comes ahead of the first-run callout, the X hides it for the page view only, and it clears everywhere once the person has that message on screen (SSO's per-conversation read receipt; impersonation never clears it). SSO builds the list (`unseen` on bootstrap and the updates poll, which the closed drawer asks once a minute while the page is visible). Never in the staff-only CRM Assistant. No app code.
- **The callout button runs a short walkthrough.** With `intro.show`, SSO may send `tour: {steps: [{text, suggestions}], closing}` (3 curated steps per app, 2 pills each); the button opens the drawer and shows step 1 as a subtle "Walkthrough" bubble with its pills, each reply brings the next step, the closing line ends it. Only that button starts it; progress survives page changes within the thread and New conversation clears it.
- **Visitors on the public website:** with `ASSISTANT_VISITOR_MODE=true` (Public_Website only) the drawer also mounts for guests, who are identified by an anonymous id in the encrypted `unified_visitor` cookie (never by the request body) and reach only tools that implement `VisitorAssistantTool`; any other tool answers "Sign in to do that." for them.
- **Staff-only apps (the CRM, UNI-1830):** with the drawer open in an app SSO marks staff-only (`applications.is_staff_only`), only Unified staff get it (anyone else is `enabled: false`), and it is a different Assistant: that app's own tools plus `find_help`, no account or other app tools, its own threads, no **Talk to our team**, no rating or call request, and the conversation is never mirrored into the CRM inbox. Something it cannot do is offered as a Dev request instead. The CRM's tools authorize with the CRM's own staff permissions; the package's actor resolution is unchanged (the staff member's selected company only satisfies the membership check).
    - **Documented exception: the CRM's agents may delete (James, 2026-12-07: "the CRM doesn't have to play by other assistant rules, it should be able to do anything the user can do, so it should be able to delete and modify and have full control over the CRM as the user it's answering to does").** The never-deletes rule above does not bind the CRM's two agent surfaces: the CRM Assistant in the drawer and the agent server staff connect their own agents to (`/mcp/crm`). Both may delete and modify whatever the acting staff member can on the CRM's own pages, with that page's permission checks and limits (a page that only deletes test records, or only lets the owner delete, limits the agent the same way), recorded under that person's name. They delete only what the person plainly asked to delete, and a delete the page confirms is confirmed in the conversation first. The exception is the CRM's alone, because it is staff-only and holds no agency-side users: every agency-facing app keeps the never-deletes rule, `how_to_delete` and SSO's enforcement unchanged.
- **Tables on the page (DEV-410, 2026-12-16).** A React page registers each DevExtreme grid it shows with `window.UnifiedAssistant.registerDataGrid(id, instance, { title })` (or `registerTable` for another grid), and the Assistant can then filter, search, sort, group, total and show, hide, move or pin its columns with SSO's `change_table` tool. The widget sends column names and view settings only, never a row or a value; SSO checks every column against what the page sent and never calls the app; the widget applies the change and its **Undo** in the browser. It changes no saved data, so it is open to everyone signed in, members included. A page with no registered grid gets "there is no table on this page that I can change". Wiring and limits: the package's `docs/agents/assistant-drawer.md`.
- **Tenancy inside tools:** the package resolves the local company from `companies.sso_company_id` (the authoritative source, §4a), signs the user in on the default guard and sets `session('selected_company_id')` before any tool runs, so `HasCompanyScope` applies as in the UI. A user who is not a member of the named company is refused with a `assistant.tool_denied` security event.
- **Wording (rendered UI, binding):** the feature is **Assistant**; there is no "Help" label any more; never "chat", "bot", "AI" or "support" as a word in the UI (the address support@unified-solutions.io is fine; the one exception is the Halligan tag, below). Subtitle: "Tell me what to do, or ask how something works." (for `reach: none`: "Ask how something works, or talk to our team."; callout "Need a hand? Ask here."). Handoff: when SSO's `ASSISTANT_SUPPORT_ENABLED` is on, "I can't finish this one, but our team can." with the button **Talk to our team**, which hands the conversation to a teammate in the CRM inbox (every conversation is mirrored there either way); their replies show in the drawer with a "Unified" tag, and by email if the user has left. An automated update (a message sent for our team that a fix shipped) shows the sender's name (Halligan) with an **AI agent** tag, never the "Unified" tag, and asks "Is it working for you now?" with the buttons **Yes, it's fixed** and **Not yet**. **Halligan exception (James, 2026-11-21):** Halligan is labelled "AI agent" on every surface (drawer, phone, CRM Inbox, email, text, the public answer page) so people know plainly who is writing; the tag was "Automated update" until then. The exception is Halligan's alone: the Assistant's own name and copy still never say "AI". With the team path off the card reads "I can't do that one, but our team can help." with a **Copy** button (copies the question) and an "Email support@unified-solutions.io" link. Chips: "Undo" / "Undone". §18 applies: no em dashes, US English, no developer words, no tenant-isolation narration. Tool `summary` and `failed()` messages are rendered UI.
- **Replaces** Crew's `SchedulingAssistantAgent` + `AssistantDrawer` and SSO's `SetupWizardAgent` conversation. Reporting's analyst chat, CAD's inline "Suggest units" and CloudPCR's form-configuration wizard are not the admin assistant and stay.

### 2e. Text messages follow the person's choice (James, 2026-12-10)

- **Every text the platform sends a person goes through that person's choice.** Each person turns kinds of texts on or off in SSO My Settings (Phone section); `unified/sso-client` syncs the choices to every app (`users.text_preferences`, package migration) at sign-in and on `user.created` / `user.updated`.
- **Check before sending:** `use Unified\SsoClient\Concerns\ReceivesTexts` on the `User` model, then `$user->wantsText(TextKind::ShiftReminders)` for one person or `User::query()->wantsText(TextKind::AgencyMessages)` for a list. A missing choice means the kind's default.
- **Sign-in, verification and two-step codes are the only exception**: always sent, never in the catalog.
- **A new kind of text is added to the package enum (`Unified\SsoClient\Texts\TextKind`) first**, with a label, a one-line description and a default agreed with James, then sent from the app. Cases are only ever added, never renamed or removed. Detail: the package's `docs/agents/auth-and-user-sync.md`.

---

## 3. Webhooks

- SSO is the only app that dispatches webhooks. Downstream apps implement handlers.
- Every webhook is HMAC-signed with the receiving app's own secret (its `applications.webhook_secret` row in SSO, set as that app's `SSO_WEBHOOK_SECRET`; see §2). Downstream apps MUST verify the signature.
- In CloudPCR-style apps, add new event handlers to `AppWebhookHandler::handle()` via the existing `match` expression. Keep each handler method small; move import logic into a service.
- When you add a new event name, add it to `MIGRATION_TOOLS.md` under "Webhook events".

---

## 4. Multi-tenancy (companies)

- Every tenant-scoped table has `company_id`. Always filter by it.
- Use the existing `HasCompanyScope` trait (CloudPCR, Fire, Billing) or equivalent when adding new Eloquent models. **The trait is the floor, not a nice-to-have.** Any new model with `company_id` must use it before being merged.
- For legacy IDs:
    - SSO: `companies.legacy_tenant_id`
    - CloudPCR: `companies.core_tenant_id` + `companies.sso_company_id` (distinct from legacy)
    - Never conflate the two. SSO's ID ≠ legacy ID.

### 4a. The `withoutGlobalScopes()` rule (HIPAA boundary)

`Model::withoutGlobalScopes()` removes the `HasCompanyScope` filter and turns the next query into a cross-tenant query. That's a leak waiting to happen. Two-rule discipline:

1. **In user-facing HTTP code (controllers, Livewire components, Blade views, web routes), do not use `withoutGlobalScopes()`.** Use `Model::query()->find(...)` and let the scope filter by `session('selected_company_id')`. A cross-tenant id will resolve to null / 404, which is the correct behavior.
2. **In webhook / internal-API / job / console code, `withoutGlobalScopes()` is allowed BUT the very next thing you write must be `->where('company_id', $authoritativeCompanyId)` or equivalent.** "Authoritative" means the company id came from a verified source — the HMAC payload, the import batch, the parent record — not user input. If you can't name the authoritative source, you have a leak.

If you need to bypass `HasAgencyScope` (e.g. to load a claim regardless of which agency is in the picker), use the named form: `->withoutGlobalScopes(['agency'])`. That preserves company isolation.

### 4b. Fail-closed scope behavior (Billing)

Billing's `CompanyScope` is hardened to fail closed during HTTP requests:

- **Authenticated user with `selected_company_id`** → scope filters by that company.
- **Authenticated user with no `selected_company_id`** → scope returns ZERO rows. Picking a company is a precondition to seeing any tenant data.
- **No authenticated user (webhook, internal API, public route)** → scope is a no-op. The controller is responsible for filtering by the authoritative company id from the request payload (token, HMAC, etc.).
- **CLI / queue / unit-test contexts** (no bound HTTP route) → scope is a no-op. Jobs and commands manage their own scope.

If you copy Billing's scope into another app, copy this contract too. Anything looser is a leak.

### 4c. Defense tests

Each app should keep a `tests/Feature/Tenancy/CrossTenantIsolationTest.php` that:

- Seeds two companies, two users, and one of each PHI/tenant-scoped model in each.
- Asserts every public dashboard route logged in as User A only renders Tenant A data.
- Asserts every model-bound action route returns 404 (not 403, not 200) when User A tries to act on a record id that belongs to Tenant B.

Treat this test as load-bearing: never delete or weaken it; if it fails, fix the code, not the test.

---

## 5. Admin vs agency UI

- `/admin` routes in any app are for **Unified Solutions staff only**, not agency staff.
- Agency-level management (users, settings for one company) goes in the app's regular Filament panel / Livewire pages behind agency auth, never under `/admin`.
- **Prefer impersonation over new `/admin` cross-tenant resources.** When staff need to look something up *for* a customer (support calls, "find X for this agency"), use the existing impersonation flow (SSO `/admin/companies/{id}` → Impersonate) and operate through the normal agency UI. Only build an `/admin/<entity>` resource when the task genuinely can't be done as the customer (platform config, cross-customer reports, billing reconciliation).

---

## 6. Filament

- Match the Filament major version of the app you're editing. Do not upgrade silently.
- Namespace reference (Filament 5):
    - Form fields: `Filament\Forms\Components\`
    - Layout: `Filament\Schemas\Components\`
    - Actions: `Filament\Actions\` (never `Filament\Tables\Actions\` etc. in v5)
    - Icons: `Filament\Support\Icons\Heroicon` enum
- Use `static::make()` factories and `Closure` configuration. Use `Get $get` for conditional visibility.
- Always call `php artisan make:` to scaffold resources/pages — don't hand-write.
- For relation managers, add `searchable()` and `sortable()` to every column that maps to a real column. For computed / relationship-aggregate columns, implement the `searchable(query: fn)` and `sortable(query: fn)` callbacks rather than dropping them.

---

## 7. CloudPCR-specific frontend conventions

- **Never use native `<input>` / `<select>` with `wire:model`** for ePCR data fields. Use `x-pcr-text` and `x-pcr-select` components. These wrap the styling, validation, and Alpine behavior we rely on. (CAD used these too until its React move, DEV-401..405; it now follows the React rule in §20.)
- **Never use `x-searchable-select`** for PCR fields — deprecated in favor of `x-pcr-select`.
- All forms use the custom `x-nemsis.*` modal/field components, not Filament's native forms.
- City fields store GNIS `feature_id` (integer kept as string). County fields store 5-digit ANSI/FIPS.
- Alpine + Google Maps: keep map instances in closure variables, NOT in Alpine reactive `x-data`. Maps break when proxied.

---

## 7a. ePCR form parity (web ↔ mobile)

This rule is about the **ePCR form specifically** — not other CloudPCR forms (settings, admin, etc.). The ePCR form lives in two places: the web app (`/Sites/cloudpcr`) and the Unified Mobile app (`/Sites/Unified-Mobile`). Parity between them is permanent policy (rule updated 2026-08-25; the old ask-first rule is gone).

- Whenever you change an **ePCR form** field, layout, validation rule, or option set in one of these apps, **apply the same change to the other app in the same task — no need to ask.** A task is not done until both apps have the change (both PRs open). This applies in both directions (web → mobile and mobile → web).
- Platform mechanics may differ (Blade/Alpine vs React, offline save queue), but the user-facing behavior must match.
- **Release cadence differs.** Web ships on merge as usual. Mobile app **builds/store releases are batched to one per week, cut Friday at end of week** — every store update restarts the app-review process, so shipping daily would keep resetting approval. Merge mobile PRs as they become ready; the Friday build picks up everything merged that week. Any backend/web change a mobile change depends on must be deployed before that Friday build ships.

---

## 7b. Crew-Scheduling-specific notes

- **Stack (post-cutover 2026-08-05, PR #9):** Laravel 13 + Filament 5 (staff `/admin` only) + Inertia + React 19 + Octane + FullCalendar 6. Deployed on **Laravel Cloud** (push-to-deploy on `main`). The old Livewire/Alpine UI and Vapor deployment (`vapor.yml`, project `schedule`) are gone — do not resurrect either.
- **Roles are per-company, not global.** Spatie `HasRoles` is present, but role assignments live in the `company_user_roles` pivot. After login / company switch you MUST call `$user->loadRolesForCompany($companyId)` to hydrate Spatie's role cache for the active tenant. Checking `$user->hasRole(...)` without this will give wrong answers after impersonation or company switch.
- **Session-scoped tenant.** The active tenant is `session('selected_company_id')`. All tenant-scoped queries must read from this (see `Preference::where('company_id', $companyId)` pattern in `routes/web.php`). Impersonation sets `impersonator_id` + `impersonated_company_id` in session — don't break those.
- **Schedule UIs are FullCalendar (React), not Filament tables.** The Inertia pages render FullCalendar and hit the preserved JSON feed controllers (`ShiftController@index`, `MyScheduleController@index`, `OpenShiftsController`, `TimeOffCalendarController@events`). Do not convert these to Filament resources.
- **Integration endpoints other apps hit** (all under `routes/api.php`, `core.api` middleware = `CORE_APP_API_KEY`):
    - `GET /api/integrations/truck-checks/crew-roster` and `/shift-templates` — consumed by Truck-Checks.
    - `GET /api/integrations/crew-scheduling/week` — generic weekly schedule feed.
    - `POST /api/integrations/crew-scheduling/punch`, `GET /punch-state` — punch clock API.
    - `POST /api/sso/punch` — HMAC-signed from SSO, **not** `core.api`. Uses `SSO_WEBHOOK_SECRET`-style signature; no auth/CSRF middleware.
- **Magic login is gone (2026-08-05).** `/company-login/token` predated SSO and was removed after a production check found no real usage (one self-test token from 2025-03; no producer anywhere — SSO never minted these). Entering a company happens through the normal SSO OAuth redirect with an `intended` URL.
- **Trial tenants:** `TrialDataSeeder` / `TrialDataPurger` + `RunTrialSeeder` / `RunTrialPurger` jobs manage demo data. If you add new tenant-scoped tables, update the purger so trial resets stay clean.
- **Metrics:** usage metrics go through the `unified/sso-client` package — `Unified\SsoClient\Metrics\Facades\Metrics` for domain emits (pass `local_company_id` / `local_user_id` in context; the package translates to SSO ids via `companies.sso_company_id` / `users.sso_id`) and `Unified\SsoClient\Metrics\Middleware\TrackSessionMetric` appended to the `web` group for session heartbeats. Config is env-driven (`METRICS_ENDPOINT`, `METRICS_APP_KEY` = the SSO registry slug, auth via `CORE_APP_API_KEY`). The old app-local `Services/Metrics/MetricClient` stack is deleted — don't reintroduce it. This applies platform-wide, not just Crew: every app reports metrics, and SSO's nightly `RollupMetricEvents` job feeds the Reporting `/admin` usage grids.

---

## 8. NEMSIS exports

- Never emit an `<?xml ?>` declaration on EMS/DEM XML output. NEMSIS consumers reject it.
- Use the `NEMSIS-v3.5.0-EMS-BILLING` template for full exports (includes signatures and file attachments).
- `dem_personnel.is_ems_personnel = false` rows are non-clinical attendants (dispatch, billing, office staff; anyone who rides on calls, including drivers without a certification, is EMS personnel). They are selectable on the PCR crew picker for visibility but **must be excluded** from both the DEM `dPersonnel` registry and the per-PCR `eCrew` section. Don't reintroduce them into either export — see `cloudpcr/app/Services/Nemsis/DemXmlBuilder.php` and `EmsXmlBuilder::buildRepeatingSection()`.
    - **Documented exception: the Billing copy of a Wheelchair Transport chart (James, 2026-12-10, DEV-96).** A chart whose call type has `chart_kind = 'wheelchair'` is not an EMS record: it skips NEMSIS, state, agency custom and Close Call Rule checks and is never exported to the state or any state-facing endpoint. Its crew is usually a driver with no certification, so the copy CloudPCR sends to Billing (`EmsXmlBuilder` with `forBilling`, plus the `crew` array in the claim-submit body) **includes** crew who are not EMS personnel, so Billing knows who ran the trip. Every state export, DEM export and EMS chart keeps the rule above unchanged. Outside billing vendors receive the same Billing copy.

---

## 9. Legacy migration

See `MIGRATION_TOOLS.md` for what exists. When adding a new migrator:

- Order rule: **SSO users before anything else.** Downstream apps link to `sso_id`; creating personnel/records before the SSO user exists creates orphans.
- Every importer that creates records owned by a user must either:
    - Listen to `user.created` / `user.updated` webhooks, or
    - Be runnable after-the-fact as a healer command (see `sso:relink-users`).
- Importers MUST be idempotent. Re-running with the same input should not create duplicates or corrupt state.
- Legacy SQL Server (`legacy_pcr` connection) lives only in CloudPCR. If another app needs legacy data, go through CloudPCR's `/api/internal/*` endpoints — do not add the SQL Server connection to other apps, whatever drivers their host offers.

---

## 10. Code style

- PHP 8.4 in SSO. PHP 8.2+ across the stack. Always declare return types and parameter types.
- Use `php artisan make:` for every new file type that has a generator.
- Form validation: dedicated Form Request classes, not inline `$request->validate()` in controllers. Check sibling Form Requests for array vs string rule convention per app.
- Eloquent over `DB::` for reads. `Model::query()` over raw queries. Eager-load to avoid N+1.
- `env()` is forbidden outside config files. Always `config('...')`.
- Never `git commit --no-verify` or skip hooks unless James explicitly says so.
- Run `vendor/bin/pint --dirty --format agent` before considering a PHP change done.

---

## 11. Testing

- Feature tests preferred over unit. `php artisan make:test --phpunit {Name}` in each app.
- For Filament: authenticate first, then `Livewire::test()` / `livewire()`.
- Do not remove or rename existing tests without approval. They're load-bearing.
- Before declaring a change done, run the relevant targeted test file, not the full suite.

---

## 12. Environment / deploy awareness

- **Every app is on Laravel Cloud**, including SSO, CloudPCR (`pdo_sqlsrv` available), Billing, CAD, Fire, Reporting, CheckSheets, Drug-Tracking, Crew-Scheduling, HR, Truck-Checks, Fleet-Management, account, wiki, Transport-Portal, Public_Website, University. Pushing the deploy branch **is** the deploy (push-to-deploy) — a push to `main` on these repos triggers a production build; apps on release channels also deploy `alpha` and `beta` the same way.
- **Vapor is retired (2026-12-07).** HR, Truck-Checks and Fleet-Management, the last apps on it, moved to Laravel Cloud with alpha / beta / stable environments like the other apps; their old `*-staging` hostnames now point at the Cloud production environment. Do not run Vapor CLI commands, and do not add `vapor.yml` or Vapor deploy steps to any repo. Older notes that say an app "runs out of its Vapor staging environment" are history.
- **Session env rule:** every environment sets `SESSION_DRIVER=database` (never `cookie`) and a distinct `SESSION_COOKIE` name. The sso-client session payload overflows cookie limits on the cookie driver → SSO redirect loops and "Request Header Or Cookie Too Large" 400s, and apps on the shared `unified-apps.com` domain must not share a session cookie name (most apps have the same `APP_NAME`, which Laravel's default cookie name is built from).
- **Verify which database you're pointed at before any write.** Convention across SSO / Billing / Reporting / CloudPCR: the default `mysql` connection is LOCAL; a named `mysql_prod` connection (env prefix `DB_PROD_*`) is for read-only prod inspection (plus the narrow changelog dual-write case, §17). Before migrations, seeders, or tinker writes, echo `config('database.default')` + host and stop if it isn't clearly local. Never flip the default connection to prod.
- **Sentry:** backend `SENTRY_TRACES_SAMPLE_RATE` is 0.1 (high-traffic apps) / 0.2 (others) with `SENTRY_TRACE_VIEWS_ENABLED=false` — never set 1.0. `config/sentry.php` nulls the DSN when `APP_ENV` is local/testing; keep that guard. CloudPCR and Billing have custom `traces_sampler` classes for chatty transactions.
  - **Errors are tagged by `unified/sso-client`; apps add nothing.** Every event carries `app_slug`, `channel` (`APP_CHANNEL`) and, on a signed-in request, the user as the SSO user id plus `sso_user_id`, `sso_company_id` and `impersonating` tags. Ids only: never set a Sentry user with an email, name or IP, and do not reuse those tag names for anything else.
- Never add a dependency that changes deploy requirements without raising it.

---

## 13. What not to do

- Don't add feature flags / backwards-compat shims. Change the code.
- Don't add error handling or validation for things that can't happen. Trust internal guarantees.
- Don't leave commented-out old code. Delete it.
- Don't write code comments that explain *what* the code does — good names and small functions handle that. Comment only when the *why* is non-obvious.
- Don't create new markdown docs without an explicit ask.

---

## 14. When a rule conflicts with reality

If you find a convention here that's wrong, stale, or has an undocumented exception: fix the code AND update this doc in the same PR. Flagging it in a PR description is better than leaving the wrong rule in place.

---

## 15. Git workflow

- **Detailed multi-line commit messages.** What changed, why, cross-app coordination notes ("companion change in CloudPCR: …"), and anything subtle a reader needs months later (new env vars, migrations, packages). Git history doubles as the project timeline and changelog source. Trivial single-file tweaks can stay short.
- **Push every commit immediately**, same branch, same repo. An unpushed commit is unreleased work — CI and deploys hang off the remote. If push fails, report the exact error and stop; never retry with `--force`/`--force-with-lease` unless James explicitly asks. Never force-push `main`.
- **Never pipe `git push` through anything** (`| tail` returns tail's exit code, masking a rejected push). Redirect to a file: `git push > push.log 2>&1; echo "exit: $?"`. After background pushes, verify with `git ls-remote origin <branch>` before reporting success.
- **The full test suite runs in CI, not in the pre-push hook (since 2026-10-13).** Lefthook pre-push runs PHPStan only; pre-commit runs Pint on staged files. The suite, the Vite build and a Pint check on changed files run on Blacksmith hosted runners for every PR and every push to `main` (§16a). Wait for the green check on the PR before merging; do not re-add `artisan test` to the hook.
- **A running pre-push hook is still a repo lock.** It checks the working tree, not the pushed commit — no edits or commits in that repo until the push finishes.
- **Check `git branch --show-current` before committing.** Working trees often sit on feature branches; a "push to main" fix committed to a feature branch has to be cherry-picked back out.
- **Red mains:** several repos have pre-existing PHPStan or suite failures on a clean `origin/main` (see each repo's `CLAUDE.md` for the current list). Protocol: run your own change's targeted tests green, confirm the failing tests/phpstan errors reproduce on plain `origin/main` (i.e. they're pre-existing and unrelated), then push with `--no-verify` and say so in the PR; the CI run on the PR shows the same pre-existing failures, which is expected until that repo's cleanup PR lands. That verification step is what authorizes `--no-verify` — never skip hooks just for speed (§10 still stands). Don't fold red-main cleanup into unrelated PRs.
- **Git worktrees need a real `composer install`.** A symlinked `vendor/` resolves `App\` to the *other* checkout's `app/` (Composer hardcodes `$baseDir`), so your worktree edits are silently ignored. `.env` and `public/build` may be symlinked; `vendor` may not.
- **Remove a worktree as soon as its work is merged (James, 2026-12-12).** Once the PR merges, whether you merged it or watched it merge, removing that PR's worktree is part of the same task, not a later cleanup. `cd` out of it first, then in James's workspace run `tools/clean-merged-worktrees.sh --apply <worktree path>`. It removes the worktree only when it has no uncommitted files and its commit is on the default branch or is the head of a merged PR, never passes `--force`, and keeps the local branch. Elsewhere, use `git worktree remove <path>` without `--force`. Never `rm -rf` a worktree, and never remove one you did not create. A worktree with unmerged or uncommitted work stays. The script run with `--apply` and no path sweeps `~/Sites/.worktrees` and skips anything touched in the last hour, because another session may still be in it. Merged worktrees left behind (each with its own `vendor/` and `node_modules/`) filled the disk on 2026-12-12 and stopped agents mid-task.

---

## 16. QA tooling

Every app carries the same stack: Larastan (PHPStan level 5) + Rector + Lefthook, wired as composer scripts `lint`, `lint:test`, `analyse`, `refactor`, `refactor:fix`, `ci`.

- Legacy debt is snapshotted in `phpstan-baseline.neon`. New code must not add errors — fix them, don't baseline them. After refactors that shift line numbers, regenerate the baseline (`vendor/bin/phpstan analyse --generate-baseline phpstan-baseline.neon --memory-limit=2G`) and confirm your own files contribute zero raw errors.
- Lefthook: pre-commit runs Pint on staged files; pre-push runs PHPStan. The test suite runs in CI (§16a).
- **Rector must keep skipping the model-attribute rules** (`FillablePropertyToFillableAttributeRector`, `HiddenPropertyToHiddenAttributeRector`, `AppendsPropertyToAppendsAttributeRector`, `MigrateToSimplifiedAttributeRector`). Keep classic `$fillable` arrays and `getXAttribute()` accessors — the PHP-attribute style needs Laravel 12+ and breaks Larastan property inference.
- **Filament smoke tests:** every new or non-trivially modified Filament resource gets a feature test (`tests/Feature/Filament/{Resource}SmokeTest.php`) that authenticates as staff and asserts index, create, and edit (with a seeded record) all return 2xx, plus a no-data variant for embedded lists. Render-time wiring bugs (undefined Blade vars, broken Livewire embeds) are invisible to unit tests.

### 16a. CI on Blacksmith hosted runners

Every app repo carries `.github/workflows/ci.yml`, which since 2026-11-20 runs on **Blacksmith** (blacksmith.sh) hosted runners. The Blacksmith GitHub app is installed on the `Unified-Solutions-EMS` org for all repositories. Each job gets a fresh x64 virtual machine that is destroyed when the job ends, so there is no box to SSH into, nothing to re-register and no queue behind someone's laptop. The self-hosted **ci-runner** (the Ryzen box, later Docker on James's Mac) is retired: a job that still says `runs-on: [self-hosted, ci-runner]` queues forever.

- **Triggers:** `pull_request` and `push` to `main`. One run per PR head; a newer push cancels the older run.
- **Runner size:** `runs-on: blacksmith-4vcpu-ubuntu-2404` (4 vCPU, 16 GB) is the default. CloudPCR and Bridge use `blacksmith-8vcpu-ubuntu-2404` because their suites run for minutes under paratest. Minutes are billed and the price doubles with each size, so go bigger only where the test step really uses the cores. No paid add-ons (Docker layer caching, sticky disks, static IPs) are in use.
- **Jobs run in a container**, not on the machine: `ghcr.io/unified-solutions-ems/ci-php:8.4` (php-cli + pdo_mysql, intl, zip, gd, bcmath, pcntl, soap, xsl, gmp, exif, sockets, redis, Composer, Node 22). The image is built by the `Unified-Solutions-EMS/ci-images` repo (Dockerfile plus a workflow that rebuilds on change, on demand and weekly). The package is public so workflows pull it without credentials: it holds tooling only, never application code or secrets. To add a PHP version, add it to the matrix in that repo's `build.yml`. Pick the image tag from what `composer.lock` resolves (Symfony 8 needs 8.4), not from `composer.json`.
- **Steps, in order:** checkout (full history) → restore the Composer and npm download caches with `actions/cache` (keyed on both lockfiles; Blacksmith serves the standard action from its own store, no special action needed) → Composer install → Pint `--test --diff=origin/<base>` (changed files only, the same scope the pre-commit hook has always had) → PHPStan → `npm ci` + `vite build` → `php artisan test` (`--parallel` where paratest is installed). Suites that use MySQL (Billing, CloudPCR) declare a `services: mysql:8.4` block and point `DB_HOST` at it; every job gets a throwaway database, so suites never collide.
- **Public repos and the image build stay on GitHub-hosted runners.** `sso-client` and `ai-core` use `ubuntu-latest` or no CI; `ci-images` builds on `ubuntu-latest` too.
- **Required checks are not enabled on `main`** (decision pending with James — enabling them would reject direct pushes to `main` that have not passed CI). Until then the check is advisory: look at it before merging.
- **Adding a repo:** copy the workflow from Crew-Scheduling, change the image tag if the lock needs it, add the MySQL service only if `phpunit.xml` uses `mysql`, slim the Lefthook pre-push to PHPStan, open a PR and wait for the green run. Debug a failing run with `gh run view <id> --log-failed`; run history and per-step timings are also at app.blacksmith.sh.
- **Cost:** the plan includes 3,000 free minutes a month counted at the 2 vCPU rate, so a 4 vCPU job uses them twice as fast and an 8 vCPU job four times as fast.

---

## 17. Changelog (lives in SSO)

Public changelog: SSO `/changelog`, admin CRUD `/admin/changelog-entries`, model `App\Models\ChangelogEntry`, types NewFeature / Enhancement / Fix.

- **Ask before logging** at the end of implementation work; only user-visible changes qualify. Never log admin-panel-only work, changelog-system meta-work, refactors, tests, or docs.
- **Classification:** if the work lives inside an existing app/panel/workflow it's an `enhancement` — `new_feature` is reserved for a genuinely new capability the user has to mentally locate ("there's now a Stryker tab"). When in doubt, `enhancement`.
- **Consolidate by ISO week:** before inserting, look for a current-week entry with the same `application_id` + `feature` slug and update it instead of creating a duplicate. The changelog reads as a weekly digest per feature, not a commit log.
- **Customer voice:** written for agency admins and EMS users. No internal concepts (tiers, validators, services), no dev jargon, use on-screen page names. Platform-driven behavior is "set by your state" / "managed by the platform".
- **Dual-write local + prod.** Every entry is written to the default (local) connection AND mirrored to `mysql_prod`. **Resolve `application_id` by slug per connection** (`Application::on($conn)->where('slug', …)->value('id')`) — IDs differ between local and prod. Use `updateOrCreate`-style idempotent writes. On `mysql_prod`: single-row writes only — never delete, truncate, mass-update, migrate, or seed.

---

## 18. Customer-facing content

Applies to UI copy, wiki articles, training/sales scripts, marketing pages, support docs, and the changelog.

- **No AI-sounding prose.** Customer- and public-facing writing follows the anti-slop rules: no banned filler vocabulary (delve, leverage, seamless, robust, comprehensive…), no "not just X but Y" constructions, varied sentence length, active voice, real names and numbers, no fabricated stats.
- **No developer jargon** in end-user content: no cron/endpoint/API/middleware/queue/database/repo talk — plain phrases the customer would say. Domain vocabulary (chief complaint, vitals, AR aging, hose lay) is fine.
- **No NEMSIS element IDs in UI labels** — "State ID", not "dAgency.01". Element IDs are acceptable only where they're the domain language (validation findings, schematron rule builder, XML editors), always paired with labels.
- **Never narrate tenant isolation** ("scoped to your agency", "you only see your own data") anywhere — it's the assumed floor, and saying it aloud creates doubt. Refer to "your data" and move on.
- **Em dashes are banned in rendered UI copy only** (labels, buttons, modals, errors — anything a customer sees in the browser). They're fine in docs, scripts, commits, and comments.
- **Logo naming:** `logo-light.png` = for light backgrounds (dark glyphs); `logo-dark.png` = for dark backgrounds (light glyphs). The suffix names the background, not the glyph color.
- **Script/article generators are binding:** training scripts follow `TRAINING_SCRIPT_GENERATION_PROMPT.md`, sales scripts follow `SALES_SCRIPT_GENERATION_PROMPT.md` (3:00 cap), wiki articles follow the wiki repo's `ARTICLE_GENERATION_PROMPT.md` (these live in James's workspace root and the wiki repo respectively). After changing wiki article data, always run the app seeder (`php artisan db:seed --class={App}Seeder --force`) — the data file alone doesn't update the rendered wiki.

---

## 19. Platform data semantics

- **Timezone discipline:** before touching any datetime code, establish how that specific column is stored — UTC-converted or naive-as-entered — by reading the write path, then match the whole pipeline. UTC-stored → serialize with offset and convert for display; naive-stored → serialize WITHOUT offset (`format('Y-m-d\TH:i:s')`) and never run through tz helpers. Verify with a round-trip (enter a time, read back the same wall-clock time).
- **Company timezone is SSO-owned** (`companies.timezone` on SSO, propagated via sso-client on login sync + `company.updated` webhook). Apps must NOT ship their own timezone selector; they read the synced local `companies.timezone` column.
- **Mirror syncs never hard-delete rows the app keeps its own data on.** When SSO removes a mirrored record or one of its children (a licence, a crew level, a phone), the app's row is deactivated or unlinked, never deleted, if the app keeps anything of its own on it (HR's approval history and card images on a licence row). In `unified/sso-client` that is the child table's `ChildRowPolicy` (`unlink` / `deactivate`; `delete` only for pure-mirror tables). See the package `CLAUDE.md`.
- **Qualifications ≠ certifications — never merge or FK them.** Certification = externally-issued credential the person HAS (license, expiration, NEMSIS dPersonnel.24). Qualification = what they're PERMITTED to do in the apps at this company (drug checkout, shift eligibility, dPersonnel.38). App gates check qualifications; credential tracking lives on certifications.
- **Vehicle identity never depends on VIN (James, 2026-12-19, DEV-533).** A vehicle is its SSO `uuid`, the one NEMSIS demographics carry. A VIN is an optional detail: not every agency enters one, and two vehicles may share one. No importer, mirror, resync or link-by-name tool may match, adopt or merge vehicles by VIN. SSO's push matches by the app's existing link, then the uuid, then unit number, then call sign. Apps store the SSO uuid the package mirrors. A shared VIN is shown to the agency as a "same VIN" note and never refused. A wrong link left by the old VIN matching is fixed one row at a time with `vehicles:unlink-import`, never by bulk edits.
- **SSO is authoritative for trial status** (`companies.status === 'trial'`; endpoint `GET /api/internal/companies/trials`, `CORE_APP_API_KEY` auth). Never identify trials from a downstream app's local `is_live` flag — it's also false for prospects/suspended, and stale in CloudPCR. All trial machinery (seed commands AND the `trial.purge_data` webhook handler) must fail closed if SSO is unreachable — the sso-client package verifies a purge target against this endpoint (trials list + `purge_pending` intent ids) before dispatching the app's purger.
- **Internal demo/test tenants pollute prod data.** Since 2026-10-26 an internal tenant is one with `companies.is_internal = true` in SSO, set by Global Admins on the company page in `/admin` (an "Internal agency" switch). Every SSO usage feed and staff report reads that flag; the old name patterns (`Gotham*`, `Metro Fire`, `Unified*`, `*Demo*`, `*Test*`, `*Liaison*`, …) survive only as a hint on that page and must not be used for filtering anywhere. Exclude internal tenants from any customer/usage/migration analysis; a name that looks internal but is not flagged is a question for James, not a guess.
- **"Migrated" ≠ live.** Migration (legacy data imported), cutover (customer switched), and the customer call (scheduled around cutover) are three distinct steps. Never generate customer outreach lists keyed off migration status.

---

## 20. Cross-app UI conventions

- **Canonical app shell** for Inertia + React apps: shared `AppLayout` (h-12 gray-900 top bar, brand-500 avatar, "Back to Unified" + sign-out dropdown), ten `--color-brand-*` CSS variables, and the canonical `HandleInertiaRequests::share` shape (`auth.user{id,name,email,initials,is_app_admin}`, `company`, `selected_company_id`, `sso.base_url`, `flash`). Reference implementations: Reporting (richest) and Fire. Land shell changes in Reporting first, then propagate.
- **DevExtreme DataGrid for every data table** in React apps — never hand-rolled `<table>` markup. Fleet's `resources/js/Components/DataTable.tsx` wrapper is the pattern to mirror. Version caution: the license historically covers 23.1.x, but 23.1 crashes under React 19 — React 19 apps run 23.2 (W0019 console warning). Confirm license coverage with James before pinning a new app.
- **Form fields:** CloudPCR's Blade surfaces use `x-pcr-text` / `x-pcr-select` (§7); React apps (Reporting, CAD, etc.) use the `PcrText` / `PcrSelect` / `PcrMultiSelect` components from `@/Components/PcrFields` — never bare native inputs. Extend the shared component rather than dropping back to native. Note `PcrSelect` in Reporting is a modal combobox, not a dropdown.
- **Alpine + Google Maps:** map instances live in closure variables, never Alpine reactive `x-data` (proxying breaks maps). With a Google `mapId`, inline `styles` are ignored.
- **Every street-address field is a Google Places autocomplete (rule set by James 2026-10-14; applies to every app, every form, no exceptions).** The person types the street line, picks a suggestion, and the component fills the rest: street (number + route), unit, city, state, ZIP(+4), county, country, latitude/longitude, and then resolves the NEMSIS codes from the picked place, never from typed text: city → GNIS feature id, county → 5-digit FIPS, state → 2-digit FIPS (CloudPCR's `/api/internal/nemsis/cities` lookup by name within the state, the existing state/county tables). If the city resolves to more than one GNIS candidate, show the city picker prefilled, never guess; the person can still correct any field after the pick. No bare `street`/`city`/`state` inputs anywhere: React apps use the shared `PcrAddress` component (`@/Components/PcrFields`, SSO is the reference), Blade/Livewire apps use `x-pcr-address`, Unified Mobile mirrors the same behaviour for ePCR fields (§7a). Key comes from `config('services.google_maps.api_key')` (`GOOGLE_MAPS_API_KEY`), restricted per app host; never `env()` in code. Map instances stay in closure variables (§20). Imports (`AddressNormalizer`) are the only path that accepts free-text addresses, and they mark what they could not resolve.
- **Theme starts light (James, 2026-11-13).** No stored choice means light in every app, on first sign-in and on every device until the person chooses. The toggle offers Light / System / Dark and stores the choice (localStorage key `theme`, values `light` / `dark` / `auto`; `auto` is stored explicitly, never "key removed"), and the pre-paint script in the root view only follows `prefers-color-scheme` when the stored value is `auto`. Dark is always class-based (`.dark` on `<html>`: `@custom-variant dark (&:where(.dark, .dark *))` in Tailwind 4, `darkMode: 'class'` in Tailwind 3), never the media query, so an app with `dark:` classes and no toggle stays light. Filament staff panels set `->defaultThemeMode(ThemeMode::Light)`. Unified-Mobile mirrors the rule with its `app.theme` preference.
- **Never native browser dialogs.** No `alert()`, `confirm()`, `prompt()` — and no Livewire `wire:confirm`, which renders the browser's own confirm box. Every alert and confirmation is a styled in-app modal (overlay + panel, Cancel + action buttons) matching the app's modal idiom: the Alpine overlay modals in Blade/Livewire apps, the shared modal components in React apps. For a Livewire confirm, an Alpine flag (`x-data="{ confirmOpen: false }"`) gates the modal and its confirm button fires the real `wire:click` action.
- **Every app has a browser-tab icon (James, 2026-11-28).** The root view (`app.blade.php`, or the main layout in Blade apps) links a favicon, and the file it links is a real image in `public/`. Laravel's skeleton ships an empty `public/favicon.ico`, which shows as a blank tab, so a new app replaces it before its first deploy: copy the platform icon from SSO (`public/images/favicon.ico`) unless the app has its own. A view that links `asset('favicon.ico')` while the real icon sits at `images/favicon.ico` is the same bug. Each app keeps a `tests/Feature/FaviconTest.php` that reads the root view, requires an icon link, and fails when any linked icon is missing or empty (DevOps has the reference test), so CI catches it on every build.

---

## 21. Cross-app integration gotchas

- **Webhook receivers must live in `routes/api.php`.** A `POST /api/sso/provision` route registered in `routes/web.php` inherits CSRF, every HMAC-signed delivery 302s to login, and (historically) got logged as "delivered". If an app must keep it in web routes, CSRF-exempt it in `bootstrap/app.php`. Healthy endpoint check: `curl -X POST …/api/sso/provision -H 'X-SSO-Signature: bogus'` should return 403 JSON, not a 302.
- **Config fallback URLs must never point at `.test` hosts.** A production process can fall through to a config fallback (missing env var, stale env snapshot) and a `.test` fallback then fails DNS instead of degrading safely — 767 CloudPCR claim-status callbacks died this way over five weeks (Billing, 2026-07/08). Cross-app URL fallbacks default to the production URL; local dev sets the `.test` value in `.env`.
- **A staging environment that shares production's database must not consume production's queues or run a scheduler.** Billing staging ran a bare `queue:work` background process that consumed the shared `jobs` table with stale code and stale env, silently failing prod jobs while surviving every production deploy and `queue:restart` (Pure Hearts stale-status incident, 2026-08-27; the scheduler variant was UNI-300). When worker behavior looks haunted, probe which HOST serves each queue (Billing's `billing:queue-watchdog` / `queue_probes` pattern) before trusting deploy-side fixes. For release channels `unified/sso-client` enforces the scheduler half: only the channels in `sso.release.schedule_channels` (default `['stable']`) run anything scheduled, with a backstop for a beta or alpha site that lost `APP_CHANNEL` (see the package's `docs/agents/release-channels.md`).
- **The session cannot enforce "use this once".** Laravel reads a session at the start of a request and writes it back at the end, so `Session::pull()` is a read now and a write hundreds of milliseconds later — two overlapping requests both see the value intact and both act on it. Anything single-use (an OAuth authorization code, a rotating refresh token, a one-shot action token) has to be claimed with an atomic conditional write in the SHARED cache (`Cache::add()`, `Cache::lock()`), which is also the only form that holds across the several instances Laravel Cloud runs. The sso-client `SsoSingleFlight` class is the reference (UNI-438, UNI-455). Fail such a guard OPEN — a cache outage must degrade to the old behaviour, never lock everyone out.
- **`CORE_APP_API_KEY` is the only cross-app secret.** Never introduce per-feature tokens (`<FEATURE>_TOKEN`) — mount receivers under the existing internal-API-key middleware and send `Http::withToken(config(...))`. During a rotation window the package's `ValidateCoreApiKey` also accepts `CORE_APP_API_KEY_PREVIOUS` (a deliberate, permanent rotation mechanism, not a §13 shim; runbook in the sso-client `CLAUDE.md`), so receivers must check the key through that middleware, not an app-local copy.
- **sso-client package updates:** apps install `unified/sso-client` from GitHub. `composer.lock` must reference the GitHub dist (not a path repo) for Cloud deploys. Package change flow: push package → `composer update unified/sso-client --prefer-dist` in each consuming app.
- **SSO dashboard widget setup checklist:** app's `SSO_WEBHOOK_SECRET` matches the SSO `applications.webhook_secret` row; `config/sso.php` has `webhook_secret` + `dashboard_provider`; installed sso-client version includes the `/api/sso/dashboard` route. Keep widget payloads small — an unbounded widget feed once broke the SSO dashboard.

---

## 22. Query performance

- **OR-of-`whereExists` is a MySQL planner trap.** Multiple `whereExists` branches OR'd together on a non-trivial base query can degenerate catastrophically (observed: <500ms per branch alone → 61s combined). Instead: pluck the bounded candidate ID set first, query each branch with `whereIn`, merge and `unique()->count()`. Triage rule for a slow metric: time each branch alone vs combined; if combined ≫ sum of parts, it's this trap.
- Eager-load to avoid N+1 (§10 stands); for aggregate dashboards prefer bounded ID-set queries over clever single-statement joins.

---

## 23. Work intake & flow (DevOps tracker + Sentry)

**New work is filed in the DevOps tracker, not Linear (James, 2026-12-08: asked "Should agents stop filing in Linear and file straight into DevOps instead?", he answered "yes please").** Linear, team `Unified-solutions` (prefix `UNI-`), keeps the issues already in it. Error intake comes from **Sentry**, org `unified-solutions`, one project per app. The tracker's own rules are in the devops repo (`docs/agents/tracker.md`); the details each type needs are defined once in its `App\Tracker\WorkItemDetails`, which wins over any copy.

- **Filing.** Through the DevOps intake API (`POST /api/internal/tracker/items`, `CORE_APP_API_KEY`), source `staff` for work an agent or a person raises; agents in James's workspace use the helper `tools/devops_tracker.py` (file, get, details, plan, stage, duplicate, reopen, `missing`). One item per app; work across two repos is two items. Look for an existing item first; the same intake key or Sentry short ID joins the item already there.
- **Gate 1 details are part of filing.** A `staff` item is refused until it carries every required detail for its type: bug = steps to reproduce, what was expected, what happened, impact, release channel (`alpha` / `beta` / `stable` / `unknown`); feature = goal, who benefits, current workaround ("None" is an answer), what done looks like; improvement = goal, what done looks like. Write them in plain language for the person deciding at Gate 1, with "what done looks like" as numbered checks anyone can run. An item is filed when the helper's `missing` prints nothing. Never pad a field to get past the check.
- **Gates are people.** Gate 1 (the plan) and Gate 2 (the release) are a named approver's click on the DevOps web pages. There is no approve call in the API and there must never be one; agents move items only to Intake, Researching or Building, and add plans, details and duplicate marks.
- **Linear issues already there.** DevOps imports Linear's open issues every hour, once each, keeping their `UNI-n` number, with whatever details it can read from the issue; it never changes Linear, and closing a Linear issue does not move the DevOps item. Whoever picks up a UNI- issue fills its missing details in DevOps in the same task. On the Linear side the old flow still applies: Triage → Backlog → Todo → In Progress → In Review → Done (plus Canceled / Duplicate); Done only after merge (and deploy verification where relevant). Labels: one per app + `Bug` / `Feature` / `Improvement`, plus `Sentry` on Sentry-derived issues; label writes REPLACE the whole set, so read it first. Do not create new Linear issues.
- **Stages follow the code.** A DevOps item moves to In alpha, In a candidate and On stable by itself as its code moves through the release channels. Merged work for an item without Gate 1 approval is held and blocks the release cut until it is approved.
- **Branch, commit and PR names carry the item number.** DevOps ties code to an item by finding `DEV-n` or `UNI-n` (case-insensitive, not glued to a letter or digit before it) in the first line of the commit that lands: a merge commit's branch name and pull request title, or a squash commit's title. Start the branch with the number (`dev-123-fix-vitals-save`; for a UNI- issue the Linear `gitBranchName` works) and put it in the PR title (`DEV-123: Fix Save on the vitals page`). A PR that fixes several items names them all.
- **Sentry short-ID dedupe key:** Sentry-derived items carry the short ID in parentheses at the END of the title, e.g. `Undefined variable $x in ClaimController (CLOUDPCR-4Y2)`. It is the key that joins the same Sentry issue across DevOps and Linear; never strip it when retitling. DevOps' observability agent sweeps Sentry and files errors onto the board itself; the daily routine reviews, it does not import.
- **Sentry is read-only for agents.** Never resolve, assign, or modify Sentry issues; state lives in the tracker.
- **Regression rule:** a finished item (DevOps On stable or Declined, Linear Done or Canceled) is reopened only on evidence — Sentry events with timestamps NEWER than the fix's completion/deploy date. Older events are pre-fix noise. In DevOps, reopen with the reason and the evidence.
- **Staleness rule (the mirror of the regression rule):** an open Linear issue is closed on evidence too. Two signals count: the fix is merged on the owning repo's `main` (read the commit — one that *mentions* the id may add a shim or refactor around the bug rather than fix it), or the issue is Sentry-derived and its group has had **no events for 20+ days**. Under 20 days, leave it open and carry "quiet Nd" in the report. Every close gets a comment recording the evidence; never close silently or to tidy the board. Do not close on silence when the code path is episodic (legacy imports, migrations — silence may only mean it has not run), when another open issue is the same defect under a different value, or when the issue is not Sentry-derived. **Tracker status lags reality in both directions** — a 2026-09-10 sweep found 27 of ~160 open issues already done. The daily check lives in the `start-our-day` skill, step 5. A DevOps item is not closed by an agent: it finishes by shipping, or a person declines it; an agent may mark a true duplicate.
- **Never delete Linear issues** (move to Canceled); never rewrite another author's issue description — add comments.
- **Demo-tenant noise:** internal demo/test tenants (§19) must not inflate an error's priority — check whose data the events belong to before escalating.
- **PR contents:** detailed body (what changed, why, risk, test evidence), the item number (DEV- or UNI-) in the title and a link to the item, and any item on the human-approval list (prod data, deploys, dependency changes, test deletions, mobile store releases — weekly Friday batch, §7a) FLAGGED in the description rather than acted on.
- After user-visible work: offer a changelog entry (§17). If the change alters behavior documented in the wiki, update the wiki article data + reseed (§18) or flag it in the PR.

---

## 24. Definition of done

A change is done when every line below holds. This is the review bar for agent- and human-authored PRs alike.

- [ ] Repo `CLAUDE.md` + this file read; deviations justified in the PR
- [ ] Targeted feature tests green (not just the happy path you wrote); new behavior has test coverage; Filament resources touched → smoke test updated (§16)
- [ ] `vendor/bin/pint --dirty` clean; `composer analyse` adds zero errors over the baseline
- [ ] Tenancy: no `withoutGlobalScopes()` outside the §4a rules; `CrossTenantIsolationTest` untouched and green
- [ ] Datetime code: column storage semantics verified (§19), round-trip checked
- [ ] UI copy follows §18 (no em dashes in rendered UI, no dev jargon, no NEMSIS element IDs, no tenant-isolation narration, no internal ids in Assistant text, §2d)
- [ ] Eloquent over `DB::`, eager-loaded, Form Requests for validation, no `env()` outside config (§10)
- [ ] No secrets in code or docs; no commented-out code; no unrequested markdown files (§13)
- [ ] Detailed multi-line commit message (§15); pushed; PR opened with the item number (DEV- or UNI-) in its title and the item linked (§23)
- [ ] The item's Gate 1 details are complete in DevOps (the helper's `missing` prints nothing), whether it was filed there or imported from Linear (§23)
- [ ] Anything on the human-approval list flagged, not acted on (deploys, prod data, dependency/deploy-requirement changes, deleting or weakening tests, force pushes, mobile store releases); ePCR changes mirrored web↔mobile in the same task (§7a)
- [ ] Convention changed or found wrong? This file / repo `CLAUDE.md` updated in the same PR (§14)
- [ ] Changelog offered for user-visible changes (§17); wiki impact checked (§18)

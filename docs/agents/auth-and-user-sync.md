# Auth and user sync

Moved verbatim from this repo's `CLAUDE.md` on 2026-11-30. Covers: The OAuth2 login flow (`SsoClient`), `SsoSingleFlight`, `SsoUserSynchronizer` and the `/api/user` contract, `SyncsCompanyRoles`, the roster reconcile endpoint, timezone propagation, the package's own migrations, and text message choices (`TextKind`, `ReceivesTexts`).

Read when your task touches: `src/SsoClient.php`, `src/Support/SsoSingleFlight*`, `src/SsoUserSynchronizer.php`, `src/Concerns/SyncsCompanyRoles.php`, `Http\RosterMembersController`, login, callback, refresh tokens, `/api/user` payload, company switch, roles per company, staff roles, `users.sso_id`, timezone, package migrations, text messages, `TextKind`, `ReceivesTexts`, `text_preferences`, `phone_number` sync.

---

## OAuth2 login flow, `SsoSingleFlight`, `SsoUserSynchronizer` (was CLAUDE.md "What this package provides")

- **OAuth2 login flow** — `SsoClient` (authorize URL + PKCE, code exchange, refresh, `/api/user`
  fetch, logout URL) driving `SsoCallbackController` on `/auth/sso/{redirect,callback,logout}`.
  `EnsureSsoSessionIsFresh` (`sso.session`) and `SsoApiAuthenticate` (`sso.api`) middleware.
  **The callback URL is single-use.** `consumeOAuthState()` pulls the OAuth state and the PKCE
  verifier together at the top of `callback()`, so the pair authorizes exactly one trip. They used
  to be plain reads, and the success path only calls `session()->regenerate()`, which keeps every
  attribute — so a browser re-navigating to a callback URL it had already used (iOS Safari tab
  restore, back button, reload) matched the stale state and went on to re-redeem a code SSO had
  already spent, drawing a 400 `invalid_grant` (UNI-438). A replay now stops at the state check and
  redirects to login, which SSO answers from its own live session, so the user never sees it. Token
  exchange and refresh failures name the OAuth `error` and `hint` in the exception message rather
  than only the status code — four different causes all surface as "HTTP 400" otherwise.
  **Token requests retry transport errors and 5xx only, never 4xx** (UNI-539). A connection failure
  or 5xx means Passport never processed the grant, so `exchangeCode()`/`refreshToken()` retry twice
  (250ms apart) instead of burning a one-shot code on a blip. A 4xx means Passport DID process the
  grant and refused — retrying would re-present a possibly-consumed credential (double-redeem), so
  4xx returns immediately. `SsoClientException` carries the OAuth error identifier
  (`oauthError()` / `isInvalidGrant()`); the callback's catch treats `invalid_grant` as the ordinary
  tail of a duplicate callback or aged-out code: it logs at info, does **not** `report()` (this was
  the daily CLOUDPCR-6E / CREW-SCHEDULING-10 Sentry noise), and redirects back through the authorize
  flow — while still counting toward the loop breaker so a deterministic invalid_grant loop breaks.
  **Consuming the state only stops a SEQUENTIAL replay.** A session cannot make read-then-write
  atomic: Laravel loads the payload at the start of a request and writes it back at the end, so two
  callbacks that OVERLAP both find the state intact, both pass the state check, and both redeem the
  same authorization code. SSO's own oauth tables showed it — a successful access token issued one to
  three seconds before every logged failure (UNI-438, reopened). `SsoSingleFlight::claimOAuthState()`
  settles it with `Cache::add()`, one conditional write the store resolves atomically, so it holds
  across the several instances Laravel Cloud runs. The loser stands down: it redirects to
  login, does **not** `report()` (a duplicate callback is ordinary browser behaviour, not a fault),
  and does **not** count toward the loop breaker — otherwise a browser that duplicates its callback
  three times would be shown the sign-in-failed page for a login that actually worked.
- **`SsoSingleFlight`** — the shared coordination point for credentials that may be spent exactly
  once, cache-backed because the session cannot do it. `claimOAuthState()` for the callback above;
  `refreshTokens()` for Passport's ROTATING refresh tokens, where a polling dashboard has several
  requests in flight when the access token ages out, they all read the same refresh token, and the
  losers used to present one SSO had already revoked — read as "signed out", session cleared, and the
  cleared copy written over the winner's freshly refreshed one, ending a session mid-shift over a
  perfectly good token (UNI-455). One request now runs the exchange under a lock and publishes the
  result for the short window the others need, so every caller stores the same live pair and whichever
  write lands last is still correct. A genuinely revoked token still signs the user out, so SSO logout
  keeps propagating. Everything in the class **fails open**: an unreachable cache degrades to the old
  uncoordinated behaviour rather than locking the platform out of logging in. Config lives under
  `sso.coordination_store` / `state_claim_ttl_seconds` / `refresh_*`; leave the store null unless the
  app's default cache is per-instance (`array`, `file`), which cannot coordinate anything.
  **Callback failures never redirect forever.** Redirecting a failed callback to the login route
  re-enters the SSO flow, SSO answers instantly from its own live session, and any deterministic
  failure loops until the browser gives up (UNI-416). Every failure exit runs through
  `failCallback()`: it `report()`s the exception so Sentry sees it, counts consecutive failures in
  the session inside a rolling window (`sso.callback_failure_window_seconds`, 120s), and at
  `sso.callback_failure_threshold` (3) renders the `sso::sign-in-failed` view with a 500 instead of
  redirecting. A success clears the counter. If the session store itself is broken the counter can't
  persist and the breaker can't trip — accepted, and documented in the method.
- **`SsoUserSynchronizer`** — the heart of the package. Idempotently upserts the user, resolves/creates
  local companies (match order: `sso_company_id` → `core_tenant_id` → name), attaches memberships,
  syncs per-company roles into `company_user_roles`, syncs staff roles into `users.staff_roles`, and
  syncs enabled modules. Apps override by binding `SsoUserSynchronizerContract`.
  **Link-key collisions never break login.** Before stamping `sso_company_id` or `core_tenant_id`
  onto the matched row it checks whether a different local row already holds that value; if one does
  the stamp is skipped and a `CompanyLinkCollisionException` is logged and `report()`ed for a human
  to merge. An app provisioned before SSO linked the agency's legacy tenant id ends up with exactly
  this shape, and the unique-key violation used to escape the login transaction (UNI-416). Rows are
  never merged automatically.
- **Impersonated sign-ins (DEV-112).** SSO's `/api/user` sends a top-level `impersonator`
  (`{id, staffRoles}` of the staff member behind the sign-in, else null). The callback stores it
  with `SsoSessionState::storeImpersonator()`: the SSO id under the session key `impersonator_id` (the
  key the Sentry tags, the Assistant proxy and app guards already test with `has()`) and the staff
  roles under `sso_impersonator_staff_roles`; null or a missing key clears both, so an earlier
  impersonation never outlives a sign-in as oneself. `forget()` leaves them, like the selected company,
  because it runs on transient token failures while the person stays signed in. Ask
  `isImpersonating()` / `impersonatorIsStaff()`; `$user->isStaff()` stays false for the impersonated
  person, which is right for everything except a staff-only tool, which checks both (CloudPCR's chart
  XML viewer, DEV-110). Tests: `tests/Feature/SsoCallbackImpersonatorTest.php`.

---

## `Concerns\SyncsCompanyRoles` (was CLAUDE.md "What this package provides")

- **`Concerns\SyncsCompanyRoles`** — `loadRolesForCompany()`, `refreshRolesForCompany()`, `hasRoleInCompany()`,
  `companyRoleNames()` plus staff helpers `isStaff()`, `hasStaffRole()`, `isGlobalAdmin()` reading the
  package-managed `users.staff_roles` column. Apps must delete hand-rolled copies of these.
  `loadRolesForCompany()` flushes Spatie's app-wide permission cache, then calls `refreshRolesForCompany()`,
  which rewrites only this user's `model_has_roles` rows from `company_user_roles` (Spatie's cache holds the
  role/permission catalog, not who holds which role, so one person's change needs no flush).
  **`model_has_roles` is per user, not per company or session** (Spatie `teams` is off in every app): it holds
  the roles of whichever company was loaded last. `hasRoleInCompany()` / `companyRoleNames()` read
  `company_user_roles` live and are never stale; `can()` / `hasRole()` / `@role` / `role:` route middleware
  go through Spatie and are only as fresh as the last load.

---

## Unified team accounts in agency lists (`Staff\UnifiedTeam`, DEV-899)

Unified staff are members of the agencies they support. An agency's lists of people leave them out
(DEV_GUIDELINES 2b); access is never affected.

- **Who counts:** `users.staff_roles` not empty, or an email at `unified-solutions.io` / `cloudpcr.net`
  (`UnifiedTeam::EMAIL_DOMAINS`). The address match is for lists only: `isStaff()` still reads staff
  roles alone.
- **Where it does not apply:** a company with `companies.is_internal` true (package migration
  `2026_12_28_000000`, default false). Everyone is shown there.
- **The calls:** `User::query()->agencyPeople($company)` (scope on `SyncsCompanyRoles`; it does not
  filter by membership, chain it on the query that does; `null` always leaves them out),
  `UnifiedTeam::exclude($query, $company, $usersTable)` for a base or joined query,
  `$user->isUnifiedTeamAccount()`, `$user->isHiddenFromAgencyLists($company)`,
  `UnifiedTeam::isInternalAgency($company)`. `$company` is the local model or local id.
- **How the facts arrive:** staff roles at sign-in (`staffRoles`), on `user.staff_role_changed`, and
  on every webhook user block (`staff_roles` beside `is_staff`; a block with neither leaves the stored
  roles alone, `is_staff: false` alone clears them). `is_internal` at sign-in (`companies[].isInternal`)
  and on every webhook company block; a block without the key leaves it alone. All writes go through
  `UnifiedTeam::writeStaffRoles()` / `companyUpdatesFor()`.
- **Catch-up:** `php artisan sso:resync-unified-team [--dry-run]` reads SSO's
  `GET /api/internal/unified-team` once and corrects both columns, printing counts. It clears a staff
  mark SSO no longer holds, fails closed on a bad answer, and never touches membership. Run once per
  app after the package update and `migrate`.
- **Not changed:** membership sync and prune, `RosterMembersController` (SSO's nightly reconcile must
  still see staff as present), roles, impersonation.
- Tests: `tests/Feature/Staff/UnifiedTeamTest.php`.

## Roster reconcile, timezone propagation, migrations (was CLAUDE.md "What this package provides")

- **Roster reconcile** — there is no `sso:sync-users` command and no scheduled pull in this package
  (an earlier doc described one; it was never written, checked 2026-11-22). The heal runs in SSO:
  its nightly `webhooks:reconcile-rosters` (UNI-1735) asks every app
  `GET /api/internal/roster/{ssoCompanyId}` (`Http\RosterMembersController`, `ValidateCoreApiKey`)
  -> `{provisioned: bool, sso_user_ids: [int]}` = the `users.sso_id` of every `company_user` member of
  the local company with that `sso_company_id` (read with the query builder, no model scopes, so a
  soft-deleted local user still counts as present and is never re-created), compares it with SSO's
  members and re-sends `user.created` only for the ones missing, on SSO's backfill queue. Ids only, no
  names. A company the app does not have answers `provisioned: false` (200). An app on an older package
  answers 404 there, and SSO skips it. Apps need no code: `composer update unified/sso-client
  --prefer-dist` is all. Tests: `RosterMembersEndpointTest`.
- **Timezone propagation** — SSO owns `companies.timezone`; the package mirrors it onto the app's local
  `companies.timezone` in both the login sync and the `company.updated` webhook, guarded by
  `Schema::hasColumn()` so apps that haven't adopted the column ignore it. Apps must NOT ship their
  own timezone selector.
- **Training link (DEV-415)** — the login sync writes `companies[].training_for_company_id` onto
  `companies.training_for_sso_company_id` (missing key: left alone; null: cleared), for matched and newly
  created companies. `is_internal` and `status` are NOT synced at sign-in. Detail: `training-accounts.md`.
- **Migrations** — `sso_session_actions` and `sso_training_clone_rows` tables, `users.staff_roles`, `users.text_preferences`, `companies.release_channel`, `companies.is_internal` and `companies.training_for_sso_company_id` columns,
  loaded from the package (each guarded with `Schema::hasColumn()`, so a second copy in an app is harmless).

---

## Text message choices (`TextKind`, `ReceivesTexts`, DEV-122)

- **The catalog** is `Unified\SsoClient\Texts\TextKind` (string-backed enum): one case per kind of
  text the platform sends a person, each with `label()`, `description()` (customer wording, binding per
  DEV_GUIDELINES §18) and `defaultEnabled()`. Today: `shift_reminders` (off until the person turns it on),
  `schedule_changes`, `open_shift_alerts`, `dispatch_alerts`, `agency_messages`, `scheduled_reports` (on,
  because the platform sent them before people could choose), `support_updates` (DEV-355, on: an
  administrator already opts in alert by alert on SSO's Support page, so this switch is the one place to
  stop all of them; James 2026-12-14 chose one kind for every Support text), `chart_mentions` (DEV-371, on, James
  2026-12-15: CloudPCR texts a person someone tagged with @ in a chart note). `TextKind::effective($stored)` gives the full
  map (stored choice ?? default; unknown keys and non-booleans ignored), `TextKind::catalog()` the list for a
  settings screen. Sign-in, verification and two-step codes are not in it: they are always sent. Cases are
  only added, never renamed or removed (stored choices are keyed by the value).
- **SSO is where people choose** (My Settings, Phone section) and stores only explicit choices in its own
  `users.text_preferences`. It sends the *effective* map for every kind: `/api/user` as
  `user.textPreferences`, `user.created` / `user.updated` as `user.text_preferences`.
- **Sync:** `SsoUserSynchronizer` (sign-in) writes `user.textPreferences` and `user.phoneVerifiedAt`;
  `SsoWebhookController::upsertUser()` (`user.created` / `user.updated`) writes `phone_number`,
  `phone_verified_at` and `text_preferences`. Both go through `Texts\SyncedUserColumns::apply()`: only keys
  the payload carries, only columns the app's `users` table has (cached `Schema::hasColumn()`), saved only
  when something changed. The stored map keeps every boolean SSO sent, including kinds this package
  version does not know yet. Until DEV-122 the webhook did not write `phone_number` at all, so a number
  changed in SSO reached an app only at the person's next sign-in.
- **Column:** `users.text_preferences` (json, nullable) comes from the package migration
  `2026_12_10_000000_add_text_preferences_to_users_table`, loaded automatically and guarded like
  `staff_roles`, so `php artisan migrate` after the package update is all. `phone_verified_at` is
  written only where the app already has that column; the package does not add it.
- **Apps that text people:** `use Unified\SsoClient\Concerns\ReceivesTexts;` on the `User` model (it casts
  the column to `array`). One person: `$user->wantsText(TextKind::ShiftReminders)`. A list:
  `User::query()->wantsText(TextKind::AgencyMessages)` (MySQL and SQLite; a missing key or a null column
  counts as the default; with no column yet, a kind that starts on keeps everyone and one that starts off
  keeps nobody). `$user->textPreferences()` returns the full effective map. Every text to a person goes
  through one of these; never send a kind the person turned off. A text sent without Laravel's notification
  system also asks `app(Training\TrainingMessages::class)->stops($company)` first: training accounts never
  text anyone (DEV-415, `training-accounts.md`). Tests: `TextKindTest`,
  `ReceivesTextsTest`, `TextPreferencesSyncTest`.

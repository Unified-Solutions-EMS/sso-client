# Sessions, cookies, security headers, key rotation

Moved verbatim from this repo's `CLAUDE.md` on 2026-11-30. Covers: `EnforceSsoSessionActions` (session actions such as force logout and set company), the legacy cookie scrub, the security headers / HTTPS / CORS middleware (UNI-1778) and rotating `CORE_APP_API_KEY` (UNI-1777).

Read when your task touches: `EnforceSsoSessionActions`, `sso_session_actions`, force logout, `PurgeLegacyApexCookies`, legacy cookies, `config/security-headers.php`, CSP, HSTS, CORS, `ValidateCoreApiKey`, `CORE_APP_API_KEY_PREVIOUS`, key rotation.

---

## Session actions and legacy cookie scrub (was CLAUDE.md "What this package provides")

- **Session actions** — `EnforceSsoSessionActions` is auto-appended to the `web` group in every app,
  so impersonation/forced-logout land on the next request without per-app wiring.
  **A sign-out instruction never outlives the sign-in that follows it (2026-11-14).** `user.logged_out`
  queues a `force_logout` row with `payload.issued_at` (SSO's `timestamp`) and `expires_at` 15 min; a
  successful callback deletes the user's pending `force_logout` rows and stamps the session with
  `SESSION_SIGNED_IN_AT`; the middleware drops expired rows first and applies a sign-out only when it was
  issued at or after the session's sign-in (no `issued_at`, or no stamp, still applies, as before). CloudPCR
  had 352 stale rows: every trial admin's first click after signing in (New PCR) was bounced to `/login`,
  which also lost the intended URL because `sso.server_url` is unset there, so a second OAuth trip landed
  on the dashboard 10-15 s later. The fallback now reads `sso.server_url` then `sso.base_url`, and with
  neither sends the person back through the SSO redirect route with `intended` set.
  **One sign-out ends every session the person had, not only the first to see it (DEV-788, 2026-12-26).**
  A `force_logout` row that carries a date (`payload.issued_at`) is no longer deleted when a session
  applies it, and the callback no longer deletes it: it lives until `expires_at` and each session decides
  from its own `SESSION_SIGNED_IN_AT`. A session signed in before it ends (so does one with no stamp); a
  session signed in after it stays. Before, the first session used the row up, so a second session of the
  same app (stable and beta share the table; another browser or device) stayed signed in on the agency the
  person had left. Because the sign-in time now protects new sessions, a dated `user.logged_out` row
  expires after `max(session.lifetime, 480)` minutes instead of 15. The date is `logged_out_at` when SSO
  sends it, else the delivery's `timestamp` (the time it was sent, which can be later than the sign-out:
  a session started in between is sent back through SSO once). A row with no usable date
  (`impersonation.ended`, `device.revoked`, an old SSO) keeps the earlier behavior: the first session that
  sees it ends and deletes it, the callback deletes it, and an undated `user.logged_out` row still expires
  after 15 minutes.
  **A sign-in with no usable agency does not keep the agency the session had (DEV-788).** When the
  synchronizer returns no company (SSO's selected agency has no role in this app and the person belongs
  to more than one), the callback forgets `selected_company_id` (and a matching
  `impersonated_company_id`), so the session starts as a first sign-in does instead of going on showing
  the earlier agency.
  **A forced sign-out ends this app's session only; it never goes to SSO's `/auth/logout` (2026-11-28).**
  The instruction comes from SSO, where the sign-out has already happened and every app has been told. The
  middleware used to send the browser to `{sso}/auth/logout` anyway, which ended whatever SSO session the
  browser had by then (often one the person had just started), revoked every token and queued a new
  `force_logout` in every app for another 15 minutes. Each app that still held an older session did the
  same on its first click, so one sign-out cost one extra sign-in per app (James, 2026-11-28: sign in,
  open Billing, sign in again, open the CRM, sign in again; another person was bounced 8 times in 18
  minutes the same night). `EnforceSsoSessionActions::endLocalSession()` now signs out of this app and
  goes back through `sso.routes.redirect` with `intended` (the home page for a non-GET request; JSON
  requests get a 401): a live SSO session signs the person straight back in, a dead one shows the
  sign-in page. An app's own Sign out button still goes through SSO's `/auth/logout`
  (`SsoCallbackController::logout`), which is the only thing that should.
  **A role change from SSO takes effect on the person's next click (UNI-1818, James 2026-11-23).** Before, a
  `user.app_role_changed` / `user.company_role_changed` rewrote `company_user_roles` (or removed the
  membership for No access) but not Spatie's `model_has_roles`, so `can()` / `hasRole()` kept the old role
  until the next sign-in, company switch or impersonation. `SsoWebhookController::applyRoleChange()` now
  also queues a `reload_roles` session action `{company_id, removed}` for that user (after the role tables
  are written; one row per user and company, a newer change replaces it; expires after
  `max(session.lifetime, 480)` minutes). Writing it fails open: an error is logged and the role change
  itself still applies. The middleware already reads the user's `sso_session_actions` rows on every
  authenticated request, so this adds **no query** when nothing changed. Unlike the other actions the row
  is **not deleted** when applied: each session stores the highest id it applied in
  `SESSION_ROLES_SEEN_ID` (`sso_roles_seen_action_id`), so every open session (other browsers, other
  instances, warm Octane workers) applies it once. For a change to the company the session has selected:
  roles are re-hydrated before the request runs (`refreshRolesForCompany()` for the trait; an app's own
  `loadRolesForCompany()` override is called instead when it has one, detected by the declaring file); a
  reload that throws lets the request through with the old roles and retries on the next request. For No
  access to the selected company: sign out of this app only (never SSO's `/auth/logout`, so an
  impersonating staff member keeps their SSO session), drop `selected_company_id` (and
  `impersonated_company_id` when it is that company), and go back through `sso.routes.redirect` with
  `intended` (JSON requests get a 401): the callback picks a company the person can still use, or the
  no-access page. A change for a company the session does not have selected is only marked seen; the
  company switch that selects it loads fresh roles. Impersonating sessions are signed in as the
  impersonated user, so they get the change too. Known limits: because `model_has_roles` is per user,
  a person with two sessions on DIFFERENT companies in one app still shares one set of Spatie rows (as
  before); and an Inertia app whose `HandleInertiaRequests` runs before this middleware and computes a
  role flag eagerly in `share()` shows that flag one click late (route guards are fresh).
  **Full user updates do the same (James 2026-11-23).** Since SSO #336, `user.created` / `user.updated`
  carry this app's role per company and leave out companies with No access here, and SSO's "left the
  company" is a `user.updated` with the remaining list. `syncUserCompanyMemberships()` reads the person's
  memberships and role ids before and after the write (`membershipRoleSnapshot()`, one query each) and
  queues the same `reload_roles` note per company that changed: roles differ = reload, membership gone =
  `removed: true` (the No-access path above). Only companies the person already had count: a company the
  delivery adds gets no note (no open session can have it selected; switching to it loads its roles). All
  of a delivery's notes are written by `queueRoleReloads()` in three queries (read, delete superseded, one
  insert) however many companies changed (Reporting's `SsoUserWebhookN1Test` pins a user update's query
  count against company count). A delivery that changes nothing (name, phone, email edits)
  writes no note, so no session does anything. A user this delivery just created gets no note (no session
  yet). A snapshot that cannot be read skips the notes and the sync still runs (fail open). Other events,
  checked 2026-11-23: SSO's bulk No access (`appAccessRemovedInBulk` / `appRolesSentInBulk`) is
  `user.app_role_changed` and already queues it; `company.updated` / `company.activated` touch no roles;
  `user.staff_role_changed` needs nothing, because `isStaff()` / `hasStaffRole()` read `users.staff_roles`
  from the user row the guard loads on every request; `trial.seed_data` writes Admin / User for trial
  users who are not signed in yet; `company.deleted` is each app's own handler. Tests:
  `RoleChangeTakesEffectTest`.
  **A switch between a main agency and its training account reaches every session (DEV-423, 2026-12-19).**
  `user.company_switched` queues a `switch_company` action `{company_id, from_company_id, switched_at}`
  (local ids; one row per user, a newer switch replaces it, an older delivery is dropped; expires like
  `reload_roles`). Kept like `reload_roles`: each session stores the highest id it looked at in
  `SESSION_SWITCH_SEEN_ID` (`sso_switch_seen_action_id`). It moves a session only on a page load (a GET
  that is not a JSON call, or an Inertia visit; a form sent or a poll from a page still showing the old
  account leaves it alone), only when that session is still on `from_company_id`, was signed in before
  `switched_at`, and the person still belongs to the new account in `company_user`. Roles load first
  through the user's own `loadRolesForCompany()` (an app's override is the one called); if that throws
  the session stays put and tries again next page. `impersonated_company_id` follows when it was the old
  account. An Inertia visit that moved answers 409 with `X-Inertia-Location`, so the page reloads in full
  and the server-drawn training banner matches the new account. Tests: `CompanySwitchedWebhookTest`.
- **Legacy cookie scrub** — `Middleware\PurgeLegacyApexCookies` (`sso.purge-legacy-cookies`), also
  auto-appended to the `web` group. The legacy ASP.NET app set several cookies on `.unified-apps.com`,
  so browsers still send them to every app on the platform; its own logout only wrote host-only
  deletions that never matched the parent-domain copies. When a request carries a name from
  `config('sso.legacy_cookies.names')` the middleware expires it in both the host-only and
  parent-domain form. Clean requests are a no-op. Every listed name is one Unified.Base provably sets
  (evidence is in the config comment). The middleware hard-refuses `XSRF-TOKEN`, `config('session.cookie')`,
  anything ending `_session`, and anything starting `remember_web` regardless of the config list —
  scrubbing those would sign every user out on every request. Empty list disables it.

---

## Security headers, HTTPS and CORS (UNI-1778)

Config `config/security-headers.php` (key `security-headers`, publish tag `security-headers-config`).
Nothing changes in an app until it adds the middleware, except forced HTTPS URLs (below).

**What production sent on 2026-11-23** (`curl -D -` on each app's `/login`): no app sends
`Strict-Transport-Security`, `Referrer-Policy` or `Permissions-Policy`. Laravel Cloud's edge adds
`X-Content-Type-Options: nosniff` and `X-Frame-Options` (DENY on SSO, Fire, Crew-Scheduling, CheckSheets,
account, CRM, Reporting, Transport-Portal, the website; SAMEORIGIN on CloudPCR and CAD; only nosniff on the wiki; nothing
on Billing or Drug-Tracking). HR, Fleet-Management and Truck-Checks, then still on Vapor, sent none of them. App code
sets headers only on single routes: Billing's `frame.self` previews (`frame-ancestors 'self'` + SAMEORIGIN),
CloudPCR's PCR PDF (SAMEORIGIN), and file downloads in CRM, Reporting, Bridge and the website (nosniff, a
locked-down CSP on Bridge's document view and CRM's email preview).

**`Middleware\SecurityHeaders`** (alias `sso.security-headers`). Append it to the `web` group:
`->withMiddleware(fn (Middleware $m) => $m->appendToGroup('web', 'sso.security-headers'))`. It never
overwrites a header already on the response, so a route middleware that sets its own framing keeps it.

| Header | Default | Config / env |
|---|---|---|
| `X-Content-Type-Options` | `nosniff` | `nosniff` |
| `Referrer-Policy` | `strict-origin-when-cross-origin` | `SECURITY_REFERRER_POLICY` |
| `Content-Security-Policy` | `frame-ancestors 'self'` (+ extra parents) | `SECURITY_FRAME_PROTECTION`, `SECURITY_FRAME_ANCESTORS` (comma list) |
| `X-Frame-Options` | `SAMEORIGIN` (fallback for browsers without frame-ancestors) | `SECURITY_FRAME_PROTECTION` |
| `Permissions-Policy` | `camera=(self), microphone=(self), geolocation=(self), usb=(), serial=(), hid=(), midi=(), browsing-topics=()` | `SECURITY_PERMISSIONS_POLICY` |
| `Strict-Transport-Security` | `max-age=31536000; includeSubDomains` when `APP_ENV=production`; never `preload` | `SECURITY_HSTS` (true/false overrides), `SECURITY_HSTS_INCLUDE_SUBDOMAINS`, `SECURITY_HSTS_MAX_AGE` |
| `Content-Security-Policy-Report-Only` | off | `SECURITY_CSP_REPORT_ONLY`, `SECURITY_CSP_REPORT`, `SECURITY_CSP_REPORT_SAMPLE_RATE` (0.1) |

`SECURITY_HEADERS_ENABLED=false` turns the middleware into a no-op.

- **Framing.** `'self'` because apps frame their own pages (Billing claim previews, CloudPCR QA review PDF,
  HR document preview, account terms, Reporting's document viewer). The only cross-origin embed is the public
  website framing the wiki's Unified University (`/university?embed=1`), so the **wiki** must set
  `SECURITY_FRAME_ANCESTORS=https://unified-solutions.io,https://www.unified-solutions.io` before enabling.
  SSO dashboard widgets are server-to-server JSON, and the Assistant drawer is a script on the app's own page,
  so neither is framed. SSO's trial welcome modal opens each app's sign-in in hidden frames (`SessionWarmUp`)
  only for its cookies; most apps already answer DENY at the edge today, so `'self'` changes nothing there.
- **Permissions.** Camera / microphone are used for chart photos, license and med scans, Billing's mail
  capture and dictation; geolocation by CAD, Fire hydrants, SSO dispatch and mobile web views. `payment` is
  left alone for Stripe (Billing, account).
- **HSTS on live environments.** The defaults key off `APP_ENV=production`. HR, Truck-Checks and
  Fleet-Management used to run live in a Vapor `staging` environment and needed `SECURITY_HSTS=true` and
  `SECURITY_FORCE_HTTPS=true`; they now run in Laravel Cloud `production` environments with
  `APP_ENV=production` (checked 2026-12-08), so the defaults apply there too. Vapor was retired on 2026-12-07.
  An environment that serves real users under any other `APP_ENV` sets both flags.
  `includeSubDomains` covers subdomains of the app's own host only (`*.cad2.unified-apps.com`), except on the
  website's apex `unified-solutions.io`, where it covers every subdomain: check that each one serves https
  before enabling it there, or set `SECURITY_HSTS_INCLUDE_SUBDOMAINS=false` for that app.
- **Report-only CSP.** `csp_report_only.directives` is a starting point covering Livewire / Alpine
  (`'unsafe-inline' 'unsafe-eval'`), Vite builds, Google Maps, Stripe, Sentry, PostHog, Google Fonts / Bunny,
  YouTube / Vimeo frames, websockets, and `{sso}` (the origin of `sso.base_url`, needed in `form-action`
  because sign-out posts then redirects to SSO). Report-only never blocks anything (and browsers ignore
  `frame-ancestors` in it, which is why framing has its own enforced header). Violations post to
  `POST /api/security/csp-report` (`sso.csp-report`, no session, throttle 120/min per IP, 204 always, 64 KB
  cap, up to 10 reports a request) and `sample_rate` of them become info `csp.violation` events with context
  `{blocked, directive}` only: the blocked host or keyword (`inline`, `eval`, `data`, `other`), never the
  page URL, referrer or script sample. Enforcing a CSP is a later, per-app step after tuning from the events.
- **Rollout order** (lowest risk first; deploy one, look at the app in a browser, then the next): CRM (staff
  only) → Reporting → Crew-Scheduling → Fire → CheckSheets → account → Transport-Portal → Drug-Tracking → SSO → CAD →
  Billing → CloudPCR → HR, Fleet-Management, Truck-Checks → wiki (needs
  `SECURITY_FRAME_ANCESTORS` first) → Public_Website last (apex HSTS). Turn on `SECURITY_CSP_REPORT_ONLY` per
  app after its headers have settled.

**Forced HTTPS URLs.** The service provider calls `URL::forceScheme('https')` at boot when
`security-headers.force_https` (`SECURITY_FORCE_HTTPS`) is true, or is unset and `APP_ENV=production`. This
does apply to every app on its next package update. It is safe on both hosts: every live app already answers
with https URLs (redirect `Location` headers checked 2026-11-23), so trusted-proxy detection works there and
signed-URL checks keep matching; forcing only covers URLs built without a forwarded scheme. Only wiki and
Bridge call `trustProxies()` explicitly; the rest rely on the host's defaults. An app served over plain http
in production would get https links: set `SECURITY_FORCE_HTTPS=false` there.

**CORS.** Eight apps (CloudPCR, Billing, HR, Fire, CheckSheets, Truck-Checks, Fleet-Management, account)
have `config/cors.php` with `supports_credentials => true` on `api/*` and
`allowed_origins` from `WIDGET_ALLOWED_ORIGINS` defaulting to `'*'`. With credentials on, Laravel answers
`'*'` by echoing whatever `Origin` asked, so any website can read credentialed `api/*` responses. Replace
the line with the package helper, which returns a named list (SSO's origin, the app's own, plus whatever
`WIDGET_ALLOWED_ORIGINS` lists) and drops `'*'`, wildcards and non-http(s) values:

```php
'allowed_origins' => \Unified\SsoClient\Security\CorsOrigins::allowed(
    env('WIDGET_ALLOWED_ORIGINS'),
    env('SSO_BASE_URL', 'https://sso.unified-apps.com'),
    env('APP_URL'),
),
```

Apps without a `config/cors.php` use Laravel's default (`'*'` without credentials) and SSO and CRM have
their own non-credentialed settings; none of those needs the change.

**Session cookies** are per-app env; recommended in production: `SESSION_SECURE_COOKIE=true`,
`SESSION_HTTP_ONLY=true` (Laravel's default), `SESSION_SAME_SITE=lax` (not `strict`: the SSO callback is a
cross-site top-level navigation and must see the session), `SESSION_ENCRYPT=true` (turning it on makes
existing unencrypted sessions unreadable, so everyone signs in once more; do it out of hours). Every app also
keeps `SESSION_DRIVER=database` and a distinct `SESSION_COOKIE` (DEV_GUIDELINES §12).

## Rotating CORE_APP_API_KEY (UNI-1777)

`CORE_APP_API_KEY` is one symmetric key shared by every app, and every app both sends it and checks it.
Changing it everywhere at the same instant is impossible, so the package's `ValidateCoreApiKey` accepts a
second key during a rotation window:

- `config('app.core_api_key')` (`CORE_APP_API_KEY`) is the current key. It is the only key the package
  ever **sends** (Assistant proxy, master data, trial checks, metrics, security events).
- `config('sso.core_api_key_previous')` (`CORE_APP_API_KEY_PREVIOUS`) is a second key that is
  **accepted** too, compared with `hash_equals`. Empty or unset never matches anything, including a request
  with no key or an empty one.
- A request that authenticates with the second key passes and records an info
  `internal_api.previous_key_used` security event (app key + route, nothing else in context), at most once
  per route per five minutes (cache-gated; a cache failure records anyway). A wrong key still records
  `internal_api.auth_failed`; a honeytoken still records the critical `honeytoken.api_key_used`.

This is a permanent rotation mechanism, not a compatibility shim (DEV_GUIDELINES §21).

**Prerequisite.** Every receiving endpoint must check the key through this middleware (or the same
two-key rule). App-local validators that compare only `CORE_APP_API_KEY` reject the second key and break
the rotation: as of 2026-11-23 these are the `core.api` aliases in CloudPCR, Billing, CAD, HR, Fire,
Crew-Scheduling, CheckSheets, Drug-Tracking, Truck-Checks, Fleet-Management and account (each points
at its own `App\Http\Middleware\ValidateCoreApiKey`), SSO's `ValidateInternalApiKey`, CloudPCR's
`OdataAccess`, and Reporting's inline check in `SavedReportController::importFromBilling`. The simplest fix
is pointing each app's `core.api` alias at `Unified\SsoClient\Middleware\ValidateCoreApiKey` and deleting
the local class. SSO signs the CRM drawer's channel token with the key (`CrmRealtime`) and CRM verifies it
with its own (`SupportChannelToken`): during the window a token minted by one side under the other key is
refused until both sides hold the same current key, so switch SSO and CRM back to back.

**Runbook.** Each app both sends and receives, so the new key must be accepted everywhere before anyone
sends it:

1. **Accept the new key everywhere.** On every app set `CORE_APP_API_KEY_PREVIOUS` = NEW and leave
   `CORE_APP_API_KEY` = OLD; redeploy (Laravel Cloud needs a deploy for an env change to
   land). Every app still sends OLD, every app now accepts both. Expect no `previous_key_used` events yet.
2. **Switch every app to send the new key.** On every app set `CORE_APP_API_KEY` = NEW and
   `CORE_APP_API_KEY_PREVIOUS` = OLD; redeploy. Apps switched so far send NEW (accepted everywhere since
   step 1); apps not yet switched send OLD (accepted everywhere, and the receiver records
   `internal_api.previous_key_used`).
3. **Watch the events.** In SSO's security events, filter `internal_api.previous_key_used`. Each one names
   the receiving app and route that still saw OLD, which points at a caller that has not been switched (or
   is running with a stale config cache or an old queue worker). Fix those until no event has arrived for
   at least a day.
4. **Remove the previous key.** Unset `CORE_APP_API_KEY_PREVIOUS` on every app and redeploy. Optionally add
   OLD to `SECURITY_HONEYTOKEN_KEYS` afterwards, so any later use of the exposed key raises a critical
   event; only do that once step 3 has been quiet, or a missed straggler will page.
5. **Local development** gets its own dev-only key, never the production value: set a fresh random
   `CORE_APP_API_KEY` in every local `.env` (the same one across local apps, so they can still call each
   other) and keep it out of `.env.example`.

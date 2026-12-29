# unified/sso-client

**This package is installed in every Unified app.** The platform-wide conventions live at
`docs/DEV_GUIDELINES.md` in THIS repo — that file is the canonical copy synced into every app
repo root. Read it before any change here.

`/Sites/DEV_GUIDELINES.md` is a symlink to this repo's `docs/DEV_GUIDELINES.md`, so editing the
doc here changes what every workspace agent reads. Treat it with the same care as code.

---

## What this package provides

Laravel package (`Unified\SsoClient\`, PHP 8.2+, Laravel 11/12/13, Spatie permission 6/7).
Auto-discovered via `SsoServiceProvider`; config published as `config/sso.php` + `config/metrics.php`.


Every app on the platform (about 14) installs this package from GitHub `dev-main`; SSO itself installs
it too (with `proxy => false` / `bundle_source => local`). It owns: the OAuth login and user/company/role
sync, the webhook endpoint apps receive SSO events on, the internal `CORE_APP_API_KEY` routes (agency
status, health, settings rail, roster, dashboard, assistant tools and the same tools as an agent server), the Unified Assistant drawer and proxy,
metrics / AI usage / security events, Sentry context tags (user, agency, app, channel), the `twilio-comms` mail transport, session actions and security
headers, the master data mirrors, and release channels. Tests are PHPUnit (`composer test`) plus the
widget's TypeScript tests (`npm run typecheck`, `npm run build` for `dist/assistant.js`).

The detail lives in `docs/agents/*.md`, moved verbatim from this file on 2026-11-30. Read the file for
the area your task touches before you change it (table below).

## Rules for every change

- **`docs/DEV_GUIDELINES.md` here is the platform's canonical copy** (`/Sites/DEV_GUIDELINES.md` is a
  symlink to it, and every app repo carries a synced copy). Edit it only on purpose, then re-sync the
  app copies. See the opening lines above.
- **Blast radius is the whole platform.** Breaking the `/api/user` contract, webhook handling or the
  synchronizer breaks every app at once; test against a real consuming app (CloudPCR or
  Crew-Scheduling) before pushing. Detail: `docs/agents/release-discipline-and-checkouts.md`.
- **Guard newer schema with `Schema::hasColumn()`** so apps that have not migrated degrade quietly.
  Load-bearing columns: `companies.sso_company_id`, `companies.core_tenant_id`, `users.sso_id`,
  `users.staff_roles`, `company_user_roles`. Every other column a webhook writes is optional: check it
  first (`SsoWebhookController::companyTableHas()`), because a write to a missing column fails the
  delivery with a 500 in every app without it (`company.activated` and `companies.status`, UNI-2600;
  the same event sets `companies.is_live` where that column exists, UNI-2607). Detail: `docs/agents/release-discipline-and-checkouts.md`, `docs/agents/webhooks.md`.
- **Webhook events are additive.** A new event is safe; renaming one or changing its shape is not. An
  unknown event acks 200, never 500. Detail: `docs/agents/webhooks.md`.
- **Internal routes authenticate through `ValidateCoreApiKey`** (`CORE_APP_API_KEY`, plus
  `CORE_APP_API_KEY_PREVIOUS` during a rotation). No per-feature tokens. Detail:
  `docs/agents/sessions-and-security.md`.
- **Fail silent where the contract says so.** Metrics, security events, Sentry tagging and similar recording never
  break the calling request. Security events group identical repeats into one counted report (criticals never;
  any cache or queue doubt sends them one by one). Detail: `docs/agents/telemetry-and-email.md`.
- **Every text to a person checks their choice** (`ReceivesTexts::wantsText()` / the `wantsText` scope);
  sign-in and verification codes excepted; new kinds go into `Texts\TextKind` first. Detail:
  `docs/agents/auth-and-user-sync.md`.
- **Training accounts never text, email or notify people** (DEV-415): Laravel mail and notifications are
  stopped by the package; any other send (Twilio, SSO's text endpoints, push) calls
  `TrainingMessages::stops()` first; sign-in and security codes carry `Contracts\SecurityMessage`. When the
  agency cannot be told, send. Detail: `docs/agents/training-accounts.md`.
- **The agent server takes identity from SSO's pass only** (`AssistantPass`), never from the body, and shares
  `AssistantToolRunner` with the tool routes: change listing or running there, never in one of the two.
  Detail: `docs/agents/assistant-proxy-and-tools.md`.
- **The Assistant never deletes**, its wording is binding (no "chat", "bot", "AI", "support"; no em
  dashes), and tool `args` are never logged. Detail: `docs/agents/assistant-proxy-and-tools.md`.
- **Master data mirrors never hard-delete rows an app keeps its own data on** (`ChildRowPolicy`).
  Detail: `docs/agents/master-data-mirrors.md`.
- **Vehicle identity never depends on VIN** (DEV-533): a vehicle is its SSO uuid (`sso_vehicle_uuid`);
  the VIN may only veto a unit number or call sign match, never make one. Detail:
  `docs/agents/master-data-mirrors.md`.
- **Stable and beta share one database:** a migration may add, never take away or tighten
  (`release:check-migrations`). Detail: `docs/agents/release-channels.md`.
- **QA gate:** no pre-push test hook and no CI in this repo. Run `composer test` and
  `vendor/bin/pint --dirty --format agent` yourself; for widget changes `npm run typecheck` and
  `npm run build`, and commit the rebuilt `dist/assistant.js`.
- **Shipping:** pull requests target `main`. A change reaches an app only after it is pushed and the app
  runs `composer update unified/sso-client --prefer-dist`; the app's lock must point at the GitHub dist,
  not a path repo. Widget fixes reach apps by deploying SSO. Detail:
  `docs/agents/release-discipline-and-checkouts.md`.

## Read this before you touch that

| File | Covers | Read when |
|---|---|---|
| `docs/agents/auth-and-user-sync.md` | OAuth login, `SsoSingleFlight`, `SsoUserSynchronizer`, `SyncsCompanyRoles`, roster reconcile, timezone, package migrations, text message choices | `SsoClient`, login/callback/refresh, `/api/user` payload, company switch, roles per company, staff roles, `users.sso_id`, `/api/internal/roster/*`, timezone, sending a text, `TextKind`, `ReceivesTexts`, `text_preferences` |
| `docs/agents/webhooks.md` | `POST /api/sso/provision` and every event it handles | `SsoWebhookController`, any webhook event name, `device.revoked`, trial seed or purge, HMAC |
| `docs/agents/internal-endpoints.md` | Agency status, settings rail, dashboard and action endpoints, health endpoint, list usage | `/api/internal/health`, `src/Health/**`, `/api/internal/agency-status/*`, `/api/internal/settings/*`, `AgencyStatusProvider`, `/api/sso/dashboard`, `dashboard_provider`, `/api/internal/master-data/usage`, `ListUsageProvider` |
| `docs/agents/assistant-drawer.md` | Assistant overview and the drawer widget | `resources/assistant/**`, `dist/assistant.js`, `<x-unified-assistant />`, launcher, an app's own Assistant button (`data-unified-assistant-opener`), callout, walkthrough, rating, uploads |
| `docs/agents/assistant-our-team.md` | Talk to our team, live replies, read receipts, one problem per conversation, automated updates, website visitors | escalate, support, `*-CONTRACT.md`, conversations list, Halligan, `ASSISTANT_VISITOR_MODE` |
| `docs/agents/assistant-proxy-and-tools.md` | `/assistant/*` proxy, the tool contract, the agent server (MCP) and SSO's pass, app guidance, wording, tests, install sweep | `src/Assistant/**`, `/api/internal/assistant/mcp`, `AssistantPass`, `AssistantGuidanceProvider`, `AssistantToolProvider`, `AssistantTool`, hidden or visitor tools, writing a tool, `tests/Feature/Assistant/*` |
| `docs/agents/telemetry-and-email.md` | Metrics, AI usage, security events, Sentry context tags, Twilio mail transport | `Metrics::`, `TrackSessionMetric`, `AiUsage`, `SecurityEvents::`, honeytokens, Sentry, `SentryContext`, `twilio-comms`, sending email |
| `docs/agents/sessions-and-security.md` | Session actions, legacy cookie scrub, security headers/HTTPS/CORS, `CORE_APP_API_KEY` rotation | `EnforceSsoSessionActions`, force logout, `PurgeLegacyApexCookies`, `config/security-headers.php`, CSP, CORS, `ValidateCoreApiKey`, key rotation |
| `docs/agents/master-data-mirrors.md` | Mirror framework, cutover order, qualifications, divisions, locations, vehicles | `src/MasterData/**`, `SSO_MASTER_DATA_*`, `CatalogMirror`, `ChildRowPolicy`, `sso_*_id` links |
| `docs/agents/master-data-entities.md` | Facilities, medications, procedures, personnel, agency, agency states, contacts, devices, state configurations, units, rotations, other agencies | `PersonnelMirror`, `writeThrough`, `ProjectedMirror`, `AgencyStates` / `sso_agency_states`, `FacilityCrewName` / `sso_display_name`, `CodeListItem` / levels per state, `UnitMirror`, seats, `Rotations`, `OtherAgencyMirror`, `pushRow` |
| `docs/agents/training-accounts.md` | Training link (`isTraining()`), message stop, banner and Switch to Training / Live links, `user.company_switched`, `training.clone` and the allow list | `src/Training/**`, `training_for_company_id`, `KnowsTrainingAccount`, `SecurityMessage`, `TrainingMessages`, `TrainingCloner`, `ClonePlan`, `AssertsTrainingClonePlan`, `<x-unified-training-banner />`, `TrainingSwitch`, `<x-unified-training-switch-links />`, `user.company_switched`, sending a person any text, email or push |
| `docs/agents/release-channels.md` | Stable/beta/alpha deployments on one database, `release:check-migrations` | `src/Release/**`, `release_channel`, `APP_CHANNEL`, `RELEASE_*` env, beta queues, any migration |
| `docs/agents/release-discipline-and-checkouts.md` | How a change reaches apps, blast radius, checkouts and in-flight branches | shipping a package change, `composer.lock` path-repo trouble, wiring a dashboard widget, which checkout to use |

## Section map

The old `CLAUDE.md` had no section numbers. Old headings, and the bullets of "What this package
provides", map to:

| Old heading or bullet | Now in |
|---|---|
| What this package provides (intro paragraph) | this file |
| OAuth2 login flow; `SsoSingleFlight`; `SsoUserSynchronizer` | `docs/agents/auth-and-user-sync.md` |
| Webhook / provisioning endpoint | `docs/agents/webhooks.md` |
| Agency-status route; Settings rail | `docs/agents/internal-endpoints.md` |
| Unified Assistant: intro and 1. The drawer | `docs/agents/assistant-drawer.md` |
| Unified Assistant: our team, live replies, one problem per conversation, automated updates, website visitors | `docs/agents/assistant-our-team.md` |
| Unified Assistant: 2. proxy, 3. tools, Wording, Tests, Install sweep | `docs/agents/assistant-proxy-and-tools.md` |
| `Concerns\SyncsCompanyRoles` | `docs/agents/auth-and-user-sync.md` |
| Metrics; AI usage; Security events; Email through Twilio | `docs/agents/telemetry-and-email.md` |
| Dashboard + action endpoints | `docs/agents/internal-endpoints.md` |
| Session actions; Legacy cookie scrub | `docs/agents/sessions-and-security.md` |
| Roster reconcile; Timezone propagation; Migrations | `docs/agents/auth-and-user-sync.md` |
| Release channels (bullet); Migration check (bullet) | `docs/agents/release-channels.md` |
| Master data mirrors: framework, qualifications, divisions, locations, vehicles | `docs/agents/master-data-mirrors.md` |
| Master data mirrors: facilities through other agencies | `docs/agents/master-data-entities.md` |
| Security headers, HTTPS and CORS (UNI-1778) | `docs/agents/sessions-and-security.md` |
| Rotating CORE_APP_API_KEY (UNI-1777) | `docs/agents/sessions-and-security.md` |
| Release channels | `docs/agents/release-channels.md` |
| Migration check (`release:check-migrations`) | `docs/agents/release-channels.md` |
| Release discipline | `docs/agents/release-discipline-and-checkouts.md` |
| Blast radius | `docs/agents/release-discipline-and-checkouts.md` |
| Checkouts and in-flight work (as of 2026-08-05) | `docs/agents/release-discipline-and-checkouts.md` |

When you learn something durable, put it in the matching `docs/agents/` file, and add a row to the
tables above if you create a new file.

# Release discipline, blast radius, checkouts

Moved verbatim from this repo's `CLAUDE.md` on 2026-11-30. Covers: How a package change reaches the apps (GitHub `dev-main`, `composer update --prefer-dist`, the lock-fix recipe), why every change has platform-wide blast radius, and the dated list of checkouts and in-flight branches.

Read when your task touches: Shipping any package change, updating apps, `composer.lock` path-repo problems, wiring a new app to the dashboard widget, which checkout or branch to work in.

---

## Release discipline

Apps consume this package from GitHub **`dev-main`** (in `Unified-Solutions-EMS`), not Packagist.
Nothing here reaches an app until it is pushed and the app updates.

1. Change + test here.
2. Push the branch/merge to `main`.
3. In each consuming app: `composer update unified/sso-client --prefer-dist`.
4. Verify the app's `composer.lock` entry for `unified/sso-client` references the **GitHub dist**,
   not a local path repo. A path-repo lock entry deploys as a broken/missing package on Vapor and
   Laravel Cloud.

**Lock-fix recipe** when a lock file is stuck on a path repo or an old commit: temporarily remove the
path repository from the app's `composer.json` → `composer update unified/sso-client --prefer-dist` →
confirm the lock now shows the GitHub dist + expected commit → restore the path repository entry.

When wiring a new app to the SSO dashboard widget, also confirm: `SSO_WEBHOOK_SECRET` in the app's
`.env` matches the app's row in SSO's `applications` table, `config/sso.php` has both `webhook_secret`
and `dashboard_provider`, and the installed package version actually contains the dashboard route.

## Blast radius

Every one of the ~14 platform apps depends on this package. There is no per-app fork.

- Breaking the `/api/user` payload contract or the webhook handling breaks all of them at once.
- Test against at least one real consuming app (CloudPCR or Crew-Scheduling) before pushing —
  package tests alone do not prove the synchronizer still works against a real app schema.
- Schema assumptions are load-bearing: `companies.sso_company_id`, `companies.core_tenant_id`,
  `users.sso_id`, `users.staff_roles`, `company_user_roles`. Guard anything newer with
  `Schema::hasColumn()` the way timezone does, so apps that haven't migrated degrade quietly.
- Adding a webhook event is additive and safe; renaming or changing the shape of an existing one is not.
- The package has no pre-push test gate. Run `phpunit` (`composer test`) and
  `vendor/bin/pint --dirty --format agent` yourself.

## Checkouts and in-flight work (as of 2026-08-05)

There are two working copies of this repo on this machine, on different branches. Docs written in one
do not appear in the other until the branches merge.

- `/Sites/sso-client` — this checkout, on **`feature/roster-reconcile`**, paired with the branch of the
  same name in `/Sites/sso` (SSO adds `GET /api/internal/companies/{company}/users?app={slug}`; the
  package adds the scheduled pull). Merge SSO first, then the package, then update apps.
  **This branch is behind `main`** — it does not contain the timezone propagation that is already
  shipped in apps' vendor copies. Rebase on `main` before merging or you will regress it.
- `/Sites/sso-client-wt-assistant` — worktree on **`feature/unified-assistant`** (2026-10-30), paired with
  branches of the same name in `/Sites/sso` (the assistant service + internal API) and
  `/Sites/Crew-Scheduling` (first `AssistantToolProvider`). Ships the Unified Assistant contract, proxy,
  widget bundle and `<x-unified-assistant />`. Merge order: this package → SSO → Crew → the install
  sweep across every other app (`composer update unified/sso-client --prefer-dist` + mount the component).
- `/Sites/packages/unified/sso-client` — on **`feature/device-authorization`** (Phase 2 of the
  device-authorization program). Ships the `sso.device-lock` middleware, the
  `POST /sso/device/{challenge,verify,register}` handshake proxy, `DeviceGuard`, `DeviceSessionState`,
  the `sso_device_bypasses` table, `SyncsCompanyRoles::hasDeviceBypass()`, and consumption of the
  `device.revoked` webhook. Until that branch merges, every app's shipped package acks and ignores
  `device.revoked`, so revocation only blocks new logins. (Corrected 2026-11-30: the `device.revoked`
  handler is on `main` since commit fdd8c6c, 2026-10-14, so every app's package now ends the revoked
  user's sessions; see `docs/agents/webhooks.md`. The device-lock middleware, handshake proxy, `DeviceGuard`
  and `sso_device_bypasses` are still only on `feature/device-authorization`.) Go-live merge order is
  sso-client → SSO → CloudPCR (which currently pins the package branch and must be reverted to `@dev`).

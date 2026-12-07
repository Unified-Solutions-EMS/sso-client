# Release channels and the migration check

Moved verbatim from this repo's `CLAUDE.md` on 2026-11-30. Covers: Stable and beta deployments of one app on one database (`companies.release_channel`, per-queue beta map, Livewire paths, guard option) and `release:check-migrations`, which fails CI when a migration would break the stable release.

Read when your task touches: `src/Release/**`, `release_channel`, beta, alpha, stable, release candidate, `release:check-migrations`, `tests/Feature/Release/*`, a migration that drops or renames a column.

---

## Release channels and migration check pointers (was CLAUDE.md "What this package provides")

- **Release channels** — stable and beta deployments of one app on one database; see "Release channels" below.
- **Migration check** — `release:check-migrations` fails CI when a migration would break the stable release on the
  shared database; see "Migration check" below.

---

## Release channels

An app can run two production deployments that share ONE production database, **stable** and **beta**,
plus **alpha** with its own database. Each agency is on stable or beta, per app; SSO owns that choice. A
person's pages go to the deployment their selected agency is on, and that agency's queued jobs run on that
deployment's worker. Inert until configured: with no beta address on a stable deployment nothing moves, no
job changes queue, and the only new behaviour is the `sso_company` hand-across below.

**Env (per deployment).** `APP_CHANNEL` (`alpha` | `beta` | `stable`, default `stable`), `RELEASE_STABLE_URL`
(falls back to `APP_URL`), `RELEASE_BETA_URL` (nullable), optional `RELEASE_STABLE_QUEUE` (default unset =
leave the job's queue alone, i.e. the connection's own default) and `RELEASE_BETA_QUEUE` (default `beta`).
Config `sso.release.*` (`channel`, `urls`, `queues`, `never_move` = `['admin', 'admin/*', 'widget', 'widget/*']`,
`never_move_also` = `[]`, `company_model` = `App\Models\Company`, `queue_map` = `[]`, `unmapped_queues` = `beta`,
`guard` = null, `hand_off` = null). Both shared-database deployments set the same two URLs.
**An app's own `config/sso.php` sets only what differs.** `SsoServiceProvider::mergeReleaseConfig()` merges the
`release` block key by key over the package defaults (`urls` and `queues` per channel), so `'release' =>
['never_move_also' => ['reports/*']]` keeps every other default. To keep more paths in place use `never_move_also`:
it is added to `never_move`, so paths the package adds to the default later still apply. A `never_move` the app
sets replaces the default list as before (an app that copied the whole block keeps exactly what it wrote; the copy
can be deleted). Skipped when the config is cached (the cached file already holds the merged block).

**Column.** `companies.release_channel` string(16) default `stable`, from the package migration
`2026_11_28_000000_add_release_channel_to_companies_table` (loaded like `users.staff_roles`; skipped when the
table is missing or the column exists). Purely additive, so the older release keeps working on the same
table. Every reader and writer checks `ReleaseChannel::tableHasColumn()`, so an app that has not migrated reads
every agency as stable. Only "the column is there" is remembered for the life of the process (no query after
that); "not there" is asked again after `MISSING_COLUMN_RECHECK_SECONDS` (60), so an Octane or queue worker started
before the migration starts routing within a minute without a restart. The sign-in sync uses the same check. The model need not list it as fillable; the package uses `forceFill()`.

**Sync (SSO is the source).** `/api/user` `companies[].releaseChannel` at sign-in (`SsoUserSynchronizer::resolveCompanies`,
also on a company created there), and `company.updated` `company.release_channel` (a top-level `release_channel`
is accepted too). Only `stable` and `beta` are written; absent, null, `alpha` or anything else leaves the local
value alone. Apps whose synchronizer extends `SsoUserSynchronizer` (CAD, CloudPCR, wiki, University) inherit it.

**`Release\ReleaseChannel`.** `current()`, `forCompany($modelOrLocalId)`, `forSsoCompanyId()`, `url($channel)`,
`routingActive()` (false on alpha, and on stable until `RELEASE_BETA_URL` is set; true on beta),
`queue($channel)`, `queueForCompany()`, `queueForSsoCompanyId()` (null = leave the queue alone: stable,
unknown agency, or routing not active, answered without a query), `workerQueue($channel)` (the name a worker
listens on), `agencyValue()` (the two-value filter the sync uses).

**What moves (`Middleware\RouteToReleaseChannel`, alias `sso.release-channel`).** Auto-appended to the `web`
group AFTER `EnforceSsoSessionActions`, so an impersonation's `set_company` is in the session first. A plain
page load (GET/HEAD, not ajax / JSON / `X-Livewire`) by a signed-in person whose selected agency is on the other
channel is redirected to the same path and query on that channel's URL, plus `sso_company=<SSO company id of
the selected agency>` (left off when the company is unlinked). Re-read on every page load, so a change from SSO
takes effect on the next click.
- **`Sec-Fetch-Dest` decides what a page is.** When the browser sends it and it is not `document`, `iframe` or
  `frame`, the request is served where it landed: no move, no hand-across, nothing counted. That keeps the
  script SSO's dashboard loads from the app (`widget/fleet-dashboard.js`, `script`), images and file previews
  (`image`) and a plain `fetch()` without a JSON Accept header (`empty`) on this deployment. Without the header
  (older clients, curl, tests) the old rules decide. `widget` and `widget/*` are also in the default never-move list.
- **Frames** (`iframe` / `frame`; SSO's dashboard loads a hidden warm-up frame of each app at its launch address)
  are moved like a page and counted, because a frame is a full document and moving it is harmless, but they never
  start an SSO sign-in: a frame whose `sso_company` does not match the session (or a guest) is served as it is.
  A background sign-in in a frame would race the person's real launch for the OAuth state and could switch the
  app session's agency behind their back; the launch the person clicks does the hand-across.
- **Prefetches** (`Purpose: prefetch`, `Sec-Purpose: prefetch` / `prefetch;prerender`) get the same answer as the
  page would, are never counted toward the loop breaker and never start a sign-in.
- **Inertia** (`X-Inertia`) gets Inertia's 409 + `X-Inertia-Location` full reload instead of a redirect. An
  Inertia prefetch gets the same 409 uncounted: Inertia keeps it and only acts on it if the link is clicked. A
  visit made with old assets (`X-Inertia-Version` differs from the version Inertia's middleware set) is not
  counted, because Inertia's own version reload replaces the answer with a full load of this address, which is
  moved and counted then. That is only knowable when Inertia's middleware runs around this one; when it runs
  after, the version still reads empty and this answer (counted) is what the browser gets.
- **Livewire `wire:navigate`** (`X-Livewire-Navigate`, `''` on Livewire 3, `1` on 4) fetches the next page in the
  background and swaps it in; a cross-origin redirect fails inside that fetch (the click did nothing). Livewire
  has no server answer that forces a full load to another origin (checked in 3.8.12 and 4.3.0: no header, no
  status; Livewire 3's fetch has no error path at all), so a move answers 200 with a tiny page (header
  `X-Sso-Release-Location: <target>`, `no-store`) whose head runs `window.location.replace(<target>)` (carrying
  `Vite::cspNonce()` when the app sets one) with a `<meta http-equiv="refresh">` after
  `REFRESH_FALLBACK_SECONDS` (3) as the fallback for a content security policy that blocks inline scripts, and a
  Continue link. Livewire swaps it in, runs the script, and the browser makes ONE full load of the other
  deployment, where the hand-across runs; the clicked address is replaced in history. (A 0-second refresh made
  Livewire 3 load the target twice: it inserts the refresh after the script has started the load.) Pressing a link
  and a `wire:navigate.hover` prefetch send the identical request, so a navigate fetch is never counted and never
  starts a sign-in (one carrying `sso_company` gets the same page pointing at its own address, so the full load
  does the hand-across); a hover that is never clicked only stores the page. Verified 2026-11-27 headless in
  Chromium and WebKit against the real Livewire 3.8.12 and 4.3.0 bundles on two local origins, with the page this
  middleware renders: click, click with inline scripts blocked, hover only (no load), hover then click, each one
  load of the target.

**The app's hand-off (opt-in, `sso.release.hand_off`).** A class implementing `Contracts\ReleaseHandOff`, resolved from
the container, asked only for a signed-in person whose agency is on the other channel while routing is active (never for
someone staying, guests, admin or never-move paths). `keepInPlace(Request): bool` true = serve this page here and move
the person at a later page load: nothing is redirected and nothing counts toward the loop breaker (for pages that edit
work the browser holds, such as a chart form with an offline save queue; the middleware runs after routing, so the
route name can decide). `response(Request, string $target, string $kind): ?Response` answers the move itself, `$kind`
= `KIND_REDIRECT` (a page load or frame, also the launch-link move), `KIND_NAVIGATE` (`wire:navigate`; the answer must
make the browser load an address itself, like the package's page) or `KIND_INERTIA` (answer with Inertia's 409 +
`X-Inertia-Location`); null = the package's own answer. A typical answer is a page on THIS address that sends what the
browser still holds and only then goes on to `$target` (CloudPCR's `/release/hand-off`); that page's path must be in
`never_move_also`. Answers count toward the loop breaker exactly like the package's redirects. Unset, or set to a class
that does not implement the contract, every answer is the package's own. Tests: `ReleaseHandOffTest`.

**What never moves.** `api/*`, `up`, `livewire/*`, Livewire 4's endpoints (`livewire-<8 hex>/...`: Livewire 4
serves update, script, uploads and previews under `EndpointResolver::prefix()` = `/livewire-` + the first 8 hex
characters of `sha256(APP_KEY.'livewire-endpoint')`, checked in 4.2.2; the exact prefix when Livewire 4 is
installed, plus that pattern; an app page such as `livewire-demo` still moves, and an older
`never_move_also = ['livewire-*']` workaround keeps working), the package sign-in routes (`sso.routes`), `assistant` and
`assistant/*` (none of these see the hand-across either); staff admin pages `admin` and `admin/*` and the dashboard
widget files `widget` and `widget/*` (`sso.release.never_move` plus `never_move_also`), which stay on whichever
deployment opened them so staff can test staff features on both; anything the browser says is not a page; form
posts and background requests; guests; a session with no selected agency; anything on an alpha
deployment; a target with no URL or on this same host. Loop breaker: 3 moves in 60 s per session, then the
page is served here and `RouteToReleaseChannel: redirect loop detected` is logged. Only page loads, frames and
non-prefetch Inertia visits count. **Filament panels have their own middleware stack** (`->middleware([...])` in the
panel provider), not the `web` group, so none of the package's web-group middleware (this one, the session
actions, the legacy cookie scrub, the session metric) runs on panel pages: staff panels stay on whichever
deployment opened them whatever their path.

**The `sso_company` hand-across (also UNI-1928).** SSO launches an app at the right deployment's address with
`?sso_company=<SSO company id>`. On a plain page load carrying it (admin pages included):
- signed in and the session's selected agency has that SSO id: redirect to the same URL without the parameter
  (or, when the agency is on the other channel, straight to the other deployment with it);
- signed in with another agency selected, or a guest: redirect through `sso.routes.redirect` with `intended` =
  the URL without the parameter, so the callback stores the agency SSO's `/api/user` `selectedCompany` names
  (this is what fixes an app session that outlived an agency switch in SSO);
- the parameter is not digits, or there is no company model: dropped.
The parameter never selects, stores or trusts anything: identity and agency only come from the OAuth handshake,
and the callback only selects a company the person is a member of in SSO's answer. Naming a stranger's agency
costs one SSO round trip and changes nothing. Impersonation works because `set_company` is applied before the
comparison. If SSO answers with a different agency than the link named, the person lands on the clean URL with
SSO's agency; should the same link (same clean URL and id, within 300 s) come back, it is not handed across a
second time: it is dropped, `SSO selected a different agency than the launch link named` is logged, and the
page is served.

**Staff areas and other sign-ins.** A staff area that is not `/admin` (say `/staff`) or a client portal is kept in
place with `'release' => ['never_move_also' => ['staff', 'staff/*', 'portal', 'portal/*']]` (adds to the defaults).
The middleware reads ONE guard: `sso.release.guard` (default null = the default guard, the one `Auth::check()` reads
while the web group runs, normally `web`; route middleware such as `auth:portal` only switches the default after
this has run). A person signed in only on another guard (`portal`) is a guest here: never moved, and a launch link
with `sso_company` sends them through the SSO sign-in. Set `sso.release.guard` only when the app's agency sign-in
itself uses another guard. The selected agency is always `session('selected_company_id')`, whatever the guard.

**Queues.** The package's per-agency jobs go on the agency's channel queue: `SeedTrialAfterMasterDataSync`,
`PurgeTrialThenCleanMirrors`, `ReportTrialSeedStatus`, `PullPersonnelRecord`, `WriteThroughDevice` (in their
constructors), the app's `RunTrialSeeder` chain and `RunTrialPurger` (`AppTrialJobs`, when the job has
`onQueue()`, i.e. uses `Queueable`), and `RunLegacyCadMigration` from `cad.migrate_data`. For a stable agency
nothing is set, so a job's own `$queue` still applies; for a beta agency the job (and its chain) goes to
`beta`, overriding any queue of its own. `SendMetricToUnified` and `SendSecurityEventToUnified` have no agency
and stay on `metrics.queue` / `security.queue` (the default). App jobs, queued notifications and mailables use
`Release\Concerns\QueuesOnAgencyChannel`: `$this->onAgencyChannel($companyOrLocalId)` or
`onAgencyChannelBySsoCompanyId($id)` in the constructor (requires `Queueable`).

**Queue map (opt-in, `sso.release.queue_map` + `unmapped_queues`).** One `beta` queue is not enough when an app
keeps kinds of work apart (hour-long imports, clearinghouse traffic, per-minute alerts). The map says, per queue
a job would have used, which queue a BETA agency's job goes to; stable agencies always keep their own queue, and
the connection is never changed. Set it in the app's `config/sso.php` (code, so both deployments have the same map):

```php
'release' => [
    'queue_map' => [
        'default' => 'beta',                 // the connection's default queue (a job with no queue of its own)
        'imports' => 'beta-imports',         // a job on 'imports', any connection
        'redis-long' => ['imports' => 'beta-long-imports'], // only on the redis-long connection (wins)
    ],
    'unmapped_queues' => 'keep',             // 'beta' (default) | 'keep'
],
```
Rules, in order: an entry for the job's connection, then a plain entry; a job already on a beta queue (a map
target or `queues.beta`) stays; the connection's default queue with no entry goes to `queues.beta`; any other named
queue with no entry goes to `queues.beta`, or with `keep` stays on its own queue and is run by stable's worker on
stable's code (the safe choice while adopting gradually). No map = every beta agency's job goes to `queues.beta`, as
before. `ReleaseChannel::queue($channel, $queue, $connection)`, `queueForCompany($company, $queue, $connection)` and
`queueForSsoCompanyId(...)` take the job's own queue and connection (both optional; null = the connection default /
`queue.default`). `sso:release-channel --list` prints the map, what happens to unmapped queues, and one
`queue:work <connection> --queue=<beta queue>` line per beta queue.

What each dispatch style needs:
- Queue set in the constructor BEFORE `onAgencyChannel()`, or a class with none: the trait reads the queue at the call.
- Queue set AFTER the call in the constructor, or `Job::dispatch(...)->onQueue('imports')`: use
  `Release\Concerns\QueuesOnAgencyChannelWhenDispatched` (jobs only) instead. It remembers the agency's channel and
  chooses the beta queue again from the final queue when Laravel's bus pushes the job (it defines the bus's
  `queue($queue, $command)` hook), so the order does not matter. It covers `dispatch()`, `Job::dispatch()`,
  `Bus::dispatch()`, chains and the next job of a chain. With the plain trait, write the agency call last:
  `Job::dispatch($x)->onQueue('imports')->onAgencyChannel($company)` (dispatch forwards both to the job).
- `Queue::push($job)` bypasses the bus: call `onAgencyChannel()` after the queue is set.
- Queued notifications: the trait in the constructor after `onQueue()`. A notification with `viaQueues()` gets its
  queue per channel from there; return `ReleaseChannel::queueForCompany($company, 'mail') ?? 'mail'` in it.
- Mail: `Mail::to($u)->queue(ReleaseChannel::onAgencyChannel((new ClaimPaid($c))->onQueue('mail'), $company))`, or
  the trait in the mailable's constructor after `onQueue()` (the mailable needs `Queueable`). Never pass the queue
  as `Mail::queue($m, 'mail')`'s second argument: the mailer sets it after the helper ran. Do not put the
  WhenDispatched trait on a mailable (`Mailable::queue()` is another method of that name).
- `Bus::batch()`: every job in a batch runs on the BATCH's queue (its own is ignored), so the batch needs it:
  `ReleaseChannel::onAgencyChannel(Bus::batch($jobs)->onQueue('imports'), $company)->dispatch()`. The helper also takes
  a `Bus::chain()`, a pending dispatch, a job or a mailable, reads its current queue and connection, and leaves it
  alone for stable agencies or when routing is off (no query then). `onAgencyChannelBySsoCompanyId()` likewise.

**Workers.** Stable: `queue:work --queue=<default>` exactly as today (`sso:release-channel --list` prints the
name). Beta: `queue:work --queue=beta` with the same connection, `--timeout`, `--tries` / `--backoff` and
`--max-time` as stable's worker, so a beta agency's job is run the way a stable agency's is. Both deployments keep
the SAME queue connection settings (do not point beta's `REDIS_QUEUE` / `SQS_QUEUE` / `DB_QUEUE` at `beta`): a
stable agency's job dispatched on beta is left on the connection default, which must be stable's queue. Only stable runs the scheduler (DEV_GUIDELINES §21, enforced by the package, see "Scheduler guard" below), so
scheduled work for beta agencies runs on stable's code unless the job it dispatches is routed.

**Scheduler guard (package-wide, 2026-12-07).** Beta shares production's database, queues and cache, so a scheduler
switched on there would run every scheduled entry against production data from the release candidate's code, on top
of stable's own runs. The package makes that impossible whatever an app's `routes/console.php` says:
- **`sso.release.schedule_channels`** (default `['stable']`) lists the channels whose scheduler may run anything. On
  any other channel `schedule:run` (and `schedule:work`, which starts `schedule:run` each minute) finds nothing due and
  prints "No scheduled commands are ready to run.", and the package registers none of its own entries
  (`sso:resync-master-data`, the health endpoint's `sso:health-heartbeat`). `schedule:list`, `schedule:test` and code that reads
  `$schedule->events()` see every entry as before.
- **How:** `SsoServiceProvider::guardScheduleByReleaseChannel()` adds a container extender to `Schedule::class`. Laravel's
  console kernel builds a plain `Schedule` in `resolveConsoleSchedule()` (`new Schedule`), so the class cannot be chosen;
  the extender copies that instance (every non-static property, private ones included, by reflection) into
  `Release\ChannelGuardedSchedule`, whose `dueEvents()` answers an empty collection when `Release\ScheduleGuard::allowsSchedule()`
  is false. Extenders run inside `Container::resolve()` before the instance is stored and before any `afterResolving`
  callback, so Laravel 11/12's `withSchedule` (`Artisan::starting` + `make`), Laravel 13's `withSchedule`
  (`afterResolving`), the `Schedule` facade in `routes/console.php`, an app console kernel's `schedule()` and the
  package's own `callAfterResolving` all see the one guarded instance. Checked against Laravel 11.57, 12.75 and 13.45
  (the full package suite on each).
- **Fails safe.** If the schedule was already resolved when the package registered, or the copy throws (a future
  framework property that reflection cannot write), the original schedule is kept, nothing breaks, and
  `ScheduleGuard: could not install the release-channel schedule guard` is logged once per process. The app's own
  `routes/console.php` guard still applies then.
- **Lost `APP_CHANNEL` backstop.** An unset channel reads as stable. When it reads stable but `app.url`'s host contains
  one of `sso.release.channel_host_markers` (default `['-alpha.', '-beta.']`, the platform's naming for channel sites),
  nothing scheduled runs and the mismatch is reported once per process: a log warning and a `release.channel_host_mismatch`
  security event (`warning`, context `{channel, host_marker}`, no host). Production hosts never carry a marker, so
  this cannot stop a real production scheduler. A channel set to `beta` or `alpha` is trusted as written.
- **Widening (deliberate only).** An app whose alpha (its own database) needs its scheduled jobs sets
  `'release' => ['schedule_channels' => ['stable', 'alpha']]` in its own `config/sso.php` (merged over the defaults, the
  list is taken whole). The app's own `routes/console.php` guard (`ReleaseChannel::current() !== STABLE` returns early)
  must be loosened to match, or its entries are still never registered there. Never add `beta` while beta shares
  production's database.

Tests: `tests/Feature/Release/ScheduleGuardTest.php`, `tests/Feature/MasterData/ScheduledResyncTest.php`.

Beta needs at least as many worker processes as it has classes of work that must not block each other: one
`beta` worker runs a 30-minute import and the per-minute alerts one after the other. With a map, run one beta
worker per beta queue, each with the `--timeout` / `--tries` / `--backoff` of stable's worker for the original
queue, on the connection those jobs use.

**Found while adopting (rules).**
- **Batches:** jobs in a `Bus::batch()` take the batch's queue; route the batch, not the jobs (above).
- **Deploys that write to the database** (seeders, data fixes in the deploy command): never deploy stable and beta of
  one app at the same moment; they share the tables, and two seeders racing write twice or deadlock.
- **Deploy steps that stamp or announce a release** (a "new version" row, a cache flag, a broadcast stable's workers
  or pages react to) must not run from beta, or stable's people get told about beta's release.
- **Websockets:** beta uses the SAME websocket app (Reverb / Pusher app id, key, host) as stable; with its own,
  live updates split and a stable dispatcher never sees a beta crew's change.
- **Work held in the browser** under the stable address (offline save queues, uploads in progress, IndexedDB drafts)
  stays with that address; a person who is moved does not take it along. An app with such queues binds
  `sso.release.hand_off`: it keeps the editing pages in place (`keepInPlace`) and answers every other move with a page
  on the old address that drains the queues first (`response`). `never_move_also` alone keeps a page in place but
  leaves anything queued for other records behind on the next page that is moved.
- **Live-operations apps** (dispatch, scheduling on shift): move an agency between shifts, not in the middle of one.
- **Values keyed by a hash of generated output** (a validation result keyed by the XML a release builds) can miss
  across releases: the same record builds different bytes on stable and beta, so the cached answer is not found.
  Expect a recompute, never rely on the hit.

**Not covered.** API routes, incoming webhooks, the mobile app and Assistant tools always hit the address the
caller holds (SSO and the mobile app call one address); form posts and Livewire/ajax requests are served where
they land; scheduled commands; broadcasting.

**Command.** `sso:release-channel {ssoCompanyId} {stable|beta}` sets one agency locally (refuses when no row or
two rows hold that SSO id; SSO's next sign-in sync or `company.updated` replaces it); `--list` prints this
deployment's channel, URLs, worker queues, the queue map with the beta workers it needs, and the agencies not on stable.

**Per-app adoption.**
1. `composer update unified/sso-client --prefer-dist`, deploy, `php artisan migrate` (adds the column). Nothing
   moves yet.
2. A company model other than `App\Models\Company`: set `sso.release.company_model`.
3. The app's own queued jobs / notifications about one agency: add `QueuesOnAgencyChannel` and call it in the
   constructor (after any `onQueue()`; `QueuesOnAgencyChannelWhenDispatched` for jobs whose queue is set later).
   Route batches and queued mail with `ReleaseChannel::onAgencyChannel()`. An app with more than one queue sets
   `queue_map` (start with `unmapped_queues => 'keep'`) and runs a beta worker per beta queue. Give `App\Jobs\RunTrialPurger` the `Queueable` trait if it lacks it.
4. Beta deployment: same database, same queue connection settings, `APP_CHANNEL=beta`, `APP_URL` = the beta
   address, both `RELEASE_*_URL`s; no scheduler; worker `queue:work --queue=beta` with stable's connection, timeout
   and retry settings. Its migrations must stay additive, stable runs on the same tables.
   - **The SAME as stable:** `APP_KEY` (encrypted columns, signed URLs and queued job payloads are read by both),
     `APP_NAME` (Laravel derives the default cache, Redis and session-cookie prefixes from it), the cache store and **`CACHE_PREFIX`** (do not give beta its own: shared locks, rate limits and
     single-use tokens such as `SsoSingleFlight`'s OAuth-state claim and refresh lock, the master-data apply lock
     and the personnel pull guard only work when both deployments see one cache), the same bucket under the same
     disk names (a file uploaded on one is read on the other).
   - **Its own:** `SESSION_COOKIE` (the two hosts must not share a session) and `SSO_REDIRECT_URI` (SSO's OAuth
     client for the app must accept both callback URLs).
5. Stable deployment: set `RELEASE_BETA_URL`. From then on beta agencies move and their jobs go to `beta`.
6. An app with its own agency-switch re-check (Digital Forms' `FollowSsoCompany`, alias `forms.sso-company`,
   which sends every arrival whose referrer is SSO back through SSO sign-in) should remove it when it adopts: the
   `sso_company` hand-across does the same job, only when the agency really differs, and the two together send a
   launch through SSO twice.
7. Truck-Checks PR #76 carries an app-local first version (`config/release.php`, `App\Support\ReleaseChannel`,
   `App\Http\Middleware\RouteToReleaseChannel`, `release:channel`, its own migration): delete those when it
   adopts the package, or it redirects twice.

Tests: `tests/Feature/Release/*`.

## Migration check (`release:check-migrations`)

Stable and beta run on ONE database, so a migration that reaches beta must leave stable's code working: it may
add, never take away or tighten. `php artisan release:check-migrations [--base=origin/main]
[--path=database/migrations] [--format=text|json]` enforces that in CI. It never connects to a database.

**What it reads.** `git diff --name-status --no-renames <merge-base of base and HEAD>` against the working tree,
plus untracked files under the path, so a CI checkout and a local one with uncommitted migrations are judged the
same way. A file that exists on the base ref is an **edit** when its content differs (a hotfix carried to both
branches with the same content is not a change); any other `.php` file is **added**. A missing base ref or a
shallow checkout is a clear error, exit 2 (CI needs `actions/checkout` with `fetch-depth: 0`, which also gives it
`origin/main`).

**How it parses.** PHP's own tokenizer (`PhpToken`), no new dependency (nikic/php-parser is only in the package's
dev tree and in apps through psysh/phpunit, so it is not guaranteed at runtime). `Release\Migrations\MigrationAnalyzer`
finds `up()` (`down()` is never read), then judges `Schema::` calls (also `\Illuminate\...\Schema` and
`Schema::connection(...)->`), every `$table->...` chain inside a `Schema::table()` closure (whatever the variable is
called, including inside `if` blocks), and `DB::statement()` / `DB::unprepared()` (also through `connection()`).
Tables created anywhere in the migrations being checked (`Schema::create`) are new, not existing: nothing on them
is flagged.

**Rules** (`MigrationAnalyzer::RULES`, each finding prints file, line and the one-sentence reason):

| Rule | Flags |
|---|---|
| `drop-table` | `Schema::drop/dropIfExists/dropAllTables`, `$table->drop()` on an existing table |
| `drop-column` | `dropColumn`, `dropColumns`, `removeColumn`, `dropTimestamps`, `dropSoftDeletes`, `dropMorphs`, `dropRememberToken`, `dropConstrainedForeignId(For)`, `dropForeignIdFor`, `Schema::dropColumns` |
| `rename-table` | `Schema::rename`, `$table->rename()` |
| `rename-column` | `renameColumn` |
| `not-null-column` | a column added to an existing table with neither `nullable()` nor `default()`/`useCurrent()`/a generated expression (timestamps, softDeletes, nullable morphs and rememberToken are nullable already) |
| `change-column` | any `->change()`; always flagged, a person must compare it with stable |
| `unique-index` | `unique()`, `primary()`, a `->unique()`/`->primary()` modifier, or an auto-increment key, on an existing table |
| `foreign-key` | `foreign()`, `->constrained()`, `->references()` on an existing table |
| `not-null` | `->nullable(false)` (with or without `change()`) |
| `raw-sql` | `DB::statement`/`unprepared` whose literal SQL contains ALTER, DROP, RENAME or TRUNCATE |
| `raw-sql-unreadable` | the same calls when the SQL is built from variables or method calls and has none of those words |
| `edited-migration` | a migration file already on the base ref was changed or deleted (it has run in production; the change never will) |

Fine, never flagged: a new table with anything in it; a nullable or defaulted column; a plain `index()`; dropping an
index or a foreign key (loosens); data updates (`DB::table()->update()`, `DB::statement('UPDATE ...')`).
**A unique or foreign key that includes a column this migration adds as nullable with no default is fine**, even
from another `Schema::table()` closure in the same file: stable never writes that column, and MySQL does not enforce
a unique or foreign key on a row where any key column is NULL (the qualifications mirror's
`(company_id, sso_qualification_id)` index is exactly this).

**Escape hatch, reviewed.** A comment line directly above the flagged statement (only comments or blank lines in
between):

    // release-check: allow drop-column - stable stopped reading legacy_notes in 2026.11.02

The rule name must match and the reason is required; a malformed allow comment is not applied and the finding says
so. For `edited-migration` the comment may sit anywhere in the file. An allowed finding is still printed, under
"ALLOWED BY COMMENT: A PERSON MUST CONFIRM THE STABLE RELEASE STILL WORKS", and does not fail the run. **A
migration carrying an allow comment is always high risk** (the DevOps path check already treats every migration
as high risk): a person reviews it line by line against the stable release's code before it merges, and the PR
says what stable does with the thing being dropped or tightened. The usual safe path is two releases: stop using
the column in one release, drop it in a later one once that release is stable.

**Exit codes.** 0 nothing blocked (allowed findings may be printed), 1 something blocked, 2 could not compare
(missing ref, shallow clone, not a git checkout). `--format=json` prints `{base, path, added, edited, failed,
findings: [{file, line, rule, reason, allowed, allowed_because, note}]}` (or `{base, error}` with exit 2).

**Not seen** (a person still reads migrations): statements reached through the migration's own helper methods or
closures stored in arrays (Crew's `$columns = ['x' => fn (Blueprint $b) => ...]` mirror migrations), table and
column names held in constants or variables (a key on such a column cannot be matched to the new nullable column,
so it is flagged), `Schema::getConnection()` / query-builder schema calls, and data deletions.

**CI step (per app; Truck-Checks first).** After Composer install, on pull requests and pushes for `alpha` and
`beta`:

```yaml
      - name: Migrations safe for the stable release
        if: github.base_ref == 'alpha' || github.base_ref == 'beta' || github.ref_name == 'alpha' || github.ref_name == 'beta'
        run: php artisan release:check-migrations --base=origin/main
```

Tests: `tests/Unit/Release/MigrationAnalyzerTest.php` (fixtures in `tests/Fixtures/migrations/`, one per rule) and
`tests/Feature/Release/CheckMigrationsCommandTest.php` (real throwaway git repositories: committed, untracked,
edited, allowed, JSON, missing ref, shallow clone).

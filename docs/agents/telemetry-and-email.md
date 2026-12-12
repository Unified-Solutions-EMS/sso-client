# Metrics, AI usage, security events, email

Moved verbatim from this repo's `CLAUDE.md` on 2026-11-30. Covers: The `Metrics` facade and session heartbeat middleware, `AiUsage::record`, the `SecurityEvents` facade, Sentry context tags, and the `twilio-comms` mail transport.

Read when your task touches: `src/Metrics/**`, `src/Sentry/**`, `TagSentryContext`, `Metrics::`, `TrackSessionMetric`, `AiUsage`, `SecurityEvents::`, honeytokens, `src/Mail/TwilioCommsTransport.php`, `MAIL_MAILER=twilio-comms`, sending email.

---

## Metrics, AI usage, security events, email through Twilio (was CLAUDE.md "What this package provides")

- **Metrics** — `Metrics` facade (aliased globally) for domain emits and `Metrics\Middleware\TrackSessionMetric`
  (`metrics.session`) for `session.start` heartbeats, appended to an app's `web` group. Context keys
  `local_company_id` / `local_user_id` are translated to SSO ids by `EloquentMetricContextResolver`
  via `companies.sso_company_id` / `users.sso_id`. `METRICS_APP_KEY` must be the SSO registry slug.
- **AI usage** — `AiUsage::record($feature, $purpose, $model, $inputTokens, $outputTokens, $cachedTokens,
  $audioSeconds, $durationMs, $outcome, $surface, $attribution)` (`Metrics\AiUsage`, facade aliased globally)
  is the one place the `ai.request` event is shaped: one call per model call, forwarded through
  `Metrics::increment()` so id translation and queueing stay there. Feature keys are sanitised to
  `[a-z0-9_-]{1,40}`; null/zero optionals are dropped (token counts always sent); surface defaults to
  `mobile` on `api/mobile/*`, `queue` in console without a routed request, else `web`. Fail-silent.
  Context must stay PHI-free: never prompt text, transcripts or file names. ai-core forwards here.
- **Security events** — `SecurityEvents` facade (aliased globally) records attack-signal events to SSO's
  `/api/internal/security-events/ingest` (CORE_APP_API_KEY auth, endpoint derived from `SSO_BASE_URL`,
  app key falls back to `METRICS_APP_KEY` → `SSO_APP_SLUG`, so already-wired apps need zero config).
  Auto-recorded with no per-app wiring: failed logins / lockouts / password resets (Laravel auth events),
  `internal_api.auth_failed` and, during a key rotation, `internal_api.previous_key_used`
  (`ValidateCoreApiKey`; see "Rotating CORE_APP_API_KEY"), and `webhook.signature_failed` (the package's HMAC
  endpoints, now verified via the shared `VerifiesSsoWebhookSignature` trait). Honeytokens:
  `SECURITY_HONEYTOKEN_KEYS` (decoy API keys) and `SECURITY_CANARY_EMAILS` (decoy accounts) — any use
  records a critical event. Severities info/warning/critical; critical alerts immediately on the SSO side.
  Best-effort like Metrics: unconfigured apps log-and-noop, the send job swallows all failures (on a
  sync queue it runs inside the calling request, so it must never raise), and recording defaults to
  OFF under unit tests — pipeline tests opt back in with `config(['security.enabled' => true])`.
- **Grouping repeated security events (2026-12-08)** — `Security\SecurityEventCoalescer`. One cause must not
  become thousands of reports (a signing mismatch sent 13,722 `webhook.signature_failed` from the public
  website). Time is cut into fixed windows (`security.coalesce.window_seconds`, `SECURITY_EVENTS_COALESCE_WINDOW`,
  default 300). The first occurrence of an event in a window is sent at once, as before; further identical
  ones only bump a counter in the shared cache (`Cache::add` + `increment`); after the window one summary
  report goes with `count` (the repeats, not counting the first), `first_occurred_at`, `last_occurred_at`
  (`occurred_at` = last). **"The same event"** = app, event name, severity, route, source IP,
  `sso_company_id`, `sso_user_id` and every context key except the per-occurrence keys listed in
  `SUMMARISED_CONTEXT` (today only `webhook.signature_failed` → `sso_event`, sent as a counted
  `sso_event_counts` map capped at 10 values plus `(other)`). User agent is not compared. So distinct
  user/IP pairs and distinct emails on failed logins stay separate. **Never grouped:** severity `critical`,
  `honeytoken.api_key_used`, `auth.canary_login_attempt`, and anything in `security.coalesce.never`.
  **Sending the summary without a scheduler:** the first counted repeat queues `Jobs\FlushSecurityEventSummary`
  delayed to the window end + 5 s; the next occurrence of the same event in a later window also sends any
  pending summary. Both claim the window with `Cache::add` (sent once); a job that runs early does nothing.
  **Fails open:** a cache error, a cache that is not shared (`array`, `file`: only `database`, `redis`,
  `memcached`, `dynamodb` group), a `sync`/`null` queue (cannot delay the job) or
  `SECURITY_EVENTS_COALESCE=false` means every event is sent on its own as before. Needs SSO with the
  `count` columns (SSO #452); SSO's velocity rules sum `count`. Tests: `tests/Feature/Security/SecurityEventGroupingTest.php`.
- **Sentry context (2026-12-01)** — `Sentry\SentryContext` (scoped binding) tags every Sentry event so an error says
  who it hit. Ids only, never email, name or IP. Inert unless `sentry/sentry` is installed (`class_exists(SentrySdk)`;
  the package only has it in `require-dev` for its tests), and best-effort like Metrics: every failure is swallowed.
  - **Every event** (web, jobs, commands): `app_slug` = `sso.app_slug`, `channel` = `ReleaseChannel::current()`
    (`APP_CHANNEL`, alpha / beta / stable, default stable). Set from an `$app->booted()` callback, after
    sentry-laravel's provider has made its hub current (the hub is taken from the container's `HubInterface` when
    bound), so sentry-laravel's per-job scopes inherit them. No agency is guessed for jobs or commands.
  - **Signed-in requests:** user `{id: <users.sso_id>}` plus tags `sso_user_id`, `sso_company_id` (the SSO id of
    `session('selected_company_id')`, through the bound `MetricContextResolver`, one lookup per request) and
    `impersonating` (`true` when the session has `impersonator_id`). A guest clears all four, so a long-running worker
    never carries the last person forward. A user with no `sso_id` gets no user.
  - **Where it runs:** `Middleware\TagSentryContext` (alias `sso.sentry-context`), auto-appended to the `web` group right
    after `EnforceSsoSessionActions` and before the route runs; a listener on `Illuminate\Auth\Events\Authenticated`
    (fires whenever a session guard learns the user: Filament panels, which skip the `web` group, and sign-ins later in
    the request such as the SSO callback); and `AssistantActorResolver::prepare()`, which tags the two ids SSO named.
  - **One-off scripts send nothing (DEV-141, 2026-12-12).** When PHP runs from the command line and the script it
    started with is outside the app folder (`php /tmp/q1.php` through a Laravel Cloud command), `applyGlobal()` adds an
    event processor that drops every event and transaction: their typos were filed as stable database errors
    (CLOUDPCR-A9, AA, AC, AD) and the person running them already sees the error. Artisan (tinker, workers, the
    scheduler), web requests and phpunit start inside the app folder and are untouched. Package tests point
    `SCRIPT_FILENAME` at the testbench skeleton's `artisan`, because testbench's base path is not where phpunit starts.
  - **Apps add nothing** beyond the package update. App code must not reuse these tag names (SSO's SMS paths set
    `channel` = `sms` inside a `withScope`, which hides the release channel on those events only). Tests:
    `tests/Feature/Sentry/SentryContextTest.php`.
- **Email through Twilio (`twilio-comms` mail transport, 2026-11-24)** — `Mail\TwilioCommsTransport`, registered by
  `SsoServiceProvider` (`Mail::extend('twilio-comms')` once `mail.manager` resolves) along with a default
  `mail.mailers.twilio-comms` entry when the app's `config/mail.php` has none, so an app needs no code. It posts to
  Twilio's Comms email API (`POST https://comms.twilio.com/v1/Emails`, Basic auth with the account SID + auth token,
  202 + `operationId` = accepted, not delivered; the `operationId` becomes the sent message's id). Config
  `config/twilio-comms.php`. **Env an app sets:** `MAIL_MAILER=twilio-comms`, `TWILIO_ACCOUNT_SID`,
  `TWILIO_AUTH_TOKEN`, `MAIL_FROM_ADDRESS` (a domain verified in Twilio, e.g. `noreply@unified-apps.com`),
  `MAIL_FROM_NAME`; optional `TWILIO_COMMS_EMAIL_ENDPOINT`, `TWILIO_COMMS_EMAIL_TIMEOUT` (30 s),
  `TWILIO_COMMS_EMAIL_CONNECT_TIMEOUT` (5 s). These are the env names SSO, Public_Website and Bridge already use,
  so their own copies can be deleted with no env change; an endpoint in the app's own mailer entry still wins.
  **What Twilio accepts decides the mapping** (its documented body: `from {address, name}` (name required),
  `to [{address, name?}]` (up to 10,000, each its own copy), `content {subject, html (required), text?, headers?,
  attachments? [{filename, contentType, content base64, cid?}]}`, 10 MB per request; no cc / bcc / reply-to field,
  and To / CC / BCC / Reply-To are headers it refuses):
  - **to + cc** go in one request, de-duplicated; each address gets its own copy, so recipients no longer see each
    other on the To / Cc lines.
  - **bcc**: one request per address (never in a shared batch), so no other recipient can be shown it. A failure on
    a later bcc request throws after the earlier requests were accepted; a queue retry resends all of them.
  - **reply-to**: dropped, the message is sent, and `Twilio Comms email: reply-to dropped…` is logged at warning with
    `message_id` + `reply_to_count` only. Sending it 400s the whole message (Public_Website found this 2026-07-12).
    Put a reply address in the body.
  - **attachments** (PDFs etc.) are sent base64 with filename + content type; **inline images** carry `cid` (the
    content id Laravel's `embed()` writes, or the name Symfony's `embed($file, 'logo')` lets the HTML use). Over
    10 MB total is refused before sending.
  - **custom headers** (List-Unsubscribe, `X-*`) go in `content.headers`; envelope and MIME headers are left out.
  - **text-only mail** (`Mail::raw`) gets an html part built from the text (Twilio requires html); Twilio builds the
    text part itself when only html is sent.
  - **Failures:** a non-2xx throws `TransportException("Twilio Comms email send failed (HTTP {status}, Twilio error
    {code}).")` with the HTTP status as its code. Twilio's message text is never included (it echoes rejected
    addresses), nor the body, subject or recipients: mail can carry PHI and these exceptions reach Sentry. 429 and 503
    are retried twice after `Retry-After` (capped at 5 s); 500s (Twilio says do not retry) and timeouts / connection
    failures are not retried, because the API has no idempotency key and a resend after an unanswered request could
    deliver twice; the exception lets the queue's retry decide. Missing credentials throw before any request.
  - **Liquid:** Twilio documents Liquid templating in subject / html / text, so a literal `{{` or `{%` in a mail body
    may be read as a template tag. Blade output rarely has one; whether Twilio applies Liquid to a recipient with no
    `variables` is not verified on a real send.
  - **Apps with their own copy** (SSO, Public_Website: `app/Mail/Transport/TwilioCommsTransport.php` +
    `Mail::extend('twilio-comms')` in `AppServiceProvider`): the app provider boots after the package's, so its
    `extend()` replaces the package's and the app's copy keeps sending until it is deleted; nothing is sent twice.
    Delete the copy, its `Mail::extend` call and SSO's `mail.twilio_comms.send_custom_headers` flag (headers are now
    always sent) in the same PR as the package update. Bridge does not use this package and keeps its copy.
  - **Switching an app from SendGrid:** `composer update unified/sso-client --prefer-dist`, deploy; set
    `TWILIO_ACCOUNT_SID` / `TWILIO_AUTH_TOKEN`, `MAIL_FROM_ADDRESS`, then `MAIL_MAILER=twilio-comms`; send one test
    mail; remove `MAIL_HOST` / `MAIL_PORT` / `MAIL_USERNAME` / `MAIL_PASSWORD`. Deploy the package before flipping
    `MAIL_MAILER` or every send fails with "Unsupported mail transport". Tests: `tests/Feature/Mail/TwilioCommsTransportTest.php`.

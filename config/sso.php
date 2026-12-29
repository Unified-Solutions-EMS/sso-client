<?php

use Illuminate\Support\Str;

return [

    /*
    |--------------------------------------------------------------------------
    | SSO Base URL
    |--------------------------------------------------------------------------
    |
    | The base URL of the SSO application (e.g., https://sso.unified-apps.com).
    |
    */
    'base_url' => env('SSO_BASE_URL', 'https://sso.unified-apps.com'),

    /*
    |--------------------------------------------------------------------------
    | OAuth2 Client Credentials
    |--------------------------------------------------------------------------
    |
    | The Passport client ID and secret for this application.
    |
    */
    'client_id' => env('SSO_CLIENT_ID'),
    'client_secret' => env('SSO_CLIENT_SECRET'),
    'redirect_uri' => env('SSO_REDIRECT_URI'),

    /*
    |--------------------------------------------------------------------------
    | Application Slug
    |--------------------------------------------------------------------------
    |
    | This app's slug in the SSO application registry (e.g. "cloudpcr"). Used
    | to pick this app's slice of role data out of the SSO payload and to
    | guard app-scoped webhooks. Defaults to a slug of the app name.
    |
    */
    'app_slug' => env('SSO_APP_SLUG', Str::slug(env('APP_NAME', 'app'))),

    /*
    |--------------------------------------------------------------------------
    | Token Lifetimes
    |--------------------------------------------------------------------------
    |
    | Access token lifetime in seconds. Refresh happens automatically via
    | middleware when the access token expires.
    |
    */
    'token_lifetime' => env('SSO_TOKEN_LIFETIME', 3600),

    /*
    |--------------------------------------------------------------------------
    | HTTP Timeout
    |--------------------------------------------------------------------------
    |
    | Timeout in seconds for HTTP requests to the SSO server.
    |
    */
    'timeout' => env('SSO_TIMEOUT', 10),

    /*
    |--------------------------------------------------------------------------
    | Local Dev Auth Bypass
    |--------------------------------------------------------------------------
    |
    | When true and APP_ENV=local, allows local username/password login
    | without SSO redirect.
    |
    */
    'enable_local_dev_auth' => env('LOCAL_DEV_AUTH', false),

    /*
    |--------------------------------------------------------------------------
    | Webhook Secret
    |--------------------------------------------------------------------------
    |
    | HMAC secret used to verify incoming webhook payloads from the SSO server.
    | Must match the webhook_secret configured for this app in the SSO admin.
    |
    */
    'webhook_secret' => env('SSO_WEBHOOK_SECRET'),

    /*
    |--------------------------------------------------------------------------
    | Previous internal API key (rotation window)
    |--------------------------------------------------------------------------
    |
    | While CORE_APP_API_KEY is being rotated, ValidateCoreApiKey also accepts
    | the key that was current before the rotation. The current key itself is
    | read from config('app.core_api_key') as always. Each request that still
    | presents the previous key records an info-level
    | internal_api.previous_key_used security event (at most once per route
    | every five minutes), so the previous key can be removed once those
    | stop. Leave unset outside a rotation; an empty value never matches.
    |
    */
    'core_api_key_previous' => env('CORE_APP_API_KEY_PREVIOUS'),

    /*
    |--------------------------------------------------------------------------
    | Dashboard Data Provider
    |--------------------------------------------------------------------------
    |
    | A class implementing DashboardDataProvider that returns widget data
    | for the SSO dashboard. Set to null if this app has no dashboard widget.
    |
    */
    'dashboard_provider' => null,

    /*
    |--------------------------------------------------------------------------
    | Action Handlers
    |--------------------------------------------------------------------------
    |
    | Map of action names to handler classes implementing SsoActionHandler.
    | SSO sends HMAC-signed POST requests to /api/sso/actions/{action}.
    |
    */
    'action_handlers' => [
        // 'create-service-request' => \App\Services\SsoActions\CreateServiceRequest::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Legacy Cookie Scrub
    |--------------------------------------------------------------------------
    |
    | Cookies the legacy ASP.NET application set, several of them on the parent
    | domain, which browsers keep sending to every Laravel app on the platform
    | long after the customer moved off it. PurgeLegacyApexCookies expires each
    | listed name in both its host-only and parent-domain form whenever the
    | request still carries it.
    |
    | Every name below is one the legacy app provably SET (Unified.Base):
    |
    |   .AspNetCore.Identity.Application  Web.Mvc/Startup/Startup.cs:121-131,
    |                                     the only cookie given an explicit
    |                                     Domain of ".{App:Domain}"
    |   Abp.TenantId                      Web.Core/Controllers/CloudPCRControllerBase.cs:23,
    |                                     and client side with abp.domain from
    |                                     Areas/App/Views/Layout/_Layout.cshtml:109
    |   userInfo                          Common/Modals/_InactivityControllerNotifyModal.js:65,
    |                                     written with abp.domain
    |   utmSource / utmMedium /           Views/Account/Login.cshtml:39-53, written
    |   utmCampaign / utmTerm /           with abp.domain for any utm_* query param
    |   utmContent
    |   v4-sso-attempts                   Web.Mvc/Startup/AuthConfigurer.cs:34,89
    |   UserLastActivity                  Common/Scripts/InactivityController.js:31,65
    |   cookieconsent_status              Common/Scripts/cookieConsent.js
    |   Public-XSRF-TOKEN                 Web.Public/Startup/CloudPCRWebFrontEndModule.cs:30
    |
    | Deliberately NOT listed: XSRF-TOKEN (the legacy app sets it host-only, but
    | it is also every Laravel app's own CSRF cookie), anything ending in
    | _session, Abp.AuthToken (the only write is commented out), enc_auth_token
    | (a query parameter, never a cookie), and the framework cookies whose names
    | carry a generated hash. The middleware refuses the first two categories
    | outright regardless of what this list says.
    |
    */
    'legacy_cookies' => [
        'apex_domain' => env('SSO_LEGACY_COOKIE_DOMAIN', '.unified-apps.com'),
        'names' => [
            '.AspNetCore.Identity.Application',
            'Abp.TenantId',
            'userInfo',
            'v4-sso-attempts',
            'UserLastActivity',
            'cookieconsent_status',
            'Public-XSRF-TOKEN',
            'utmSource',
            'utmMedium',
            'utmCampaign',
            'utmTerm',
            'utmContent',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Trial Sample-Account Purge
    |--------------------------------------------------------------------------
    |
    | Policy for `sso:purge-fake-users`, which clears the throwaway crew logins
    | a trial signup creates once SSO confirms the company has converted.
    |
    | The command discovers references to those accounts from the schema. It
    | unlinks whatever it finds (never deletes the record) unless the table is
    | listed in `pivot_tables`, where the row IS the membership and is removed.
    | A NOT NULL reference in no list is reported as a blocker and aborts the
    | run — add the table here if the row is pure membership, otherwise make
    | the column nullable. Apps append their own: Billing `agency_user`,
    | Crew-Scheduling `time_off_policy_user`, Drug-Tracking
    | `location_checkout_members`.
    |
    */
    'fake_user_purge' => [
        'users_table' => 'users',
        'companies_table' => 'companies',

        'pivot_tables' => [
            'company_user',
            'company_user_roles',
            'model_has_roles',
            'model_has_permissions',
            'notifications',
            'sessions',
            'oauth_access_tokens',
        ],

        // Columns that reference users by convention rather than a declared
        // foreign key, which is how most of these apps are built.
        'reference_columns' => [
            'user_id',
            'created_by',
            'updated_by',
        ],

        // table => [id column, type column] for polymorphic references, so a
        // row belonging to another morph type is never touched.
        'polymorphic' => [
            'notifications' => ['notifiable_id', 'notifiable_type'],
            'model_has_roles' => ['model_id', 'model_type'],
            'model_has_permissions' => ['model_id', 'model_type'],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Callback Loop Breaker
    |--------------------------------------------------------------------------
    |
    | A failing SSO callback normally redirects to the login route, which
    | re-enters the SSO flow, which succeeds instantly against the user's live
    | SSO session and lands back on the failing callback. Any deterministic
    | failure therefore loops forever (UNI-416). After this many consecutive
    | failures inside the window, the callback renders the sso::sign-in-failed
    | view with a 500 instead of redirecting.
    |
    */
    'callback_failure_threshold' => env('SSO_CALLBACK_FAILURE_THRESHOLD', 3),
    'callback_failure_window_seconds' => env('SSO_CALLBACK_FAILURE_WINDOW', 120),

    /*
    |--------------------------------------------------------------------------
    | Concurrency Coordination
    |--------------------------------------------------------------------------
    |
    | An OAuth authorization code and a Passport refresh token may each be
    | spent exactly once, and the session cannot enforce that: overlapping
    | requests all read the session as it was before any of them wrote, so they
    | all believe they hold an unspent credential. SsoSingleFlight settles it in
    | the cache instead, where a conditional write is atomic across every app
    | instance.
    |
    | Leave the store null to use the app's default cache. Point it at a named
    | store only if that default is per-instance (array, file) — those cannot
    | coordinate anything, and the package will simply fall back to the old
    | behaviour rather than block a login.
    |
    | state_claim_ttl_seconds outlives the authorization code it guards.
    | refresh_share_ttl_seconds only has to outlive the burst of requests that
    | were in flight when the access token aged out.
    |
    */
    'coordination_store' => env('SSO_COORDINATION_STORE'),
    'state_claim_ttl_seconds' => env('SSO_STATE_CLAIM_TTL', 600),
    'refresh_share_ttl_seconds' => env('SSO_REFRESH_SHARE_TTL', 60),
    'refresh_lock_seconds' => env('SSO_REFRESH_LOCK_SECONDS', 20),
    'refresh_lock_wait_seconds' => env('SSO_REFRESH_LOCK_WAIT', 8),

    /*
    |--------------------------------------------------------------------------
    | Master Data Mirrors
    |--------------------------------------------------------------------------
    |
    | SSO is canonical for shared master data. Each entity listed here is a
    | read-only local mirror kept fresh by SSO webhooks, the /api/user login
    | payload and `sso:resync-master-data`. Opt in per entity, and only after
    | publishing and running the entity's mirror migration
    | (`php artisan vendor:publish --tag=sso-master-data`). While an entity is
    | false its webhooks are acknowledged and ignored.
    |
    | An app whose own config/sso.php defines `master_data` replaces this
    | whole array (mergeConfigFrom is shallow): list every key the app uses
    | there. Keys it leaves out read as false.
    |
    */
    'master_data' => [
        'qualifications' => env('SSO_MASTER_DATA_QUALIFICATIONS', false),
        'divisions' => env('SSO_MASTER_DATA_DIVISIONS', false),
        // Locations (formerly "stations"). Bind a LocationProjection first if
        // the app's table is not Crew-shaped `locations` (CloudPCR: dem_locations).
        'locations' => env('SSO_MASTER_DATA_LOCATIONS', false),
        // Vehicles. Bind a VehicleProjection first if the app's table is not a
        // `vehicles` table with the contract's column names (CloudPCR: dem_vehicles).
        'vehicles' => env('SSO_MASTER_DATA_VEHICLES', false),
        // Facilities (destinations). Bind a FacilityProjection first if the
        // app's table is not a `facilities` table with the contract's column
        // names (CloudPCR: dem_facility_entries under dem_facilities groups).
        'facilities' => env('SSO_MASTER_DATA_FACILITIES', false),
        // Medications and procedures. The mirror tables are the package's
        // own (sso_medications / sso_procedures); bind a MedicationProjection
        // / ProcedureProjection to carry them into the app (CloudPCR: the
        // per-state, per-level configuration groups).
        'medications' => env('SSO_MASTER_DATA_MEDICATIONS', false),
        'procedures' => env('SSO_MASTER_DATA_PROCEDURES', false),
        // Personnel (NEMSIS dPersonnel, one record per person per company).
        // Bind a PersonnelProjection first unless the package's sso_personnel
        // read model is enough (CloudPCR: dem_personnel; HR: personnel_profiles),
        // and push before turning this on.
        'personnel' => env('SSO_MASTER_DATA_PERSONNEL', false),
        // Agency information, contacts, devices and state configurations
        // (NEMSIS dAgency, dContact, dDevice, dConfiguration .10-.17). Bind
        // the entity's projection first unless the package's sso_* read model
        // is enough (CloudPCR: dem_agencies, dem_contacts, dem_devices,
        // dem_configurations), and push before turning each on.
        'agency' => env('SSO_MASTER_DATA_AGENCY', false),
        'contacts' => env('SSO_MASTER_DATA_CONTACTS', false),
        'devices' => env('SSO_MASTER_DATA_DEVICES', false),
        'state_configurations' => env('SSO_MASTER_DATA_STATE_CONFIGURATIONS', false),
        // Units ("Unit/Resource": Medic 1, Engine 3). Bind a UnitProjection
        // first unless the package's sso_units read model is enough (CAD:
        // units, Crew: resources, Fire: neris_station_units), and push
        // divisions, locations and vehicles before units.
        'units' => env('SSO_MASTER_DATA_UNITS', false),
        // Rotations (a repeating day cycle with timed on-duty blocks, run by
        // units and people). Read model sso_rotations + blocks + assignments;
        // read it with Unified\SsoClient\Rotations\MirroredRotations. Turn
        // units on first: assignments name units by SSO id.
        'rotations' => env('SSO_MASTER_DATA_ROTATIONS', false),
        // Other agencies (the agencies an agency's crews work with, from the
        // state's agency list or added by hand). Read model
        // sso_other_agencies; OtherAgencyMirror::pushRow() sends one row the
        // app created itself up to SSO.
        'other_agencies' => env('SSO_MASTER_DATA_OTHER_AGENCIES', false),

        // Daily `sso:resync-master-data <entity>` for every enabled entity,
        // so assignments dropped by early-arriving webhooks (user not yet
        // provisioned) heal without waiting for that user to log in.
        'schedule_resync' => env('SSO_MASTER_DATA_SCHEDULE_RESYNC', true),

        // Seconds for the resync fetch and the push import. SSO's import fans
        // out per user synchronously, far beyond the 10 s login timeout.
        'timeout' => env('SSO_MASTER_DATA_TIMEOUT', 120),

        // Webhook deliveries for one company and entity run one at a time
        // (MirrorApplyLock, in the coordination store). A delivery waits this
        // long for the one ahead of it, then runs anyway: SSO gives up on an
        // answer after 30 s. The lock expires on its own after the TTL.
        'apply_lock_wait_seconds' => env('SSO_MASTER_DATA_APPLY_LOCK_WAIT', 20),
        'apply_lock_ttl_seconds' => env('SSO_MASTER_DATA_APPLY_LOCK_TTL', 120),
    ],

    /*
    |--------------------------------------------------------------------------
    | Unified Assistant
    |--------------------------------------------------------------------------
    |
    | The one platform-wide assistant that does tasks for agency admins. The
    | model runs in SSO; this package mounts the drawer (<x-unified-assistant />),
    | proxies the widget's same-origin calls to SSO with CORE_APP_API_KEY and
    | the identity from this app's session, and serves this app's tools to
    | SSO from the bound AssistantToolProvider.
    |
    | enabled        launcher, widget bundle and proxy routes
    | proxy          SSO sets false: it is the host and serves /assistant/*
    |                itself, in-process
    | bundle_source  where GET /assistant/widget.js gets the bundle: 'sso'
    |                fetches {SSO_BASE_URL}/assistant/widget.js and caches it
    |                (a widget fix ships by deploying SSO); 'local' serves the
    |                committed dist/assistant.js. SSO sets 'local' (it is the
    |                origin); proxy = false implies it. Apps fall back to the
    |                committed copy while SSO cannot be reached.
    | bundle_cache_seconds  how long an app keeps SSO's bundle before asking again
    | middleware     for the proxy routes (a signed-in web session)
    | timeout        seconds to wait for SSO on a turn (tool calls fan out)
    | tool_provider  FQCN implementing Contracts\AssistantToolProvider, or
    |                bind the interface in AppServiceProvider instead
    | guidance_provider  optional, the same way: a FQCN implementing
    |                Contracts\AssistantGuidanceProvider (what the Assistant
    |                should know about this app)
    | path           URL prefix for the widget bundle and proxy routes
    | visitor        public website only (ASSISTANT_VISITOR_MODE): the drawer
    |                also renders for guests, who are identified by an
    |                anonymous id kept in the encrypted `unified_visitor`
    |                cookie and limited to 60 proxy requests a minute per IP
    |
    | The local user and company rows are found through the same model
    | classes and sso id columns Metrics uses (config/metrics.php).
    |
    */
    'assistant' => [
        'enabled' => env('SSO_ASSISTANT_ENABLED', true),
        'proxy' => true,
        'bundle_source' => 'sso',
        'bundle_cache_seconds' => (int) env('SSO_ASSISTANT_BUNDLE_CACHE_SECONDS', 3600),
        'middleware' => ['web', 'auth'],
        'timeout' => (int) env('SSO_ASSISTANT_TIMEOUT', 120),
        'tool_provider' => null,
        'guidance_provider' => null,
        'path' => '/assistant',
        'visitor' => (bool) env('ASSISTANT_VISITOR_MODE', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Release channels
    |--------------------------------------------------------------------------
    |
    | An app can run two production deployments on ONE database, stable and
    | beta (plus alpha, which has its own database). Each agency's
    | companies.release_channel (stable or beta, set by SSO per app) decides
    | which one its people's pages and its queued jobs go to.
    |
    | channel        alpha, beta or stable: what THIS deployment runs
    | urls           base address of each shared-database deployment; a
    |                channel with no address is never sent anyone, and with
    |                no beta address on a stable deployment nothing moves and
    |                no job goes to the beta queue
    | queues         the queue each channel's worker listens on. Stable's
    |                null means "leave the job's queue alone", i.e. the
    |                connection's own default (queue:work --queue=<that>)
    | never_move     paths that stay on whichever deployment opened them
    |                (staff admin pages, so staff can test on both, and the
    |                dashboard widget files SSO loads from the app)
    | never_move_also  paths ADDED to never_move. Use this, not never_move,
    |                to keep an app's own pages in place: the package's
    |                defaults (and any it adds later) still apply
    | company_model  the local company model
    | queue_map      opt-in: which queue a BETA agency's job goes to, per
    |                the queue it would have used. 'imports' => 'beta-imports'
    |                for any connection; 'redis-long' => ['imports' => ...]
    |                for one connection. A job on the connection's default
    |                queue with no entry goes to queues.beta. Empty = every
    |                beta agency's job goes to queues.beta (as before)
    | unmapped_queues  'beta' (default): a named queue with no entry goes to
    |                queues.beta. 'keep': it stays on its own queue, run by
    |                stable's worker (safe while adopting gradually)
    | guard          the auth guard whose sign-in decides who is moved;
    |                null = the default guard
    | hand_off       opt-in: a class implementing Contracts\ReleaseHandOff
    |                that may keep pages in place and answer the move itself
    |                (an app that holds work in the browser drains it on the
    |                old address first). null = the package's own answers
    | schedule_channels  the channels whose scheduler may run anything. On
    |                any other channel schedule:run / schedule:work find
    |                nothing due and the package schedules none of its own
    |                entries (schedule:list still lists). Widen only on
    |                purpose, e.g. ['stable', 'alpha'] for an app whose alpha
    |                (its own database) needs its scheduled jobs
    | channel_host_markers  backstop for a lost APP_CHANNEL: when the channel
    |                reads stable but app.url's host contains one of these,
    |                nothing scheduled runs and the mismatch is reported once
    |
    | An app's own config/sso.php may set any one of these keys alone; the
    | rest keep the package defaults (merged key by key, urls and queues
    | per channel). A never_move list the app sets replaces the default one.
    |
    */
    'release' => [
        'channel' => env('APP_CHANNEL', 'stable'),
        'urls' => [
            'stable' => env('RELEASE_STABLE_URL', env('APP_URL')),
            'beta' => env('RELEASE_BETA_URL'),
        ],
        'queues' => [
            'stable' => env('RELEASE_STABLE_QUEUE'),
            'beta' => env('RELEASE_BETA_QUEUE', 'beta'),
        ],
        'never_move' => ['admin', 'admin/*', 'widget', 'widget/*'],
        'never_move_also' => [],
        'company_model' => 'App\\Models\\Company',
        'queue_map' => [],
        'unmapped_queues' => 'beta',
        'guard' => null,
        'hand_off' => null,
        'schedule_channels' => ['stable'],
        'channel_host_markers' => ['-alpha.', '-beta.'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Health endpoint (GET /api/internal/health, CORE_APP_API_KEY)
    |--------------------------------------------------------------------------
    |
    | version        the deployed commit; Laravel Cloud sets
    |                LARAVEL_CLOUD_COMMIT_SHA. Falls back to sentry.release
    | budget_ms      the whole answer's budget; checks not started by then
    |                are reported as not run
    | check_timeout_ms / storage_timeout_ms  per check; slower = ok: false
    | storage        write, read and delete a tiny file on the default disk.
    |                Turn off when the web process cannot write to it
    | queues         queue names on the default queue connection to size
    | scheduler_heartbeat  a one-line closure scheduled every minute (only on
    |                channels allowed to schedule) that the endpoint reads
    | scheduler_overdue_seconds  heartbeat older than this = overdue
    | slow_queries   record queries slower than slow_query_ms (normalized
    |                SQL only, no values) in hourly cache slots, 24 h rolling
    | slow_query_max_statements  distinct statements kept per hourly slot;
    |                the smallest fold into an "other" total
    |
    */
    'health' => [
        'version' => env('LARAVEL_CLOUD_COMMIT_SHA'),
        'budget_ms' => 2000,
        'check_timeout_ms' => 500,
        'storage_timeout_ms' => 1000,
        'storage' => env('SSO_HEALTH_STORAGE_CHECK', true),
        'queues' => ['default'],
        'scheduler_heartbeat' => true,
        'scheduler_overdue_seconds' => 180,
        'slow_queries' => env('SSO_HEALTH_SLOW_QUERIES', true),
        'slow_query_ms' => (int) env('SSO_HEALTH_SLOW_QUERY_MS', 500),
        'slow_query_max_statements' => 200,
    ],

    /*
    |--------------------------------------------------------------------------
    | Training accounts (DEV-415)
    |--------------------------------------------------------------------------
    |
    | company_model    the local company model (companies.training_for_sso_company_id)
    | user_model       the local user model, to match email recipients to people
    | in_app_channels  notification channels that stay inside the app and are
    |                  never stopped (the bell, live screen updates). Every other
    |                  channel (mail, texts, push) is stopped for a training account.
    | cloner           the app's Training\Contracts\TrainingCloner class, or null
    |                  (then training.clone answers not_supported). Binding the
    |                  contract in AppServiceProvider works too.
    |
    */
    'training' => [
        'company_model' => 'App\\Models\\Company',
        'user_model' => 'App\\Models\\User',
        'in_app_channels' => ['database', 'broadcast'],
        'cloner' => null,
        // Apps that never show the training banner or the Switch links
        // (DEV-423): SSO draws its own, the staff-only apps have no agency users.
        'apps_without_banner' => ['sso', 'crm', 'devops'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Routes
    |--------------------------------------------------------------------------
    |
    | Customize the route paths used by the SSO client package.
    |
    */
    'routes' => [
        'redirect' => '/auth/sso/redirect',
        'callback' => '/auth/sso/callback',
        'logout' => '/auth/sso/logout',
    ],

];

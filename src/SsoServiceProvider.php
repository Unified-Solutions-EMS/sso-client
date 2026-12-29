<?php

namespace Unified\SsoClient;

use Illuminate\Auth\Events\Authenticated;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Unified\SsoClient\Contracts\AssistantGuidanceProvider;
use Unified\SsoClient\Contracts\AssistantToolProvider;
use Unified\SsoClient\Contracts\SsoUserSynchronizerContract;
use Unified\SsoClient\Mail\TwilioCommsTransport;
use Unified\SsoClient\MasterData\Agency\AgencyProjection;
use Unified\SsoClient\MasterData\Agency\StandardAgencyProjection;
use Unified\SsoClient\MasterData\Contacts\ContactProjection;
use Unified\SsoClient\MasterData\Contacts\StandardContactProjection;
use Unified\SsoClient\MasterData\Devices\DeviceProjection;
use Unified\SsoClient\MasterData\Devices\StandardDeviceProjection;
use Unified\SsoClient\MasterData\Facilities\FacilityProjection;
use Unified\SsoClient\MasterData\Facilities\StandardFacilityProjection;
use Unified\SsoClient\MasterData\Locations\LocationProjection;
use Unified\SsoClient\MasterData\Locations\TextAddressLocationProjection;
use Unified\SsoClient\MasterData\MasterDataRegistry;
use Unified\SsoClient\MasterData\Medications\MedicationProjection;
use Unified\SsoClient\MasterData\Medications\MirrorOnlyMedicationProjection;
use Unified\SsoClient\MasterData\OtherAgencies\OtherAgencyProjection;
use Unified\SsoClient\MasterData\OtherAgencies\StandardOtherAgencyProjection;
use Unified\SsoClient\MasterData\Personnel\PersonnelProjection;
use Unified\SsoClient\MasterData\Personnel\StandardPersonnelProjection;
use Unified\SsoClient\MasterData\Procedures\MirrorOnlyProcedureProjection;
use Unified\SsoClient\MasterData\Procedures\ProcedureProjection;
use Unified\SsoClient\MasterData\Rotations\RotationProjection;
use Unified\SsoClient\MasterData\Rotations\StandardRotationProjection;
use Unified\SsoClient\MasterData\StateConfigurations\StandardStateConfigurationProjection;
use Unified\SsoClient\MasterData\StateConfigurations\StateConfigurationProjection;
use Unified\SsoClient\MasterData\Units\StandardUnitProjection;
use Unified\SsoClient\MasterData\Units\UnitProjection;
use Unified\SsoClient\MasterData\Vehicles\StandardVehicleProjection;
use Unified\SsoClient\MasterData\Vehicles\VehicleProjection;
use Unified\SsoClient\Metrics\AiUsage;
use Unified\SsoClient\Metrics\Contracts\MetricContextResolver;
use Unified\SsoClient\Metrics\Metrics;
use Unified\SsoClient\Metrics\Resolvers\EloquentMetricContextResolver;
use Unified\SsoClient\Security\Listeners\RecordAuthenticationSecurityEvents;
use Unified\SsoClient\Security\SecurityEvents;
use Unified\SsoClient\Sentry\SentryContext;
use Unified\SsoClient\Sentry\TagSentryOnAuthenticated;
use Unified\SsoClient\Trial\Contracts\TrialMirrorCleanupPolicy;
use Unified\SsoClient\Trial\DefaultTrialMirrorCleanupPolicy;

class SsoServiceProvider extends ServiceProvider
{
    /**
     * mergeConfigFrom() is shallow: an app whose config/sso.php sets
     * `release` (even one key of it) replaces the package's whole block.
     * Merge it key by key instead, `urls` and `queues` per channel, so an
     * app sets only what differs. Lists (`never_move`, `never_move_also`)
     * are taken whole from the app when it sets them.
     */
    protected function mergeReleaseConfig(): void
    {
        if ($this->app->configurationIsCached()) {
            return;
        }

        $config = $this->app->make('config');
        $app = $config->get('sso.release');
        $defaults = (require __DIR__.'/../config/sso.php')['release'];

        if (! is_array($app)) {
            $config->set('sso.release', $defaults);

            return;
        }

        $merged = $defaults;

        foreach ($app as $key => $value) {
            $default = $defaults[$key] ?? null;

            $merged[$key] = is_array($value) && is_array($default) && $default !== [] && ! array_is_list($default)
                ? array_replace($default, $value)
                : $value;
        }

        $config->set('sso.release', $merged);
    }

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/sso.php', 'sso');
        $this->mergeConfigFrom(__DIR__.'/../config/metrics.php', 'metrics');
        $this->mergeConfigFrom(__DIR__.'/../config/security.php', 'security');
        $this->mergeConfigFrom(__DIR__.'/../config/security-headers.php', 'security-headers');
        $this->mergeConfigFrom(__DIR__.'/../config/twilio-comms.php', 'twilio-comms');
        $this->mergeReleaseConfig();
        $this->registerTwilioCommsMailer();

        $this->app->singleton(SsoClient::class);
        $this->app->singleton(SsoSessionState::class);

        $this->guardScheduleByReleaseChannel();

        $this->app->bindIf(SsoUserSynchronizerContract::class, SsoUserSynchronizer::class);

        // Locations mirror: Crew-Scheduling's `locations` shape unless the app
        // binds its own projection (CloudPCR's dem_locations).
        $this->app->bindIf(LocationProjection::class, TextAddressLocationProjection::class);

        // Vehicles mirror: a `vehicles` table with the contract's column names
        // unless the app binds its own projection (CloudPCR's dem_vehicles).
        $this->app->bindIf(VehicleProjection::class, StandardVehicleProjection::class);

        // Facilities mirror: a `facilities` table with the contract's column
        // names unless the app binds its own (CloudPCR's dem_facility_entries).
        $this->app->bindIf(FacilityProjection::class, StandardFacilityProjection::class);

        // Medications / procedures mirrors: the package's own flat tables;
        // the app binds a projection to carry the list into its structure
        // (CloudPCR's configuration groups) and back for the push.
        $this->app->bindIf(MedicationProjection::class, MirrorOnlyMedicationProjection::class);
        $this->app->bindIf(ProcedureProjection::class, MirrorOnlyProcedureProjection::class);

        // Personnel lands in the package's sso_personnel read model unless the
        // app binds its own projection (CloudPCR's dem_personnel, HR's
        // personnel_profiles).
        $this->app->bindIf(PersonnelProjection::class, StandardPersonnelProjection::class);

        // Agency information, contacts, devices and state configurations land
        // in the package's sso_* read models unless the app binds its own
        // projection (CloudPCR's dem_agencies, dem_contacts, dem_devices,
        // dem_configurations).
        $this->app->bindIf(AgencyProjection::class, StandardAgencyProjection::class);
        $this->app->bindIf(ContactProjection::class, StandardContactProjection::class);
        $this->app->bindIf(DeviceProjection::class, StandardDeviceProjection::class);
        $this->app->bindIf(StateConfigurationProjection::class, StandardStateConfigurationProjection::class);

        // Units land in the package's sso_units + sso_unit_seats read model
        // unless the app binds its own projection (CAD's units, Crew's
        // resources, Fire's NERIS station units).
        $this->app->bindIf(UnitProjection::class, StandardUnitProjection::class);

        // Rotations land in the package's sso_rotations read model (with its
        // blocks and assignments). Crew Scheduling extends the projection to
        // push its template rotations up.
        $this->app->bindIf(RotationProjection::class, StandardRotationProjection::class);

        // Other agencies (the agencies an agency's crews work with) land in
        // the package's sso_other_agencies read model unless the app binds
        // its own projection.
        $this->app->bindIf(OtherAgencyProjection::class, StandardOtherAgencyProjection::class);

        // Trial purge: what happens to a mirrored sample row SSO deleted.
        // Apps bind their own policy to veto deletes the database cannot see.
        $this->app->bindIf(TrialMirrorCleanupPolicy::class, DefaultTrialMirrorCleanupPolicy::class);

        // Metrics — apps can override by binding their own
        // MetricContextResolver implementation in AppServiceProvider.
        $this->app->bindIf(MetricContextResolver::class, function (): MetricContextResolver {
            return new EloquentMetricContextResolver(
                companyModel: (string) config('metrics.company_model'),
                userModel: (string) config('metrics.user_model'),
                companySsoIdColumn: (string) config('metrics.company_sso_id_column', 'sso_company_id'),
                userSsoIdColumn: (string) config('metrics.user_sso_id_column', 'sso_id'),
            );
        });

        $this->app->singleton(Metrics::class);
        $this->app->singleton(AiUsage::class);
        $this->app->singleton(SecurityEvents::class);

        // Training accounts (DEV-415): one gate for every message, holding
        // the agency pinned by a running job or command.
        $this->app->singleton(Training\TrainingMessages::class);
        $this->app->scoped(SentryContext::class);

        // Assistant tools: the app binds the contract itself or names the
        // class in config; with neither the catalog route answers empty.
        if (is_string($toolProvider = config('sso.assistant.tool_provider')) && $toolProvider !== '') {
            $this->app->bindIf(AssistantToolProvider::class, $toolProvider);
        }

        if (is_string($guidanceProvider = config('sso.assistant.guidance_provider')) && $guidanceProvider !== '') {
            $this->app->bindIf(AssistantGuidanceProvider::class, $guidanceProvider);
        }
    }

    /**
     * Only the release channels in `sso.release.schedule_channels` (default
     * stable) run scheduled work, whatever the app's routes/console.php
     * says (Release\ScheduleGuard). The extender runs when the kernel first
     * builds the schedule, before anything is added to it. A schedule that
     * was already resolved is left alone (swapping it would split the
     * entries between two instances) and the miss is logged once.
     */
    protected function guardScheduleByReleaseChannel(): void
    {
        if ($this->app->resolved(Schedule::class)) {
            Release\ScheduleGuard::reportInstallFailure(new \LogicException('The schedule was resolved before the package registered.'));

            return;
        }

        $this->app->extend(Schedule::class, fn (Schedule $schedule): Schedule => Release\ScheduleGuard::guard($schedule));
    }

    /**
     * MAIL_MAILER=twilio-comms needs a `mail.mailers.twilio-comms` entry; add
     * one for apps whose config/mail.php has none. An app that defines its own
     * keeps it.
     */
    private function registerTwilioCommsMailer(): void
    {
        $config = $this->app->make('config');

        if (! is_array($config->get('mail.mailers.twilio-comms'))) {
            $config->set('mail.mailers.twilio-comms', ['transport' => 'twilio-comms']);
        }
    }

    public function boot(): void
    {
        $this->callAfterResolving('mail.manager', function (MailManager $mail): void {
            $mail->extend('twilio-comms', fn (array $config): TwilioCommsTransport => TwilioCommsTransport::fromConfig($config));
        });

        if ($this->app->runningInConsole()) {
            $this->commands([
                Console\PurgeFakeUsersCommand::class,
                Console\ReleaseChannelCommand::class,
                Console\CheckMigrationsCommand::class,
                MasterData\Console\ResyncMasterDataCommand::class,
                MasterData\Console\PushMasterDataCommand::class,
            ]);
        }

        $this->publishes([
            __DIR__.'/../config/sso.php' => config_path('sso.php'),
        ], 'sso-config');

        $this->publishes([
            __DIR__.'/../config/metrics.php' => config_path('metrics.php'),
        ], 'metrics-config');

        $this->publishes([
            __DIR__.'/../config/security-headers.php' => config_path('security-headers.php'),
        ], 'security-headers-config');

        $this->forceHttpsUrls();

        $this->publishes([
            __DIR__.'/../config/security.php' => config_path('security.php'),
        ], 'security-config');

        // Master-data mirror migrations are opt-in per app and per entity, so
        // they are published rather than loaded, one tag each.
        $this->publishesMigrations([
            __DIR__.'/../database/master-data/2026_10_06_000000_add_sso_mirror_columns_to_qualifications_table.php' => database_path('migrations/2026_10_06_000000_add_sso_mirror_columns_to_qualifications_table.php'),
        ], 'sso-master-data');

        $this->publishesMigrations([
            __DIR__.'/../database/master-data/2026_10_09_000000_create_or_extend_divisions_mirror.php' => database_path('migrations/2026_10_09_000000_create_or_extend_divisions_mirror.php'),
        ], 'sso-master-data-divisions');

        $this->publishesMigrations([
            __DIR__.'/../database/master-data/2026_10_09_100000_create_or_extend_locations_mirror.php' => database_path('migrations/2026_10_09_100000_create_or_extend_locations_mirror.php'),
        ], 'sso-master-data-locations');

        $this->publishesMigrations([
            __DIR__.'/../database/master-data/2026_10_11_000000_create_or_extend_vehicles_mirror.php' => database_path('migrations/2026_10_11_000000_create_or_extend_vehicles_mirror.php'),
            __DIR__.'/../database/master-data/2026_10_13_200000_add_sso_removed_at_to_mirror_child_tables.php' => database_path('migrations/2026_10_13_200000_add_sso_removed_at_to_mirror_child_tables.php'),
            __DIR__.'/../database/master-data/2026_12_19_100000_add_sso_vehicle_uuid_to_vehicles_mirror.php' => database_path('migrations/2026_12_19_100000_add_sso_vehicle_uuid_to_vehicles_mirror.php'),
        ], 'sso-master-data-vehicles');

        $this->publishesMigrations([
            __DIR__.'/../database/master-data/2026_10_11_100000_create_or_extend_facilities_mirror.php' => database_path('migrations/2026_10_11_100000_create_or_extend_facilities_mirror.php'),
            __DIR__.'/../database/master-data/2026_12_27_110000_add_sso_display_name_to_facilities_mirror.php' => database_path('migrations/2026_12_27_110000_add_sso_display_name_to_facilities_mirror.php'),
        ], 'sso-master-data-facilities');

        $this->publishesMigrations([
            __DIR__.'/../database/master-data/2026_10_11_110000_create_medications_mirror.php' => database_path('migrations/2026_10_11_110000_create_medications_mirror.php'),
            __DIR__.'/../database/master-data/2026_12_27_110100_add_states_to_code_list_mirrors.php' => database_path('migrations/2026_12_27_110100_add_states_to_code_list_mirrors.php'),
        ], 'sso-master-data-medications');

        $this->publishesMigrations([
            __DIR__.'/../database/master-data/2026_10_11_120000_create_procedures_mirror.php' => database_path('migrations/2026_10_11_120000_create_procedures_mirror.php'),
            __DIR__.'/../database/master-data/2026_12_27_110100_add_states_to_code_list_mirrors.php' => database_path('migrations/2026_12_27_110100_add_states_to_code_list_mirrors.php'),
        ], 'sso-master-data-procedures');

        $this->publishesMigrations([
            __DIR__.'/../database/master-data/2026_10_13_000000_create_or_extend_personnel_mirror.php' => database_path('migrations/2026_10_13_000000_create_or_extend_personnel_mirror.php'),
            __DIR__.'/../database/master-data/2026_10_13_200000_add_sso_removed_at_to_mirror_child_tables.php' => database_path('migrations/2026_10_13_200000_add_sso_removed_at_to_mirror_child_tables.php'),
        ], 'sso-master-data-personnel');

        foreach ([
            // Columns added to a mirror apps already have, on their own.
            'facility-display-name' => '2026_12_27_110000_add_sso_display_name_to_facilities_mirror.php',
            'code-list-states' => '2026_12_27_110100_add_states_to_code_list_mirrors.php',
            'agency' => '2026_10_14_100000_create_or_extend_agency_mirror.php',
            'agency-states' => '2026_12_27_100000_create_agency_states_mirror.php',
            'contacts' => '2026_10_14_100100_create_or_extend_contacts_mirror.php',
            'devices' => '2026_10_14_100200_create_or_extend_devices_mirror.php',
            'state-configurations' => '2026_10_14_100300_create_or_extend_state_configurations_mirror.php',
            'units' => '2026_10_16_100000_create_or_extend_units_mirror.php',
            'rotations' => [
                '2026_10_17_100000_create_or_extend_rotations_mirror.php',
                '2026_10_27_100000_add_color_and_calendar_to_rotations_mirror.php',
                '2026_12_07_100000_allow_rotation_blocks_without_times.php',
            ],
            'other-agencies' => '2026_11_10_100000_create_or_extend_other_agencies_mirror.php',
        ] as $tag => $files) {
            $this->publishesMigrations(collect((array) $files)->mapWithKeys(fn (string $file): array => [
                __DIR__.'/../database/master-data/'.$file => database_path('migrations/'.$file),
            ])->all(), 'sso-master-data-'.$tag);
        }

        // Auto-record failed logins / lockouts / password resets as
        // security events in every consuming app.
        if (config('security.listen_auth_events', true)) {
            Event::subscribe(RecordAuthenticationSecurityEvents::class);
        }

        $this->registerSentryContext();

        // Training accounts never text, email or notify people; sign-in and
        // security codes excepted (Contracts\SecurityMessage).
        Training\TrainingMessageHooks::register($this->app->make('events'));

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $this->scheduleMasterDataResync($schedule);
            $this->scheduleHealthHeartbeat($schedule);
        });

        $this->recordSlowQueries();

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        $this->loadViewsFrom(__DIR__.'/../resources/views', 'sso');

        $this->publishes([
            __DIR__.'/../resources/views' => resource_path('views/vendor/sso'),
        ], 'sso-views');

        $this->loadRoutesFrom(__DIR__.'/../routes/sso.php');
        $this->loadRoutesFrom(__DIR__.'/../routes/settings.php');
        $this->loadRoutesFrom(__DIR__.'/../routes/assistant.php');

        $this->loadViewComponentsAs('unified', [
            Assistant\View\Components\Assistant::class,
            Training\View\Components\TrainingBanner::class,
            Training\View\Components\TrainingSwitchLinks::class,
        ]);

        $router = $this->app->make('router');
        $router->aliasMiddleware('sso.session', Middleware\EnsureSsoSessionIsFresh::class);
        $router->aliasMiddleware('sso.api', Middleware\SsoApiAuthenticate::class);
        $router->aliasMiddleware('sso.session-actions', Middleware\EnforceSsoSessionActions::class);
        $router->aliasMiddleware('sso.purge-legacy-cookies', Middleware\PurgeLegacyApexCookies::class);
        $router->aliasMiddleware('metrics.session', Metrics\Middleware\TrackSessionMetric::class);
        $router->aliasMiddleware('sso.security-headers', Middleware\SecurityHeaders::class);
        $router->aliasMiddleware('sso.release-channel', Middleware\RouteToReleaseChannel::class);
        $router->aliasMiddleware('sso.sentry-context', Middleware\TagSentryContext::class);

        // Auto-register the session-actions middleware in the `web` group
        // so every authenticated route in every consuming app picks up
        // pending impersonation / logout actions on the next request
        // without each app having to wire it manually.
        //
        // Same treatment for the legacy cookie scrub: the parent-domain
        // cookies the old ASP.NET app left behind are sent to every app on
        // the platform, so every app has to be the one that clears them.
        //
        // The release-channel middleware goes after the session actions, so
        // an impersonation's company change is in the session before it
        // reads the selected agency. It does nothing until SSO sends a
        // launch parameter or the app configures a beta deployment.
        //
        // The Sentry tagger also goes after the session actions, for the same
        // reason; it does nothing in an app without Sentry.
        $kernel = $this->app->make(HttpKernel::class);
        if (method_exists($kernel, 'appendMiddlewareToGroup')) {
            $kernel->appendMiddlewareToGroup('web', Middleware\EnforceSsoSessionActions::class);
            $kernel->appendMiddlewareToGroup('web', Middleware\TagSentryContext::class);
            $kernel->appendMiddlewareToGroup('web', Middleware\PurgeLegacyApexCookies::class);
            $kernel->appendMiddlewareToGroup('web', Middleware\RouteToReleaseChannel::class);
        }
    }

    /**
     * Sentry events carry the SSO user id, the agency's SSO id, the app slug
     * and the release channel (see SentryContext). App and channel are set
     * once everything has booted, so sentry-laravel's hub exists and every
     * job and command carries them; the person and agency are set per request
     * by the web-group middleware and, for stacks that skip the group
     * (Filament panels) or sign someone in later, on Authenticated.
     */
    protected function registerSentryContext(): void
    {
        if (! SentryContext::available()) {
            return;
        }

        $this->app->booted(function (): void {
            $this->app->make(SentryContext::class)->applyGlobal();
        });

        Event::listen(Authenticated::class, TagSentryOnAuthenticated::class);
    }

    /**
     * Generated URLs use https in production (UNI-1778). Laravel Cloud
     * terminates TLS in front of the app; request-time URLs already come out
     * https there, but anything built without a trusted forwarded scheme (a
     * misconfigured proxy list, a queued mail) would not. Null means
     * APP_ENV=production; an environment serving real users under another
     * APP_ENV sets SECURITY_FORCE_HTTPS=true.
     */
    protected function forceHttpsUrls(): void
    {
        $force = config('security-headers.force_https');

        $enabled = $force === null || $force === ''
            ? $this->app->isProduction()
            : filter_var($force, FILTER_VALIDATE_BOOLEAN);

        if ($enabled) {
            URL::forceScheme('https');
        }
    }

    /**
     * The health endpoint's scheduler check reads this heartbeat. Only on
     * channels allowed to schedule; elsewhere the endpoint answers
     * `expected: false`.
     */
    protected function scheduleHealthHeartbeat(Schedule $schedule): void
    {
        if (! config('sso.health.scheduler_heartbeat', true) || ! Release\ScheduleGuard::allowsSchedule()) {
            return;
        }

        $schedule->call(fn () => Health\SchedulerHeartbeat::beat())
            ->everyMinute()
            ->name(Health\SchedulerHeartbeat::EVENT_NAME);
    }

    /**
     * Exact slow-query totals for the health endpoint. One comparison per
     * query below the threshold; never throws.
     */
    protected function recordSlowQueries(): void
    {
        try {
            $recorder = Health\SlowQueryRecorder::register($this->app->make('events'));

            if ($recorder !== null) {
                $this->app->instance(Health\SlowQueryRecorder::class, $recorder);
            }
        } catch (\Throwable) {
        }
    }

    /**
     * Nightly healer per enabled master-data entity. Webhooks dropped because
     * the user or company did not exist locally yet are otherwise only healed
     * by that user's next login, and scheduled crew may never log in.
     */
    protected function scheduleMasterDataResync(Schedule $schedule): void
    {
        if (! config('sso.master_data.schedule_resync', true) || ! Release\ScheduleGuard::allowsSchedule()) {
            return;
        }

        $registry = $this->app->make(MasterDataRegistry::class);

        foreach ($registry->entities() as $entity) {
            if ($registry->enabled($entity)) {
                $schedule->command('sso:resync-master-data', [$entity])
                    ->dailyAt('03:15')
                    ->withoutOverlapping();
            }
        }
    }
}

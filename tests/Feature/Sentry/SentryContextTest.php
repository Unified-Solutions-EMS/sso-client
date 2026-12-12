<?php

declare(strict_types=1);

namespace Unified\SsoClient\Tests\Feature\Sentry;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Sentry\Event;
use Sentry\SentrySdk;
use Sentry\State\Hub;
use Sentry\State\Scope;
use Unified\SsoClient\Assistant\AssistantActor;
use Unified\SsoClient\Assistant\AssistantActorResolver;
use Unified\SsoClient\Metrics\Contracts\MetricContextResolver;
use Unified\SsoClient\Tests\Feature\Assistant\AssistantTestCase;
use Unified\SsoClient\Tests\Stubs\Models\Company;
use Unified\SsoClient\Tests\Stubs\Models\User;

use function Orchestra\Testbench\default_skeleton_path;

class SentryContextTest extends AssistantTestCase
{
    private ?string $scriptBefore = null;

    protected function setUp(): void
    {
        if (! class_exists(SentrySdk::class)) {
            $this->markTestSkipped('sentry/sentry is not installed.');
        }

        // A fresh hub before the app boots: the package sets app and channel
        // on it from a booted callback.
        SentrySdk::setCurrentHub(new Hub(null, new Scope));

        $this->scriptBefore = $_SERVER['SCRIPT_FILENAME'] ?? null;
        $_SERVER['SCRIPT_FILENAME'] = default_skeleton_path('artisan');

        parent::setUp();
    }

    protected function tearDown(): void
    {
        $_SERVER['SCRIPT_FILENAME'] = $this->scriptBefore;

        parent::tearDown();
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('sso.release.channel', 'beta');
    }

    protected function defineRoutes($router): void
    {
        Route::middleware('web')->get('/sentry-probe', fn () => 'ok');
        Route::middleware('web')->get('/sentry-sign-in', function () {
            session(['selected_company_id' => Company::query()->value('id')]);
            Auth::login(User::query()->firstOrFail());

            return 'ok';
        });
    }

    public function test_app_and_channel_are_set_at_boot_for_jobs_and_commands(): void
    {
        $event = $this->capturedEvent();

        $this->assertSame('crew-scheduling', $event->getTags()['app_slug'] ?? null);
        $this->assertSame('beta', $event->getTags()['channel'] ?? null);
        $this->assertArrayNotHasKey('sso_user_id', $event->getTags());
        $this->assertArrayNotHasKey('sso_company_id', $event->getTags());
        $this->assertNull($event->getUser());
    }

    public function test_signed_in_request_with_a_selected_company_is_tagged_with_sso_ids(): void
    {
        [$user, $company] = $this->seedMember(ssoUserId: 7, ssoCompanyId: 42);

        $this->actingAs($user)
            ->withSession(['selected_company_id' => $company->id])
            ->get('/sentry-probe')
            ->assertOk();

        $event = $this->capturedEvent();

        $this->assertSame([
            'app_slug' => 'crew-scheduling',
            'channel' => 'beta',
            'sso_user_id' => '7',
            'sso_company_id' => '42',
            'impersonating' => 'false',
        ], $this->sorted($event->getTags()));
        $this->assertSame('7', $event->getUser()?->getId());
    }

    public function test_the_scope_carries_ids_only_never_email_name_or_ip(): void
    {
        [$user, $company] = $this->seedMember();

        $this->actingAs($user)
            ->withSession(['selected_company_id' => $company->id])
            ->get('/sentry-probe')
            ->assertOk();

        $sentryUser = $this->capturedEvent()->getUser();

        $this->assertNotNull($sentryUser);
        $this->assertNull($sentryUser->getEmail());
        $this->assertNull($sentryUser->getUsername());
        $this->assertNull($sentryUser->getIpAddress());
        $this->assertSame([], $sentryUser->getMetadata());
    }

    public function test_impersonation_is_tagged(): void
    {
        [$user, $company] = $this->seedMember();

        $this->actingAs($user)
            ->withSession(['selected_company_id' => $company->id, 'impersonator_id' => 99])
            ->get('/sentry-probe')
            ->assertOk();

        $this->assertSame('true', $this->capturedEvent()->getTags()['impersonating'] ?? null);
    }

    public function test_signed_in_without_a_selected_company_has_no_company_tag(): void
    {
        [$user] = $this->seedMember(ssoUserId: 7);

        $this->actingAs($user)->get('/sentry-probe')->assertOk();

        $tags = $this->capturedEvent()->getTags();

        $this->assertSame('7', $tags['sso_user_id'] ?? null);
        $this->assertArrayNotHasKey('sso_company_id', $tags);
    }

    public function test_guest_request_gets_only_the_global_tags_and_clears_a_previous_person(): void
    {
        SentrySdk::getCurrentHub()->configureScope(function (Scope $scope): void {
            $scope->setUser(['id' => '5']);
            $scope->setTag('sso_user_id', '5');
            $scope->setTag('sso_company_id', '9');
            $scope->setTag('impersonating', 'false');
        });

        $this->get('/sentry-probe')->assertOk();

        $event = $this->capturedEvent();

        $this->assertSame(['app_slug' => 'crew-scheduling', 'channel' => 'beta'], $this->sorted($event->getTags()));
        $this->assertNull($event->getUser());
    }

    public function test_a_failing_lookup_never_breaks_the_request(): void
    {
        [$user, $company] = $this->seedMember();
        $this->app->instance(MetricContextResolver::class, new class implements MetricContextResolver
        {
            public function ssoCompanyId(?int $localCompanyId): ?int
            {
                throw new RuntimeException('database is down');
            }

            public function ssoUserId(?int $localUserId): ?int
            {
                throw new RuntimeException('database is down');
            }
        });

        $this->actingAs($user)
            ->withSession(['selected_company_id' => $company->id])
            ->get('/sentry-probe')
            ->assertOk();
    }

    public function test_assistant_tool_path_tags_the_ids_sso_named(): void
    {
        [$user, $company] = $this->seedMember(ssoUserId: 7, ssoCompanyId: 42);

        $this->app->make(AssistantActorResolver::class)
            ->prepare(new AssistantActor(7, 42, $user, $company, impersonating: true), null);

        $tags = $this->capturedEvent()->getTags();

        $this->assertSame('7', $tags['sso_user_id'] ?? null);
        $this->assertSame('42', $tags['sso_company_id'] ?? null);
        $this->assertSame('true', $tags['impersonating'] ?? null);
        $this->assertSame('7', $this->capturedEvent()->getUser()?->getId());
        $this->assertTrue(Auth::user()?->is($user));
    }

    public function test_a_later_sign_in_on_the_request_is_tagged(): void
    {
        $this->seedMember(ssoUserId: 7, ssoCompanyId: 42);

        $this->get('/sentry-sign-in')->assertOk();

        $tags = $this->capturedEvent()->getTags();

        $this->assertSame('7', $tags['sso_user_id'] ?? null);
        $this->assertSame('42', $tags['sso_company_id'] ?? null);
    }

    private function capturedEvent(): Event
    {
        $captured = null;
        SentrySdk::getCurrentHub()->configureScope(function (Scope $scope) use (&$captured): void {
            $captured = $scope->applyToEvent(Event::createEvent());
        });

        $this->assertInstanceOf(Event::class, $captured);

        return $captured;
    }

    /**
     * @param  array<string, string>  $tags
     * @return array<string, string>
     */
    private function sorted(array $tags): array
    {
        $order = ['app_slug', 'channel', 'sso_user_id', 'sso_company_id', 'impersonating'];

        return array_filter(array_merge(array_fill_keys($order, null), $tags), fn ($value): bool => $value !== null);
    }
}

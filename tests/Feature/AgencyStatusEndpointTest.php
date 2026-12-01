<?php

namespace Unified\SsoClient\Tests\Feature;

use Unified\SsoClient\Contracts\AgencyStatusProvider;
use Unified\SsoClient\Http\AgencyStatus\AgencyStatusHealth;
use Unified\SsoClient\Http\AgencyStatus\AgencyStatusResponse;
use Unified\SsoClient\Tests\TestCase;

class AgencyStatusEndpointTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.core_api_key', 'core-key');
        $app['config']->set('sso.app_slug', 'cad');
    }

    public function test_the_route_requires_the_core_api_key(): void
    {
        $this->getJson('/api/internal/agency-status/10')->assertUnauthorized();
    }

    public function test_an_app_with_no_provider_bound_answers_status_unknown_instead_of_crashing(): void
    {
        $this->withToken('core-key')->getJson('/api/internal/agency-status/10')
            ->assertStatus(501)
            ->assertJsonPath('app_slug', 'cad')
            ->assertJsonPath('is_active', false)
            ->assertJsonPath('health.status', 'unknown')
            ->assertJsonPath('depends_on', [])
            ->assertJsonPath('extension', []);
    }

    public function test_a_bound_provider_answers_with_its_response(): void
    {
        $this->app->instance(AgencyStatusProvider::class, new class implements AgencyStatusProvider
        {
            public function appSlug(): string
            {
                return 'cad';
            }

            public function build(string $ssoCompanyId): AgencyStatusResponse
            {
                return AgencyStatusResponse::active('cad', '2026-11-30T12:00:00Z', 4, '1.0.0', AgencyStatusHealth::ok(), ['cloudpcr']);
            }
        });

        $this->withToken('core-key')->getJson('/api/internal/agency-status/10')
            ->assertOk()
            ->assertJsonPath('is_active', true)
            ->assertJsonPath('active_user_count', 4)
            ->assertJsonPath('health.status', 'ok')
            ->assertJsonPath('depends_on', ['cloudpcr']);
    }

    public function test_a_provider_that_throws_answers_500_with_health_down(): void
    {
        $this->app->instance(AgencyStatusProvider::class, new class implements AgencyStatusProvider
        {
            public function appSlug(): string
            {
                return 'cad';
            }

            public function build(string $ssoCompanyId): AgencyStatusResponse
            {
                throw new \RuntimeException('boom');
            }
        });

        $this->withToken('core-key')->getJson('/api/internal/agency-status/10')
            ->assertStatus(500)
            ->assertJsonPath('health.status', 'down');
    }
}

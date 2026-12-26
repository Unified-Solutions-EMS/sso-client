<?php

declare(strict_types=1);

namespace Unified\SsoClient\Tests\Feature;

use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Unified\SsoClient\Middleware\EnforceSsoSessionActions;
use Unified\SsoClient\Models\SsoSessionAction;
use Unified\SsoClient\Tests\Feature\MasterData\MasterDataTestCase;
use Unified\SsoClient\Tests\Stubs\Models\Company;
use Unified\SsoClient\Tests\Stubs\Models\Role;
use Unified\SsoClient\Tests\Stubs\Models\User;

class SessionActionsTest extends MasterDataTestCase
{
    protected bool $runMirrorMigration = false;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        if (! class_exists('App\\Models\\User')) {
            class_alias(User::class, 'App\\Models\\User');
            class_alias(Company::class, 'App\\Models\\Company');
            class_alias(Role::class, 'App\\Models\\Role');
        }
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        $app['config']->set('sso.base_url', 'https://sso.test');
        $app['config']->set('sso.server_url', null);
    }

    protected function defineRoutes($router): void
    {
        Route::middleware([EncryptCookies::class, StartSession::class, EnforceSsoSessionActions::class])->match(['GET', 'POST'], '/probe', fn () => 'ok');
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();
        $this->loadMigrationsFrom(dirname(__DIR__, 2).'/database/migrations');
    }

    private function probeUser(): User
    {
        return User::query()->create(['sso_id' => '501', 'email' => 'p@example.test']);
    }

    public function test_a_live_sign_out_instruction_ends_the_session_and_goes_back_through_the_sso_redirect(): void
    {
        $user = $this->probeUser();
        SsoSessionAction::create(['user_id' => $user->id, 'action' => SsoSessionAction::ACTION_FORCE_LOGOUT, 'payload' => ['reason' => 'sso_logout'], 'expires_at' => now()->addMinutes(10)]);

        $response = $this->actingAs($user)->get('/probe');

        $response->assertRedirect('/auth/sso/redirect?intended='.urlencode(url('/probe')));
        $this->assertStringNotContainsString('/auth/logout', (string) $response->headers->get('Location'));

        $this->assertGuest();
        $this->assertSame(0, SsoSessionAction::query()->count());
    }

    public function test_an_expired_instruction_is_dropped_without_signing_out(): void
    {
        $user = $this->probeUser();
        SsoSessionAction::create(['user_id' => $user->id, 'action' => SsoSessionAction::ACTION_FORCE_LOGOUT, 'payload' => ['reason' => 'sso_logout'], 'expires_at' => now()->subMinute()]);

        $this->actingAs($user)->get('/probe')->assertOk();

        $this->assertAuthenticatedAs($user);
        $this->assertSame(0, SsoSessionAction::query()->count());
    }

    public function test_a_sign_out_issued_before_this_sign_in_is_not_for_this_session(): void
    {
        $user = $this->probeUser();
        SsoSessionAction::create([
            'user_id' => $user->id,
            'action' => SsoSessionAction::ACTION_FORCE_LOGOUT,
            'payload' => ['reason' => 'sso_logout', 'issued_at' => now()->subMinutes(2)->toIso8601String()],
            'expires_at' => now()->addMinutes(10),
        ]);

        $this->actingAs($user)
            ->withSession([EnforceSsoSessionActions::SESSION_SIGNED_IN_AT => now()->subMinute()->getTimestamp()])
            ->get('/probe')
            ->assertOk();

        $this->assertAuthenticatedAs($user);
        $this->assertSame(1, SsoSessionAction::query()->count(), 'A dated sign-out stays for the person\'s other sessions.');
    }

    public function test_one_dated_sign_out_ends_every_session_signed_in_before_it(): void
    {
        $user = $this->probeUser();
        SsoSessionAction::create([
            'user_id' => $user->id,
            'action' => SsoSessionAction::ACTION_FORCE_LOGOUT,
            'payload' => ['reason' => 'sso_logout', 'issued_at' => now()->toIso8601String()],
            'expires_at' => now()->addHours(8),
        ]);

        foreach ([now()->subMinutes(30), now()->subHours(3)] as $signedInAt) {
            $this->flushSession();

            $this->actingAs($user)
                ->withSession([EnforceSsoSessionActions::SESSION_SIGNED_IN_AT => $signedInAt->getTimestamp()])
                ->get('/probe')
                ->assertRedirect('/auth/sso/redirect?intended='.urlencode(url('/probe')));

            $this->assertGuest();
        }

        $this->flushSession();

        $this->actingAs($user)
            ->withSession([EnforceSsoSessionActions::SESSION_SIGNED_IN_AT => now()->addMinute()->getTimestamp()])
            ->get('/probe')
            ->assertOk();

        $this->assertAuthenticatedAs($user);
        $this->assertSame(1, SsoSessionAction::query()->count());
    }

    public function test_a_dated_sign_out_ends_a_session_with_no_sign_in_time_and_is_kept(): void
    {
        $user = $this->probeUser();
        SsoSessionAction::create([
            'user_id' => $user->id,
            'action' => SsoSessionAction::ACTION_FORCE_LOGOUT,
            'payload' => ['reason' => 'sso_logout', 'issued_at' => now()->subMinute()->toIso8601String()],
            'expires_at' => now()->addHours(8),
        ]);

        $this->actingAs($user)->get('/probe')->assertRedirect('/auth/sso/redirect?intended='.urlencode(url('/probe')));

        $this->assertGuest();
        $this->assertSame(1, SsoSessionAction::query()->count());
    }

    public function test_a_sign_out_issued_after_this_sign_in_still_applies(): void
    {
        $user = $this->probeUser();
        SsoSessionAction::create([
            'user_id' => $user->id,
            'action' => SsoSessionAction::ACTION_FORCE_LOGOUT,
            'payload' => ['reason' => 'sso_logout', 'issued_at' => now()->toIso8601String()],
            'expires_at' => now()->addMinutes(10),
        ]);

        $this->actingAs($user)
            ->withSession([EnforceSsoSessionActions::SESSION_SIGNED_IN_AT => now()->subMinutes(5)->getTimestamp()])
            ->get('/probe')
            ->assertRedirect('/auth/sso/redirect?intended='.urlencode(url('/probe')));

        $this->assertGuest();
    }

    public function test_a_sign_out_instruction_answers_json_requests_with_401_and_never_names_sso_logout(): void
    {
        $user = $this->probeUser();
        SsoSessionAction::create(['user_id' => $user->id, 'action' => SsoSessionAction::ACTION_FORCE_LOGOUT, 'payload' => ['reason' => 'sso_logout'], 'expires_at' => now()->addMinutes(10)]);

        $this->actingAs($user)->getJson('/probe')->assertStatus(401)->assertHeaderMissing('Location');

        $this->assertGuest();
    }

    public function test_a_sign_out_instruction_on_a_form_post_goes_back_through_the_sso_redirect_to_the_home_page(): void
    {
        $user = $this->probeUser();
        SsoSessionAction::create(['user_id' => $user->id, 'action' => SsoSessionAction::ACTION_FORCE_LOGOUT, 'payload' => ['reason' => 'impersonation_ended'], 'expires_at' => now()->addHours(8)]);

        $this->actingAs($user)->post('/probe')->assertRedirect('/auth/sso/redirect?intended='.urlencode(url('/')));

        $this->assertGuest();
    }
}

<?php

namespace Unified\SsoClient\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Unified\SsoClient\Contracts\SsoUserSynchronizerContract;
use Unified\SsoClient\SsoClient;
use Unified\SsoClient\SsoSessionState;
use Unified\SsoClient\Tests\TestCase;

/**
 * SSO names the staff member behind an impersonated sign-in; the callback
 * keeps it in the session so staff tools and impersonation rules work while
 * staff look through the person's eyes, and clears it on a sign-in that is
 * not an impersonation (DEV-112).
 */
class SsoCallbackImpersonatorTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
        $app['config']->set('auth.providers.users.model', ImpersonatorTestUser::class);
    }

    protected function defineRoutes($router): void
    {
        $router->get('/login', fn () => 'login')->name('login');
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        Schema::table('users', function (Blueprint $table) {
            $table->rememberToken();
        });

        Schema::create('sso_session_actions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('action', 32);
            $table->json('payload')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
    }

    public function test_an_impersonated_sign_in_records_the_staff_member(): void
    {
        $this->signIn(['id' => 7, 'staffRoles' => ['global-admin']]);

        $state = app(SsoSessionState::class);
        $this->assertSame(7, session('impersonator_id'));
        $this->assertTrue($state->isImpersonating());
        $this->assertSame(['global-admin'], $state->impersonatorStaffRoles());
        $this->assertTrue($state->impersonatorIsStaff());
    }

    public function test_an_impersonator_without_a_staff_role_is_not_staff(): void
    {
        $this->signIn(['id' => 7, 'staffRoles' => []]);

        $state = app(SsoSessionState::class);
        $this->assertTrue($state->isImpersonating());
        $this->assertFalse($state->impersonatorIsStaff());
    }

    public function test_an_ordinary_sign_in_clears_an_earlier_impersonation(): void
    {
        $this->signIn(null, [
            SsoSessionState::KEY_IMPERSONATOR_ID => 7,
            SsoSessionState::KEY_IMPERSONATOR_STAFF_ROLES => ['global-admin'],
        ]);

        $state = app(SsoSessionState::class);
        $this->assertFalse(session()->has('impersonator_id'));
        $this->assertFalse($state->impersonatorIsStaff());
    }

    public function test_an_older_sso_without_the_key_signs_in_as_before(): void
    {
        $this->signIn('absent');

        $this->assertFalse(app(SsoSessionState::class)->isImpersonating());
        $this->assertAuthenticated();
    }

    /**
     * @param  array<string, mixed>|null|'absent'  $impersonator
     * @param  array<string, mixed>  $session
     */
    private function signIn(array|string|null $impersonator, array $session = []): void
    {
        $user = ImpersonatorTestUser::create(['name' => 'Crew Admin', 'email' => 'admin@acme.test', 'sso_id' => '200']);

        $payload = ['user' => ['id' => 200, 'email' => 'admin@acme.test']];
        if ($impersonator !== 'absent') {
            $payload['impersonator'] = $impersonator;
        }

        $client = Mockery::mock(SsoClient::class);
        $client->shouldReceive('exchangeCode')->andReturn(['access_token' => 'a', 'refresh_token' => 'r', 'expires_in' => 3600]);
        $client->shouldReceive('fetchUser')->andReturn($payload);
        $this->app->instance(SsoClient::class, $client);

        $this->app->bind(SsoUserSynchronizerContract::class, fn () => new class($user) implements SsoUserSynchronizerContract
        {
            public function __construct(private ImpersonatorTestUser $user) {}

            public function synchronize(array $payload): array
            {
                return [$this->user, null];
            }
        });

        $request = $session === [] ? $this : $this->actingAs($user);

        $request->withSession([
            SsoSessionState::KEY_OAUTH_STATE => 'state-abc',
            SsoSessionState::KEY_CODE_VERIFIER => 'verifier-xyz',
            SsoSessionState::KEY_INTENDED_URL => 'http://localhost/epcr',
            ...$session,
        ])->get('/auth/sso/callback?state=state-abc&code=auth-code')->assertRedirect('http://localhost/epcr');
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}

class ImpersonatorTestUser extends Authenticatable
{
    protected $table = 'users';

    protected $guarded = [];

    public $timestamps = true;
}

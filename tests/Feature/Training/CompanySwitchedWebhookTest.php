<?php

declare(strict_types=1);

namespace Unified\SsoClient\Tests\Feature\Training;

use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Unified\SsoClient\Middleware\EnforceSsoSessionActions;
use Unified\SsoClient\Models\SsoSessionAction;
use Unified\SsoClient\Tests\Stubs\Models\SwitchingUser;

/**
 * DEV-423: SSO's `user.company_switched` moves the person's other sessions in
 * this app (another browser, a phone) from the account they left to the one
 * they switched to, on their next page, the way a role change reaches every
 * open session.
 */
class CompanySwitchedWebhookTest extends TrainingTestCase
{
    private int $main;

    private int $training;

    private SwitchingUser $user;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('auth.providers.users.model', SwitchingUser::class);
    }

    protected function defineRoutes($router): void
    {
        $router->middleware([EncryptCookies::class, StartSession::class, EnforceSsoSessionActions::class])
            ->get('/page', fn () => 'company '.session('selected_company_id'));
        $router->middleware([EncryptCookies::class, StartSession::class, EnforceSsoSessionActions::class])
            ->post('/save', fn () => 'saved in '.session('selected_company_id'));
    }

    protected function setUp(): void
    {
        parent::setUp();

        SwitchingUser::$loads = [];
        SwitchingUser::$fail = false;
        $this->main = $this->agency(216, name: 'Advantage Care EMS');
        $this->training = $this->agency(350, trainingFor: 216, name: 'Advantage Care Training');
        $this->user = SwitchingUser::create(['name' => 'Pat Medic', 'email' => 'pat@example.test', 'sso_id' => '7001']);
    }

    private function switched(int $to = 350, ?int $from = 216, string $at = '2026-12-19T15:00:00.123456+00:00'): TestResponse
    {
        return $this->postWebhook('user.company_switched', [
            'user' => ['id' => 7001, 'email' => 'pat@example.test'],
            'company' => ['id' => $to, 'name' => 'Advantage Care Training', 'training_for_company_id' => 216],
            'from_company_id' => $from,
            'switched_at' => $at,
        ]);
    }

    /**
     * One browser session against the shared database, as a request landing
     * on any instance.
     *
     * @param  array<string, mixed>  $session
     * @param  array<string, string>  $headers
     */
    private function open(array &$session, string $method = 'GET', string $path = '/page', array $headers = []): TestResponse
    {
        $store = $this->app['session']->driver();
        $store->flush();
        $store->setId(null);
        Auth::forgetGuards();

        $response = $this->actingAs(SwitchingUser::query()->find($this->user->id))
            ->withSession($session)
            ->call($method, $path, [], [], [], $this->transformHeadersToServerVars($headers));
        $session = $this->app['session']->driver()->all();

        return $response;
    }

    public function test_another_session_on_the_old_account_moves_on_its_next_page_and_loads_roles_through_the_app(): void
    {
        $this->member($this->user->id, $this->main, $this->training);
        $phone = ['selected_company_id' => $this->main];

        $this->switched()->assertOk()->assertJson(['status' => 'ok', 'action' => 'user.company_switched']);

        $this->open($phone)->assertSee('company '.$this->training);
        $this->assertSame([$this->training], SwitchingUser::$loads);

        // Applied once: the next page does nothing more.
        $this->open($phone)->assertSee('company '.$this->training);
        $this->assertSame([$this->training], SwitchingUser::$loads);
        $this->assertSame(1, SsoSessionAction::query()->where('action', SsoSessionAction::ACTION_SWITCH_COMPANY)->count());
    }

    public function test_every_open_session_moves_once(): void
    {
        $this->member($this->user->id, $this->main, $this->training);
        $laptop = ['selected_company_id' => $this->main];
        $phone = ['selected_company_id' => $this->main];

        $this->switched();

        $this->open($laptop)->assertSee('company '.$this->training);
        $this->open($phone)->assertSee('company '.$this->training);
    }

    public function test_switch_to_live_moves_a_training_session_back(): void
    {
        $this->member($this->user->id, $this->main, $this->training);
        $phone = ['selected_company_id' => $this->training];

        $this->switched(to: 216, from: 350);

        $this->open($phone)->assertSee('company '.$this->main);
    }

    public function test_the_webhook_refuses_someone_who_is_not_a_member_of_the_new_account(): void
    {
        $this->member($this->user->id, $this->main);
        $phone = ['selected_company_id' => $this->main];

        $this->switched()->assertOk()->assertJson(['status' => 'ignored', 'reason' => 'not_a_member']);
        $this->assertSame(0, SsoSessionAction::query()->count());

        $this->open($phone)->assertSee('company '.$this->main);
        $this->assertSame([], SwitchingUser::$loads);
    }

    public function test_someone_removed_after_the_switch_is_left_where_they_are(): void
    {
        $this->member($this->user->id, $this->main, $this->training);
        $phone = ['selected_company_id' => $this->main];

        $this->switched();
        DB::table('company_user')->where('company_id', $this->training)->delete();

        $this->open($phone)->assertSee('company '.$this->main);
    }

    public function test_unknown_user_company_or_from_company_is_ignored(): void
    {
        $this->member($this->user->id, $this->main, $this->training);

        $this->switched(to: 999)->assertJson(['status' => 'ignored', 'reason' => 'unknown_user_or_company']);
        $this->switched(from: 998)->assertJson(['status' => 'ignored', 'reason' => 'unknown_from_company']);
        $this->switched(from: null)->assertJson(['status' => 'ignored', 'reason' => 'unknown_from_company']);
        $this->assertSame(0, SsoSessionAction::query()->count());
    }

    public function test_a_bad_signature_is_refused_like_every_event(): void
    {
        $this->call('POST', '/api/sso/provision', [], [], [], [
            'HTTP_X-SSO-Signature' => 'bogus',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], json_encode(['event' => 'user.company_switched']))->assertForbidden();
    }

    public function test_a_session_on_another_agency_or_signed_in_after_the_switch_stays(): void
    {
        $other = $this->agency(400, name: 'Other EMS');
        $this->member($this->user->id, $this->main, $this->training, $other);
        $elsewhere = ['selected_company_id' => $other];
        $newer = ['selected_company_id' => $this->main, EnforceSsoSessionActions::SESSION_SIGNED_IN_AT => strtotime('2026-12-19T15:05:00Z')];

        $this->switched();

        $this->open($elsewhere)->assertSee('company '.$other);
        $this->open($newer)->assertSee('company '.$this->main);
    }

    public function test_an_older_delivery_does_not_replace_a_newer_switch(): void
    {
        $this->member($this->user->id, $this->main, $this->training);
        $phone = ['selected_company_id' => $this->main];

        $this->switched(to: 216, from: 350, at: '2026-12-19T15:10:00.000000+00:00');
        $this->switched(to: 350, from: 216, at: '2026-12-19T15:00:00.000000+00:00')
            ->assertJson(['status' => 'ignored', 'reason' => 'older_than_queued']);

        $this->open($phone)->assertSee('company '.$this->main);
    }

    public function test_only_a_page_load_moves_the_session(): void
    {
        $this->member($this->user->id, $this->main, $this->training);
        $phone = ['selected_company_id' => $this->main];

        $this->switched();

        $this->open($phone, 'POST', '/save')->assertSee('saved in '.$this->main);
        $this->open($phone, 'GET', '/page', ['Accept' => 'application/json'])->assertSee('company '.$this->main);
        $this->open($phone)->assertSee('company '.$this->training);
    }

    public function test_an_inertia_visit_reloads_the_whole_page_after_moving(): void
    {
        $this->member($this->user->id, $this->main, $this->training);
        $phone = ['selected_company_id' => $this->main];

        $this->switched();

        $this->open($phone, 'GET', '/page', ['X-Inertia' => 'true', 'Accept' => 'text/html, application/xhtml+xml'])
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', 'http://localhost/page');
        $this->assertSame($this->training, $phone['selected_company_id']);
    }

    public function test_a_role_load_that_fails_leaves_the_session_and_tries_again(): void
    {
        $this->member($this->user->id, $this->main, $this->training);
        $phone = ['selected_company_id' => $this->main];
        $this->switched();

        SwitchingUser::$fail = true;
        $this->open($phone)->assertOk()->assertSee('company '.$this->main);

        SwitchingUser::$fail = false;
        $this->open($phone)->assertSee('company '.$this->training);
    }

    public function test_an_impersonating_session_keeps_the_staff_member_and_moves_the_impersonated_account(): void
    {
        $this->member($this->user->id, $this->main, $this->training);
        $phone = ['selected_company_id' => $this->main, 'impersonator_id' => 9, 'impersonated_company_id' => $this->main];

        $this->switched();

        $this->open($phone)->assertSee('company '.$this->training);
        $this->assertSame(9, $phone['impersonator_id']);
        $this->assertSame($this->training, $phone['impersonated_company_id']);
    }
}

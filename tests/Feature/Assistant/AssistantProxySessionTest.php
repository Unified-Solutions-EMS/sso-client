<?php

namespace Unified\SsoClient\Tests\Feature\Assistant;

use Illuminate\Session\Store;
use Illuminate\Support\Facades\Http;

/**
 * The proxy only reads the session, so it must not undo what another request
 * of the same person wrote while it was waiting on SSO (Check Sheets alpha,
 * 2026-12-08: bootstrap overlapped Archive and the "Template archived"
 * message never showed).
 */
class AssistantProxySessionTest extends AssistantTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('sso.assistant.middleware', ['web', 'auth']);
        $app['config']->set('session.driver', 'array');
    }

    private function live(): Store
    {
        return $this->app['session']->driver();
    }

    /** A second request of the same browser: its own copy of the session, same storage. */
    private function otherRequest(string $id): Store
    {
        $store = new Store($this->live()->getName(), $this->live()->getHandler(), $id);
        $store->start();

        return $store;
    }

    private function signedInWithSavedSession(): string
    {
        [$user, $company] = $this->seedMember();
        $this->actingAs($user);

        $session = $this->live();
        $session->start();
        $session->put('selected_company_id', $company->id);
        $session->save();
        $session->start();

        return $session->getId();
    }

    private function bootstrap(string $id): void
    {
        $this->withCredentials()->withCookie($this->live()->getName(), $id)->getJson('/assistant/bootstrap')->assertOk();
    }

    public function test_a_write_made_while_the_proxy_waits_on_sso_survives(): void
    {
        $id = $this->signedInWithSavedSession();

        Http::fake(['https://sso.test/api/internal/assistant/*' => function () use ($id) {
            $archive = $this->otherRequest($id);
            $archive->flash('success', 'Template archived.');
            $archive->put('selected_company_id', 999);
            $archive->save();

            return Http::response(['enabled' => true], 200);
        }]);

        $this->bootstrap($id);

        $next = $this->otherRequest($id);
        $this->assertSame('Template archived.', $next->get('success'));
        $this->assertSame(999, $next->get('selected_company_id'));

        // The page the action redirects to shows the message once, as always.
        $next->save();
        $this->assertNull($this->otherRequest($id)->get('success'));
    }

    public function test_a_message_waiting_for_its_page_is_not_used_up_by_the_proxy(): void
    {
        $id = $this->signedInWithSavedSession();

        $submit = $this->otherRequest($id);
        $submit->flash('success', 'Check Sheet submitted successfully.');
        $submit->save();
        $this->live()->start();

        Http::fake(['https://sso.test/api/internal/assistant/*' => Http::response(['enabled' => true], 200)]);

        $this->bootstrap($id);
        $this->bootstrap($id);

        $this->assertSame('Check Sheet submitted successfully.', $this->otherRequest($id)->get('success'));
    }

    public function test_a_request_with_no_saved_session_is_left_alone(): void
    {
        [$user, $company] = $this->seedMember();
        Http::fake(['https://sso.test/api/internal/assistant/*' => Http::response(['enabled' => true], 200)]);

        $this->actingAs($user)->withSession(['selected_company_id' => $company->id])->getJson('/assistant/bootstrap')->assertOk();

        $this->assertSame($company->id, $this->live()->get('selected_company_id'));
    }
}

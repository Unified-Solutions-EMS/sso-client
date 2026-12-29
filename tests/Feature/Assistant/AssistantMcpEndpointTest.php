<?php

namespace Unified\SsoClient\Tests\Feature\Assistant;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Unified\SsoClient\Assistant\AssistantActor;
use Unified\SsoClient\Assistant\AssistantTool;
use Unified\SsoClient\Assistant\AssistantToolResult;
use Unified\SsoClient\Assistant\Mcp\AssistantMcpController;
use Unified\SsoClient\Assistant\Mcp\AssistantPass;
use Unified\SsoClient\Contracts\AssistantGuidanceProvider;
use Unified\SsoClient\Contracts\AssistantToolProvider;
use Unified\SsoClient\Security\Jobs\SendSecurityEventToUnified;
use Unified\SsoClient\Tests\Fixtures\FakeAssistantGuidanceProvider;
use Unified\SsoClient\Tests\Fixtures\FakeAssistantToolProvider;
use Unified\SsoClient\Tests\Fixtures\FakeVisitorAssistantToolProvider;
use Unified\SsoClient\Tests\Stubs\Models\Company;
use Unified\SsoClient\Tests\Stubs\Models\User;

class AssistantMcpEndpointTest extends AssistantTestCase
{
    private const URL = '/api/internal/assistant/mcp';

    private const VISITOR = '0b0e6a52-7f5e-4a5d-9c39-0d8a4f0c1d2e';

    private function bindProvider(): FakeAssistantToolProvider
    {
        $provider = new FakeAssistantToolProvider;
        $this->app->instance(AssistantToolProvider::class, $provider);

        return $provider;
    }

    private function bindGuidance(): FakeAssistantGuidanceProvider
    {
        $guidance = new FakeAssistantGuidanceProvider;
        $this->app->instance(AssistantGuidanceProvider::class, $guidance);

        return $guidance;
    }

    private function pass(bool $impersonating = false, bool $undoReplay = false): string
    {
        return AssistantPass::forMember('crew-scheduling', 7, 42, $impersonating, $undoReplay)->issue();
    }

    /**
     * A 2026-07-28 request as SSO sends it.
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, string|null>  $headers  null removes one
     */
    private function rpc(string $method, array $params = [], ?string $pass = null, array $headers = []): TestResponse
    {
        $params['_meta'] = [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientInfo' => ['name' => 'sso', 'version' => '1'],
            'io.modelcontextprotocol/clientCapabilities' => (object) [],
        ];

        return $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], [
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => $method,
            'Mcp-Name' => $params['name'] ?? $params['uri'] ?? null,
            AssistantPass::HEADER => $pass ?? $this->pass(),
            ...$headers,
        ]);
    }

    /**
     * @param  array<array-key, mixed>  $body
     * @param  array<string, string|null>  $headers
     */
    private function send(array $body, array $headers): TestResponse
    {
        return $this->postJson(self::URL, $body, array_filter(['Authorization' => 'Bearer core-key', ...$headers], fn (?string $value): bool => $value !== null));
    }

    private function captureSecurityEvents(): void
    {
        Queue::fake();
        config(['security.enabled' => true, 'security.token' => 'core-key']);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function assertSecurityEvent(string $event, array $context): void
    {
        Queue::assertPushed(SendSecurityEventToUnified::class, fn (SendSecurityEventToUnified $job): bool => $job->payload['event'] === $event
            && $job->payload['severity'] === 'warning'
            && $job->payload['context'] === $context);
    }

    public function test_the_list_is_the_same_as_the_tool_route_for_the_same_person(): void
    {
        $provider = $this->bindProvider();
        [$user, $company] = $this->seedMember();

        $catalog = $this->withToken('core-key')->getJson('/api/internal/assistant/tools?sso_user_id=7&sso_company_id=42')->assertOk()->json('tools');
        $response = $this->rpc('tools/list', pass: $this->pass(impersonating: true))->assertOk();

        $this->assertSame(
            array_map(fn (array $tool): array => [
                'name' => $tool['name'],
                'description' => $tool['definition']['description'],
                'inputSchema' => $tool['definition']['parameters'],
                'annotations' => ['readOnlyHint' => $tool['kind'] === 'read'],
            ], $catalog),
            $response->json('result.tools'),
        );
        $this->assertSame(['find_shifts', 'assign_shift'], array_column($response->json('result.tools'), 'name'));
        $this->assertSame([true, false], array_column(array_column($response->json('result.tools'), 'annotations'), 'readOnlyHint'));

        $this->assertTrue($provider->lastActor?->impersonating);
        $this->assertSame($user->id, $provider->preparedActor?->user->getKey());
        $this->assertSame($company->id, session('selected_company_id'));
    }

    public function test_a_modern_result_carries_what_the_standard_requires(): void
    {
        $this->bindProvider();
        $this->seedMember();

        $this->rpc('tools/list')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('jsonrpc', '2.0')
            ->assertJsonPath('id', 1)
            ->assertJsonPath('result.resultType', 'complete')
            ->assertJsonPath('result.ttlMs', 0)
            ->assertJsonPath('result.cacheScope', 'private')
            ->assertJsonPath('result._meta', ['io.modelcontextprotocol/serverInfo' => ['name' => 'crew-scheduling', 'version' => 'unknown']]);
    }

    public function test_a_person_without_permission_does_not_see_or_reach_the_tool(): void
    {
        $inner = new FakeAssistantToolProvider;
        $this->app->instance(AssistantToolProvider::class, new class($inner) implements AssistantToolProvider
        {
            public function __construct(private FakeAssistantToolProvider $inner) {}

            public function tools(AssistantActor $actor): array
            {
                return array_values(array_filter(
                    $this->inner->tools($actor),
                    fn (AssistantTool $tool): bool => $tool->kind() === AssistantTool::READ || $actor->user->can('schedule.manage'),
                ));
            }
        });
        $this->seedMember();

        $allowed = false;
        Gate::define('schedule.manage', function () use (&$allowed): bool {
            return $allowed;
        });

        $this->assertSame(['find_shifts'], array_column($this->rpc('tools/list')->assertOk()->json('result.tools'), 'name'));
        $this->rpc('tools/call', ['name' => 'assign_shift', 'arguments' => ['shift' => 5, 'person' => 3]])
            ->assertJsonPath('error.code', -32602)
            ->assertJsonMissingPath('result');

        $allowed = true;
        $this->assertSame(['find_shifts', 'assign_shift'], array_column($this->rpc('tools/list')->assertOk()->json('result.tools'), 'name'));
    }

    public function test_a_call_runs_the_tool_as_the_person_on_the_pass(): void
    {
        $provider = $this->bindProvider();
        [$user, $company] = $this->seedMember();

        $response = $this->rpc('tools/call', ['name' => 'find_shifts', 'arguments' => ['date' => '2026-11-01', 'note' => ' ', 'sso_user_id' => 99]])
            ->assertOk()
            ->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.structuredContent', ['ok' => true, 'content' => ['shifts' => [['id' => 5, 'name' => 'C shift']]], 'summary' => null])
            ->assertJsonMissingPath('result.ttlMs');

        $this->assertSame($response->json('result.structuredContent'), json_decode($response->json('result.content.0.text'), true));
        $this->assertSame(['date' => '2026-11-01', 'note' => ' ', 'sso_user_id' => 99], $provider->lastArgs);
        $this->assertSame(7, $provider->lastActor?->ssoUserId);
        $this->assertTrue(Auth::user()?->is($user));
        $this->assertSame($company->id, session('selected_company_id'));
    }

    public function test_a_change_hands_its_undo_over_where_the_model_does_not_read(): void
    {
        $this->bindProvider();
        $this->seedMember();

        $response = $this->rpc('tools/call', ['name' => 'assign_shift', 'arguments' => ['shift' => 5, 'person' => 3]])
            ->assertOk()
            ->assertJsonPath('result.structuredContent.summary', 'Assigned Dana Admin to C shift (Paramedic), Sat Nov 1')
            ->assertJsonMissingPath('result.structuredContent.undo');

        $this->assertSame(['tool' => 'unassign_by_assignment', 'args' => ['assignment' => 77]], $response->json('result._meta')[AssistantMcpController::META_UNDO]);
        $this->assertStringNotContainsString('unassign_by_assignment', $response->json('result.content.0.text'));
    }

    public function test_hidden_undo_tools_are_not_listed_but_replay(): void
    {
        $provider = $this->bindProvider();
        $this->seedMember();

        $this->assertNotContains('unassign_by_assignment', array_column($this->rpc('tools/list')->json('result.tools'), 'name'));

        $call = ['name' => 'unassign_by_assignment', 'arguments' => ['assignment' => 77, 'undo_replay' => true]];

        $this->rpc('tools/call', $call)->assertOk()->assertJsonPath('result.structuredContent.content.removed', 77);
        $this->assertFalse($provider->undoActor?->isUndoReplay(), 'Only the pass marks an undo replay.');

        $this->rpc('tools/call', $call, $this->pass(undoReplay: true))->assertOk();
        $this->assertTrue($provider->undoActor?->isUndoReplay());
    }

    public function test_a_confirm_question_is_not_an_error(): void
    {
        $this->bindProvider();
        $this->seedMember();
        $arguments = ['shift' => 5, 'person' => 3, 'bulk' => true];

        $this->rpc('tools/call', ['name' => 'assign_shift', 'arguments' => $arguments])
            ->assertOk()
            ->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.structuredContent', ['ok' => false, 'needs_confirmation' => true, 'question' => 'This changes 12 shifts. Shall I go ahead?', 'content' => ['count' => 12]]);

        $this->rpc('tools/call', ['name' => 'assign_shift', 'arguments' => [...$arguments, 'confirmed' => true]])
            ->assertOk()
            ->assertJsonPath('result.structuredContent.ok', true);
    }

    public function test_a_refused_or_broken_tool_is_a_plain_failure_and_its_arguments_are_not_logged(): void
    {
        $this->bindProvider();
        $this->seedMember();
        Log::spy();

        $this->rpc('tools/call', ['name' => 'assign_shift', 'arguments' => ['shift' => 5, 'person' => 0]])
            ->assertOk()
            ->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.structuredContent', ['ok' => false, 'message' => 'You do not have permission to do that here.']);

        $this->rpc('tools/call', ['name' => 'assign_shift', 'arguments' => ['shift' => 5, 'person' => 3, 'explode' => true, 'note' => 'private words']])
            ->assertOk()
            ->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.structuredContent.message', 'That did not go through. Try again in a minute.');

        Log::shouldHaveReceived('error')->once()->withArgs(
            fn (string $message, array $context): bool => ! str_contains((string) json_encode($context), 'private words'),
        );
    }

    public function test_a_request_without_the_core_key_is_refused(): void
    {
        $this->bindProvider();
        $this->seedMember();
        $this->captureSecurityEvents();

        $this->rpc('tools/list', headers: ['Authorization' => null])->assertUnauthorized();
        $this->assertSecurityEvent('internal_api.auth_failed', ['key_provided' => false]);

        $this->rpc('tools/list', headers: ['Authorization' => 'Bearer nope'])->assertUnauthorized();
    }

    public static function refusedPasses(): array
    {
        return [
            'no pass' => [fn (): ?string => null, 'missing'],
            'not a pass' => [fn (): string => 'hello', 'malformed'],
            'another app' => [fn (): string => AssistantPass::forMember('hr', 7, 42)->issue(), 'other_app'],
            'changed after signing' => [function (): string {
                [, $signature] = explode('.', AssistantPass::forMember('crew-scheduling', 7, 42)->issue());

                return rtrim(base64_encode((string) json_encode(['app' => 'crew-scheduling', 'sso_user_id' => 8, 'sso_company_id' => 42, 'issued_at' => time()])), '=').'.'.$signature;
            }, 'bad_signature'],
            'signed with the bare key' => [function (): string {
                [$claims] = explode('.', AssistantPass::forMember('crew-scheduling', 7, 42)->issue());

                return $claims.'.'.rtrim(strtr(base64_encode(hash_hmac('sha256', $claims, 'core-key', true)), '+/', '-_'), '=');
            }, 'bad_signature'],
            'too old' => [function (): string {
                $this->travel(-3)->minutes();
                $pass = AssistantPass::forMember('crew-scheduling', 7, 42)->issue();
                $this->travelBack();

                return $pass;
            }, 'expired'],
        ];
    }

    #[DataProvider('refusedPasses')]
    public function test_a_request_without_a_good_pass_is_refused_and_recorded(\Closure $pass, string $reason): void
    {
        $provider = $this->bindProvider();
        $this->seedMember();
        $this->captureSecurityEvents();

        $this->rpc('tools/list', headers: [AssistantPass::HEADER => $pass->call($this)])
            ->assertForbidden()
            ->assertJsonMissingPath('result');

        $this->assertNull($provider->lastActor);
        $this->assertSecurityEvent('assistant.pass_refused', ['reason' => $reason]);
    }

    public function test_a_request_from_a_browser_is_refused(): void
    {
        $this->bindProvider();
        $this->seedMember();
        $this->captureSecurityEvents();

        $this->rpc('tools/list', headers: ['Origin' => 'https://example.test'])->assertForbidden();
        $this->assertSecurityEvent('assistant.pass_refused', ['reason' => 'from_browser']);
    }

    public function test_a_pass_signed_with_the_previous_key_is_read_during_a_rotation(): void
    {
        $this->bindProvider();
        $this->seedMember();
        $pass = $this->pass();

        config(['app.core_api_key' => 'new-key', 'sso.core_api_key_previous' => 'core-key']);

        $this->rpc('tools/list', pass: $pass)->assertOk()->assertJsonCount(2, 'result.tools');
    }

    public function test_someone_who_is_not_a_member_is_refused_and_recorded(): void
    {
        $this->bindProvider();
        Company::query()->create(['name' => 'Gotham EMS', 'sso_company_id' => '42']);
        User::query()->create(['name' => 'Stranger', 'sso_id' => '7']);
        $this->captureSecurityEvents();

        $this->rpc('tools/call', ['name' => 'find_shifts', 'arguments' => ['date' => '2026-11-01']])
            ->assertForbidden()
            ->assertJsonPath('id', 1)
            ->assertJsonPath('error.message', 'That person is not a member of this agency here.');

        $this->rpc('tools/list')->assertForbidden();
        $this->assertSecurityEvent('assistant.tool_denied', ['reason' => 'not_a_member']);
    }

    public function test_an_agency_or_app_with_nothing_here_lists_nothing(): void
    {
        $this->rpc('tools/list')->assertOk()->assertJsonPath('result.tools', []);
        $this->rpc('tools/call', ['name' => 'find_shifts'])->assertJsonPath('error.code', -32602);

        $this->bindProvider();

        $this->rpc('tools/list')->assertOk()->assertJsonPath('result.tools', []);
        $this->rpc('tools/call', ['name' => 'find_shifts'])->assertForbidden();
    }

    public function test_a_tool_with_no_arguments_has_a_valid_schema(): void
    {
        $this->app->instance(AssistantToolProvider::class, new class implements AssistantToolProvider
        {
            public function tools(AssistantActor $actor): array
            {
                $tool = (new FakeAssistantToolProvider)->tools($actor)[0];

                return array_map(fn (array $parameters): AssistantTool => new class($tool, $parameters) implements AssistantTool
                {
                    public function __construct(private AssistantTool $tool, private array $parameters) {}

                    public function name(): string
                    {
                        return 'tool_'.md5((string) json_encode($this->parameters));
                    }

                    public function definition(): array
                    {
                        return ['description' => 'x', 'parameters' => $this->parameters];
                    }

                    public function kind(): string
                    {
                        return self::READ;
                    }

                    public function execute(array $args, AssistantActor $actor): AssistantToolResult
                    {
                        return $this->tool->execute($args, $actor);
                    }
                }, [
                    [],
                    ['type' => 'object', 'properties' => [], 'required' => []],
                    ['type' => 'object', 'properties' => ['rows' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => []]], 'any' => []]],
                ]);
            }
        });
        $this->seedMember();

        $schemas = array_map(
            fn (object $tool): string => (string) json_encode($tool->inputSchema),
            json_decode((string) $this->rpc('tools/list')->assertOk()->getContent())->result->tools,
        );

        $this->assertSame([
            '{"type":"object"}',
            '{"type":"object","properties":{},"required":[]}',
            '{"type":"object","properties":{"rows":{"type":"array","items":{"type":"object","properties":{}}},"any":{}}}',
        ], $schemas);
    }

    public function test_the_app_hands_over_its_guidance_when_asked(): void
    {
        $this->bindProvider();
        $guidance = $this->bindGuidance();
        $this->seedMember();

        $this->rpc('server/discover')
            ->assertOk()
            ->assertJsonPath('result.supportedVersions', ['2026-07-28', '2025-11-25', '2025-06-18'])
            ->assertJsonPath('result.capabilities', ['tools' => [], 'resources' => []])
            ->assertJsonPath('result.instructions', 'Crew Scheduling holds shifts and time off. Load the shift-swaps guide before changing a swap.');

        $this->rpc('resources/list')
            ->assertOk()
            ->assertJsonCount(2, 'result.resources')
            ->assertJsonPath('result.resources.0', [
                'uri' => 'guide://crew-scheduling/shift-swaps',
                'name' => 'shift-swaps',
                'title' => 'Shift swaps',
                'description' => 'Who approves a swap, and in what order.',
                'mimeType' => 'text/markdown',
            ]);
        $this->assertSame(0, $guidance->textsBuilt, 'Listing must not build the guides.');

        $this->rpc('resources/read', ['uri' => 'guide://crew-scheduling/shift-swaps'])
            ->assertOk()
            ->assertJsonPath('result.contents.0.text', "# Shift swaps\n\nBoth people agree, then a supervisor approves.");
        $this->rpc('resources/read', ['uri' => 'guide://crew-scheduling/time-off'])->assertJsonPath('result.contents.0.text', '# Time off');
        $this->rpc('resources/read', ['uri' => 'guide://crew-scheduling/nope'])->assertJsonPath('error.code', -32602);

        $this->assertSame(1, $guidance->textsBuilt);
        $this->assertSame(7, $guidance->lastActor?->ssoUserId);
    }

    public function test_an_app_without_guidance_still_answers(): void
    {
        $this->bindProvider();
        $this->seedMember();

        $response = $this->rpc('server/discover')->assertOk()->assertJsonMissingPath('result.instructions');

        $this->assertSame(['tools' => []], $response->json('result.capabilities'));
        $this->assertStringContainsString('"capabilities":{"tools":{}}', (string) $response->getContent());
        $this->rpc('resources/list')->assertOk()->assertJsonPath('result.resources', []);
    }

    public function test_a_visitor_sees_only_visitor_tools_and_only_in_visitor_mode(): void
    {
        $this->app->instance(AssistantToolProvider::class, new FakeVisitorAssistantToolProvider);
        $pass = AssistantPass::forVisitor('crew-scheduling', self::VISITOR)->issue();

        $this->rpc('tools/list', pass: $pass)->assertOk()->assertJsonPath('result.tools', []);

        config(['sso.assistant.visitor' => true]);

        $old = $this->withToken('core-key')->getJson('/api/internal/assistant/tools?visitor_id='.self::VISITOR)->assertOk()->json('tools');
        $this->assertNotEmpty($old);
        $this->assertSame(array_column($old, 'name'), array_column($this->rpc('tools/list', pass: $pass)->json('result.tools'), 'name'));
        $this->assertFalse(Auth::check());
    }

    public function test_an_older_client_can_open_with_initialize(): void
    {
        $this->bindProvider();
        $this->bindGuidance();
        $this->seedMember();
        $headers = [AssistantPass::HEADER => $this->pass()];

        $this->send(['jsonrpc' => '2.0', 'id' => 'a', 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'x', 'version' => '1']]], $headers)
            ->assertOk()
            ->assertHeaderMissing('Mcp-Session-Id')
            ->assertJsonPath('id', 'a')
            ->assertJsonPath('result.protocolVersion', '2025-06-18')
            ->assertJsonPath('result.serverInfo.name', 'crew-scheduling')
            ->assertJsonPath('result.instructions', 'Crew Scheduling holds shifts and time off. Load the shift-swaps guide before changing a swap.');

        $headers['MCP-Protocol-Version'] = '2025-06-18';

        $accepted = $this->send(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $headers)->assertStatus(202);
        $this->assertSame('', $accepted->getContent());

        $this->send(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], $headers)
            ->assertOk()
            ->assertJsonCount(2, 'result.tools')
            ->assertJsonMissingPath('result.resultType');
        $this->assertStringContainsString('"result":{}', (string) $this->send(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'ping'], $headers)->getContent());
    }

    public function test_requests_that_break_the_standard_are_refused(): void
    {
        $provider = $this->bindProvider();
        $this->seedMember();
        $headers = [AssistantPass::HEADER => $this->pass()];
        $call = ['name' => 'find_shifts', 'arguments' => ['date' => '2026-11-01']];

        $this->rpc('tools/call', $call, headers: ['Mcp-Name' => 'assign_shift'])->assertStatus(400)->assertJsonPath('error.code', -32020);
        $this->rpc('tools/call', $call, headers: ['Mcp-Method' => null])->assertStatus(400)->assertJsonPath('error.code', -32020);
        $this->rpc('prompts/list')->assertNotFound()->assertJsonPath('error.code', -32601);
        $this->rpc('tools/call', ['name' => 'find_shifts', 'arguments' => ['a', 'b']])->assertJsonPath('error.code', -32602);
        $this->rpc('tools/call')->assertJsonPath('error.code', -32602);

        $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], [...$headers, 'MCP-Protocol-Version' => '1900-01-01'])
            ->assertStatus(400)
            ->assertJsonPath('error.code', -32022)
            ->assertJsonPath('error.data.requested', '1900-01-01');
        $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], [...$headers, 'MCP-Protocol-Version' => '2026-07-28'])
            ->assertStatus(400)
            ->assertJsonPath('error.code', -32602);

        // No id means no answer could be sent, so a call like that must not run.
        $this->send(['jsonrpc' => '2.0', 'method' => 'tools/call', 'params' => $call], $headers)->assertStatus(400)->assertJsonPath('error.code', -32600);
        $this->send([['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']], $headers)->assertStatus(400)->assertJsonPath('error.code', -32600);
        $this->call('POST', self::URL, [], [], [], $this->transformHeadersToServerVars(['Authorization' => 'Bearer core-key', ...$headers]), '{nope')
            ->assertStatus(400)
            ->assertJsonPath('error.code', -32700);

        $this->assertNull($provider->lastArgs);
        $this->withToken('core-key')->getJson(self::URL)->assertStatus(405);
    }

    public function test_a_provider_that_breaks_answers_without_the_reason(): void
    {
        $this->app->bind(AssistantToolProvider::class, fn () => new class implements AssistantToolProvider
        {
            public function tools(AssistantActor $actor): array
            {
                throw new \RuntimeException('secret detail');
            }
        });
        $this->seedMember();

        $response = $this->rpc('tools/list')->assertStatus(500)->assertJsonPath('error.code', -32603);
        $this->assertStringNotContainsString('secret detail', (string) $response->getContent());
    }
}

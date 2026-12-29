<?php

namespace Unified\SsoClient\Assistant\Mcp;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use stdClass;
use Throwable;
use Unified\SsoClient\Assistant\AssistantActor;
use Unified\SsoClient\Assistant\AssistantActorResolver;
use Unified\SsoClient\Assistant\AssistantGuide;
use Unified\SsoClient\Assistant\AssistantTool;
use Unified\SsoClient\Assistant\AssistantToolRunner;
use Unified\SsoClient\Assistant\AssistantVisitor;
use Unified\SsoClient\Assistant\NotAMemberException;
use Unified\SsoClient\Contracts\AssistantGuidanceProvider;

/**
 * This app's Assistant tools as a standard agent server (MCP, Streamable
 * HTTP, no sessions, one JSON answer per request). SSO is the only caller and
 * names the person in the pass; nothing in the body says who is acting.
 * Tools are listed and run by the same AssistantToolRunner as the
 * /api/internal/assistant/tools routes.
 */
class AssistantMcpController extends Controller
{
    /**
     * Where a write's undo call travels. Clients show `content` and
     * `structuredContent` to the model; an undo names a hidden tool and
     * internal ids, which the model must not see, so it goes in `_meta`.
     */
    public const META_UNDO = 'io.unified-solutions/undo';

    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    public function __construct(private AssistantActorResolver $resolver, private AssistantToolRunner $runner) {}

    public function __invoke(Request $request): JsonResponse|Response
    {
        try {
            $message = McpRequest::read($request);

            if ($message->isNotification()) {
                return response()->noContent(202);
            }

            /** @var AssistantPass $pass */
            $pass = $request->attributes->get(RequireAssistantPass::ATTRIBUTE);

            return $this->answer($message->id, 'result', $this->result($message, $pass));
        } catch (McpError $e) {
            return $this->error($request, $e);
        } catch (NotAMemberException) {
            return $this->error($request, new McpError(McpError::REFUSED, 'That person is not a member of this agency here.', 403));
        } catch (Throwable $e) {
            report($e);

            return $this->error($request, new McpError(McpError::INTERNAL, 'That did not go through. Try again in a minute.', 500));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function result(McpRequest $message, AssistantPass $pass): array
    {
        $result = match (true) {
            $message->method === 'server/discover' && $message->modern => $this->discover($pass),
            $message->method === 'initialize' && ! $message->modern => $this->initialize($message, $pass),
            $message->method === 'ping' && ! $message->modern => [],
            $message->method === 'tools/list' => ['tools' => $this->tools($pass)],
            $message->method === 'tools/call' => $this->call($message, $pass),
            $message->method === 'resources/list' => ['resources' => $this->guides($pass)],
            $message->method === 'resources/read' => $this->guide($message, $pass),
            default => throw new McpError(McpError::METHOD_NOT_FOUND, 'Method not found', $message->modern ? 404 : 200),
        };

        if (! $message->modern) {
            return $result;
        }

        $result['resultType'] = 'complete';
        $result['_meta'] = [...($result['_meta'] ?? []), 'io.modelcontextprotocol/serverInfo' => $this->serverInfo()];

        // The answer is one person's, and a role change takes effect at once.
        if ($message->method !== 'tools/call') {
            $result += ['ttlMs' => 0, 'cacheScope' => 'private'];
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function discover(AssistantPass $pass): array
    {
        return ['supportedVersions' => McpRequest::versions(), ...$this->introduction($pass)];
    }

    /**
     * @return array<string, mixed>
     */
    private function initialize(McpRequest $message, AssistantPass $pass): array
    {
        $requested = $message->params['protocolVersion'] ?? null;

        return [
            'protocolVersion' => in_array($requested, McpRequest::HANDSHAKE_VERSIONS, true) ? $requested : McpRequest::HANDSHAKE_VERSIONS[0],
            'serverInfo' => $this->serverInfo(),
            ...$this->introduction($pass),
        ];
    }

    /**
     * What the server offers, and the app's few lines about itself.
     *
     * @return array<string, mixed>
     */
    private function introduction(AssistantPass $pass): array
    {
        $guidance = $this->guidance();

        if ($guidance === null) {
            return ['capabilities' => ['tools' => new stdClass]];
        }

        $actor = $this->actor($pass);
        $instructions = $actor === null ? '' : trim($guidance->instructions($actor));

        return [
            'capabilities' => ['tools' => new stdClass, 'resources' => new stdClass],
            ...($instructions === '' ? [] : ['instructions' => $instructions]),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function tools(AssistantPass $pass): array
    {
        $provider = $this->runner->provider();
        $actor = $provider === null ? null : $this->actor($pass);

        if ($provider === null || $actor === null) {
            return [];
        }

        return array_map(function (AssistantTool $tool): array {
            $definition = $tool->definition();

            return [
                'name' => $tool->name(),
                'description' => $definition['description'],
                'inputSchema' => ToolSchema::from($definition['parameters']),
                'annotations' => ['readOnlyHint' => $tool->kind() === AssistantTool::READ],
            ];
        }, $this->runner->catalog($provider, $actor));
    }

    /**
     * @return array<string, mixed>
     */
    private function call(McpRequest $message, AssistantPass $pass): array
    {
        $name = $message->string('name');
        $arguments = $message->arguments();
        $provider = $this->runner->provider();

        if ($provider === null) {
            throw $this->unknownTool();
        }

        $actor = $this->actor($pass) ?? throw new NotAMemberException;
        $answer = $this->runner->run($provider, $actor, $name, $arguments)?->toArray() ?? throw $this->unknownTool();

        $undo = $answer['undo'] ?? null;
        unset($answer['undo']);

        return [
            'content' => [['type' => 'text', 'text' => (string) json_encode($answer, self::JSON_FLAGS)]],
            'structuredContent' => $answer,
            // A question to confirm is not a failure: the caller asks it and calls again.
            'isError' => ! $answer['ok'] && ! ($answer['needs_confirmation'] ?? false),
            ...($undo === null ? [] : ['_meta' => [self::META_UNDO => $undo]]),
        ];
    }

    /**
     * @return list<array<string, string>>
     */
    private function guides(AssistantPass $pass): array
    {
        return array_map(fn (AssistantGuide $guide): array => [
            'uri' => $guide->uri(),
            'name' => $guide->slug,
            'title' => $guide->title,
            'description' => $guide->description,
            'mimeType' => 'text/markdown',
        ], $this->guidesFor($pass));
    }

    /**
     * @return array<string, mixed>
     */
    private function guide(McpRequest $message, AssistantPass $pass): array
    {
        $uri = $message->string('uri');

        foreach ($this->guidesFor($pass) as $guide) {
            if ($guide->uri() === $uri) {
                return ['contents' => [['uri' => $uri, 'mimeType' => 'text/markdown', 'text' => $guide->text()]]];
            }
        }

        throw new McpError(McpError::INVALID_PARAMS, 'Resource not found');
    }

    /**
     * @return list<AssistantGuide>
     */
    private function guidesFor(AssistantPass $pass): array
    {
        $guidance = $this->guidance();
        $actor = $guidance === null ? null : $this->actor($pass);

        return $guidance === null || $actor === null ? [] : $guidance->guides($actor);
    }

    /**
     * The pass's person, signed in with their agency selected, as on the tool
     * routes. Null when this app does not have them (not provisioned, never
     * signed in here, or a visitor where visitor mode is off).
     *
     * @throws NotAMemberException
     */
    private function actor(AssistantPass $pass): ?AssistantActor
    {
        if ($pass->visitorId !== null) {
            return AssistantVisitor::enabled() ? AssistantActor::visitor($pass->visitorId) : null;
        }

        $actor = $this->resolver->resolve((int) $pass->ssoUserId, (int) $pass->ssoCompanyId, $pass->impersonating, $pass->undoReplay);

        if ($actor !== null) {
            $this->resolver->prepare($actor, $this->runner->provider());
        }

        return $actor;
    }

    private function guidance(): ?AssistantGuidanceProvider
    {
        return app()->bound(AssistantGuidanceProvider::class) ? app(AssistantGuidanceProvider::class) : null;
    }

    /**
     * @return array{name: string, version: string}
     */
    private function serverInfo(): array
    {
        return ['name' => (string) config('sso.app_slug'), 'version' => (string) (config('sso.health.version') ?: 'unknown')];
    }

    private function unknownTool(): McpError
    {
        return new McpError(McpError::INVALID_PARAMS, 'Unknown tool.');
    }

    private function error(Request $request, McpError $e): JsonResponse
    {
        return $this->answer(McpRequest::idOf($request), 'error', [
            'code' => $e->getCode(),
            'message' => $e->getMessage(),
            ...($e->data === null ? [] : ['data' => $e->data]),
        ], $e->status);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function answer(string|int|null $id, string $key, array $payload, int $status = 200): JsonResponse
    {
        return response()->json(
            ['jsonrpc' => '2.0', ...($id === null ? [] : ['id' => $id]), $key => $payload === [] ? new stdClass : $payload],
            $status,
            ['Cache-Control' => 'no-store'],
            self::JSON_FLAGS,
        );
    }
}

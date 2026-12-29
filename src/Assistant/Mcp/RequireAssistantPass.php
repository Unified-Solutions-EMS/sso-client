<?php

namespace Unified\SsoClient\Assistant\Mcp;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Unified\SsoClient\Security\SecurityEvents;

/**
 * After ValidateCoreApiKey: the request must carry SSO's pass for this app.
 * Every app holds the core key, so the key alone says "a Unified server"; the
 * pass says which app, person and agency. A browser never calls this
 * endpoint, so a request with an Origin header is refused outright (the MCP
 * transport requires that check).
 */
class RequireAssistantPass
{
    public const ATTRIBUTE = 'sso.assistant.pass';

    public function __construct(private SecurityEvents $security) {}

    public function handle(Request $request, Closure $next): Response
    {
        try {
            if ($request->headers->has('Origin')) {
                throw new AssistantPassRefused('from_browser');
            }

            $request->attributes->set(self::ATTRIBUTE, AssistantPass::read($request->header(AssistantPass::HEADER)));
        } catch (AssistantPassRefused $e) {
            $this->security->warning('assistant.pass_refused', ['reason' => $e->reason]);

            return response()->json([
                'jsonrpc' => '2.0',
                'error' => ['code' => McpError::REFUSED, 'message' => 'This request needs a valid pass for this app.'],
            ], 403);
        }

        return $next($request);
    }
}

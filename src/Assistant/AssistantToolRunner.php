<?php

namespace Unified\SsoClient\Assistant;

use Illuminate\Support\Facades\Log;
use Throwable;
use Unified\SsoClient\Contracts\AssistantToolProvider;

/**
 * Which of the app's tools an actor sees, and running one. The tool routes
 * and the agent server (Mcp\AssistantMcpController) both go through here, so
 * the two can never list or allow different things.
 */
class AssistantToolRunner
{
    public function provider(): ?AssistantToolProvider
    {
        return app()->bound(AssistantToolProvider::class) ? app(AssistantToolProvider::class) : null;
    }

    /**
     * @return list<AssistantTool>
     */
    public function catalog(AssistantToolProvider $provider, AssistantActor $actor, bool $includeHidden = false): array
    {
        return array_values(array_filter(
            $provider->tools($actor),
            fn (AssistantTool $tool): bool => ($includeHidden || ! $tool instanceof HiddenAssistantTool)
                && (! $actor->isVisitor() || $tool instanceof VisitorAssistantTool),
        ));
    }

    /**
     * Null when the actor has no tool of that name. Hidden tools run: that is
     * how SSO replays a stored undo. `$args` is never logged (may carry PHI).
     *
     * @param  array<string, mixed>  $args
     */
    public function run(AssistantToolProvider $provider, AssistantActor $actor, string $name, array $args): ?AssistantToolResult
    {
        $tool = $this->find($provider, $actor, $name);

        if ($tool === null) {
            return null;
        }

        if ($actor->isVisitor() && ! $tool instanceof VisitorAssistantTool) {
            return AssistantToolResult::failed('Sign in to do that.');
        }

        try {
            return $tool->execute($args, $actor);
        } catch (Throwable $e) {
            Log::error('assistant tool failed', [
                'app' => config('sso.app_slug'),
                'tool' => $name,
                'sso_company_id' => $actor->ssoCompanyId,
                'visitor' => $actor->isVisitor(),
                'error' => $e->getMessage(),
            ]);

            return AssistantToolResult::failed('That did not go through. Try again in a minute.');
        }
    }

    private function find(AssistantToolProvider $provider, AssistantActor $actor, string $name): ?AssistantTool
    {
        foreach ($provider->tools($actor) as $tool) {
            if ($tool->name() === $name) {
                return $tool;
            }
        }

        return null;
    }
}

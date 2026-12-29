<?php

namespace Unified\SsoClient\Assistant\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Unified\SsoClient\Assistant\AssistantActor;
use Unified\SsoClient\Assistant\AssistantActorResolver;
use Unified\SsoClient\Assistant\AssistantTool;
use Unified\SsoClient\Assistant\AssistantToolRunner;
use Unified\SsoClient\Assistant\AssistantVisitor;
use Unified\SsoClient\Assistant\NotAMemberException;

/**
 * SSO's view of this app's assistant tools. Both routes run behind
 * CORE_APP_API_KEY with no session user; the actor comes from the sso ids
 * SSO sends, never from a cookie. On the public website (sso.assistant.visitor)
 * SSO may send `visitor_id` instead: the actor is then a visitor, nobody is
 * signed in, and only VisitorAssistantTool tools are listed or run.
 */
class AssistantToolsController extends Controller
{
    public function __construct(private AssistantActorResolver $resolver, private AssistantToolRunner $runner) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sso_user_id' => ['required_without:visitor_id', 'integer'],
            'sso_company_id' => ['required_without:visitor_id', 'integer'],
            'visitor_id' => ['required_without:sso_user_id', 'uuid'],
            'impersonating' => ['sometimes', 'boolean'],
            'include_hidden' => ['sometimes', 'boolean'],
        ]);

        $provider = $this->runner->provider();

        if ($provider === null) {
            return $this->catalog([]);
        }

        if (isset($validated['visitor_id'])) {
            if (! AssistantVisitor::enabled()) {
                return $this->catalog([]);
            }

            $actor = AssistantActor::visitor(strtolower((string) $validated['visitor_id']));
        } else {
            try {
                $actor = $this->resolver->resolve(
                    (int) $validated['sso_user_id'],
                    (int) $validated['sso_company_id'],
                    (bool) ($validated['impersonating'] ?? false),
                );
            } catch (NotAMemberException) {
                return $this->notAMember();
            }

            if ($actor === null) {
                return $this->catalog([]);
            }

            $this->resolver->prepare($actor, $provider);
        }

        $tools = array_map(
            fn (AssistantTool $tool): array => [
                'name' => $tool->name(),
                'kind' => $tool->kind(),
                'definition' => $tool->definition(),
            ],
            $this->runner->catalog($provider, $actor, (bool) ($validated['include_hidden'] ?? false)),
        );

        return $this->catalog($tools);
    }

    public function execute(string $name, ExecuteToolRequest $request): JsonResponse
    {
        $provider = $this->runner->provider();

        if ($provider === null) {
            return $this->unknownTool();
        }

        if ($request->filled('visitor_id')) {
            if (! AssistantVisitor::enabled()) {
                return $this->notAMember();
            }

            // Nobody is signed in and no company is selected for a visitor.
            $actor = AssistantActor::visitor(strtolower((string) $request->string('visitor_id')));
        } else {
            try {
                $actor = $this->resolver->resolve(
                    (int) $request->integer('sso_user_id'),
                    (int) $request->integer('sso_company_id'),
                    $request->boolean('impersonating'),
                    $request->boolean('undo_replay'),
                );
            } catch (NotAMemberException) {
                return $this->notAMember();
            }

            if ($actor === null) {
                return $this->notAMember();
            }

            $this->resolver->prepare($actor, $provider);
        }

        $result = $this->runner->run($provider, $actor, $name, $request->args());

        if ($result === null) {
            return $this->unknownTool();
        }

        return response()->json($result->toArray());
    }

    /**
     * @param  list<array<string, mixed>>  $tools
     */
    private function catalog(array $tools): JsonResponse
    {
        return response()->json(['app' => (string) config('sso.app_slug'), 'tools' => $tools]);
    }

    private function notAMember(): JsonResponse
    {
        return response()->json(['ok' => false, 'message' => 'That person is not a member of this agency here.'], 404);
    }

    private function unknownTool(): JsonResponse
    {
        return response()->json(['ok' => false, 'message' => 'Unknown tool.'], 404);
    }
}

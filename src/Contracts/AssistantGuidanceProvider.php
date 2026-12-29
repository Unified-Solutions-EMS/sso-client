<?php

namespace Unified\SsoClient\Contracts;

use Unified\SsoClient\Assistant\AssistantActor;
use Unified\SsoClient\Assistant\AssistantGuide;

/**
 * Optional: what the Assistant should know about this app before it uses the
 * app's tools. Bind an implementation in AppServiceProvider::register(), or
 * name it in config('sso.assistant.guidance_provider'). An app that binds
 * nothing still serves its tools.
 *
 * Handed over only by the agent server (POST /api/internal/assistant/mcp),
 * with the actor prepared exactly as for AssistantToolProvider. Written for
 * the model, but the person may read it back in a reply: use the names people
 * see on screen, no secrets and no records.
 */
interface AssistantGuidanceProvider
{
    /**
     * A few lines sent with every connection: what the app is for, its words,
     * and which guide to load when. Keep it short; detail belongs in guides().
     */
    public function instructions(AssistantActor $actor): string;

    /**
     * Longer guidance per subject. Only the slug, title and description are
     * listed; the text is built when the Assistant asks for that one.
     *
     * @return list<AssistantGuide>
     */
    public function guides(AssistantActor $actor): array;
}

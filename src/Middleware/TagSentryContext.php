<?php

declare(strict_types=1);

namespace Unified\SsoClient\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use Unified\SsoClient\Sentry\SentryContext;

/**
 * Puts the signed-in person's SSO id and the selected agency's SSO id on the
 * Sentry scope before the rest of the request runs, so an error anywhere
 * below says who it hit. Auto-appended to the `web` group after
 * EnforceSsoSessionActions, so an impersonation's company change is already
 * in the session. A no-op when Sentry is not installed.
 */
class TagSentryContext
{
    public function __construct(private SentryContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (SentryContext::available()) {
            try {
                $this->context->applyForUser(Auth::user(), $request->hasSession() ? $request->session() : null);
            } catch (Throwable) {
            }
        }

        return $next($request);
    }
}

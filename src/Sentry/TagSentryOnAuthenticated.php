<?php

declare(strict_types=1);

namespace Unified\SsoClient\Sentry;

use Illuminate\Auth\Events\Authenticated;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Throwable;

/**
 * Covers requests the `web` group never sees: Filament panels run their own
 * middleware stack, and a sign-in (the SSO callback, the Assistant's
 * Auth::setUser) happens after the group's middleware ran. Laravel fires
 * Authenticated whenever a session guard learns who the user is.
 */
class TagSentryOnAuthenticated
{
    public function __construct(private Container $app, private SentryContext $context) {}

    public function handle(Authenticated $event): void
    {
        try {
            $request = $this->app->bound('request') ? $this->app->make('request') : null;
            $session = $request instanceof Request && $request->hasSession() ? $request->session() : null;

            $this->context->applyForUser($event->user, $session);
        } catch (Throwable) {
        }
    }
}

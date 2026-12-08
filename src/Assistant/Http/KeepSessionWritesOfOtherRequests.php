<?php

namespace Unified\SsoClient\Assistant\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The drawer's proxy routes only read the session, but Laravel writes the
 * whole session back when a request ends, as it was when the request began.
 * A proxy request waits on SSO, so a page action that finishes meanwhile
 * (Save, Archive, Submit, a company switch) had its session write replaced
 * by the proxy's older copy, and its "saved" message never showed. A proxy
 * request that landed between an action and the page it redirects to used
 * the message up the same way.
 *
 * So when the proxy request changed nothing itself, the session is read
 * again just before Laravel saves it, and a message waiting for its page is
 * kept waiting. The save still happens, so sign-in lifetime is unchanged.
 * Runs inside StartSession (it is appended to the proxy routes' middleware).
 */
class KeepSessionWritesOfOtherRequests
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return $next($request);
        }

        $session = $request->session();
        $id = $session->getId();
        $before = $session->all();

        $response = $next($request);

        if ($session->getId() !== $id || $session->all() !== $before) {
            return $response;
        }

        // Nothing saved under this id (a new, expired or ended session): there is no newer copy to keep.
        if ($session->getHandler()->read($id) === '') {
            return $response;
        }

        $session->flush();
        $session->start();
        $session->reflash();

        return $response;
    }
}

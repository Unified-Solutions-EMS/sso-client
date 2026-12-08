<?php

namespace Unified\SsoClient\Assistant\Http;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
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
 * So a proxy request that changed nothing in the session does not write it
 * at all. Reading the session again before the save is not enough: the two
 * requests finish within milliseconds of each other and the other one's
 * write still lands in between (Check Sheets alpha, 2026-12-08). On the
 * database driver the session's last activity is still moved forward, so
 * the drawer keeps a session alive exactly as it did before.
 *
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

        if (! $session instanceof Store || $session->getId() !== $id || $session->all() !== $before) {
            return $response;
        }

        $handler = $session->getHandler();

        // Nothing saved under this id (a new, expired or ended session): let Laravel create it as usual.
        if ($handler->read($id) === '') {
            return $response;
        }

        $session->setHandler(new SkipsOneSessionWrite($session, $handler));
        app()->terminating(fn () => $session->setHandler($handler));

        if ($handler instanceof DatabaseSessionHandler) {
            DB::connection(config('session.connection'))
                ->table((string) config('session.table', 'sessions'))
                ->where('id', $id)
                ->update(['last_activity' => time()]);
        }

        return $response;
    }
}

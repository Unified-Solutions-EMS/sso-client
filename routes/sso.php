<?php

use Illuminate\Support\Facades\Route;
use Unified\SsoClient\Health\HealthController;
use Unified\SsoClient\Http\AgencyStatus\AgencyStatusController;
use Unified\SsoClient\Http\CspReportController;
use Unified\SsoClient\Http\ListUsageController;
use Unified\SsoClient\Http\RosterMembersController;
use Unified\SsoClient\Http\SsoActionController;
use Unified\SsoClient\Http\SsoCallbackController;
use Unified\SsoClient\Http\SsoDashboardController;
use Unified\SsoClient\Http\SsoWebhookController;
use Unified\SsoClient\Middleware\ValidateCoreApiKey;

Route::middleware('web')->group(function () {
    $routes = config('sso.routes', []);

    Route::get($routes['redirect'] ?? '/auth/sso/redirect', [SsoCallbackController::class, 'redirect'])
        ->name('sso.redirect');

    Route::get($routes['callback'] ?? '/auth/sso/callback', [SsoCallbackController::class, 'callback'])
        ->name('sso.callback');

    Route::post($routes['logout'] ?? '/auth/sso/logout', [SsoCallbackController::class, 'logout'])
        ->name('sso.logout');
});

// Webhook endpoint — no CSRF, no auth; signature-verified in controller
Route::post('/api/sso/provision', [SsoWebhookController::class, 'handle'])
    ->name('sso.webhook');

// Dashboard data endpoint — signature-verified in controller
Route::post('/api/sso/dashboard', SsoDashboardController::class)
    ->name('sso.dashboard');

// Action endpoint — signature-verified in controller
Route::post('/api/sso/actions/{action}', SsoActionController::class)
    ->name('sso.action');

// Agency-status endpoint — CORE_APP_API_KEY auth. App binds AgencyStatusProvider
// in its AppServiceProvider; SSO MCP composes responses across apps for Fin /
// coding agents. Returns 200 with isActive=false when the company has no
// presence in this app — that's a normal answer, not an error.
Route::middleware(ValidateCoreApiKey::class)
    ->get('/api/internal/agency-status/{ssoCompanyId}', AgencyStatusController::class)
    ->name('sso.agency-status');

// Health — CORE_APP_API_KEY auth. The DevOps app's Health page asks every
// app for its own vital signs (database, cache, storage, queues, failed
// jobs, scheduler heartbeat, slow queries). Always 200; `ok: false` and
// fixed sentences in the body when something is wrong.
Route::middleware(ValidateCoreApiKey::class)
    ->get('/api/internal/health', HealthController::class)
    ->name('sso.health');

// Roster members — CORE_APP_API_KEY auth. SSO's nightly roster reconcile
// (webhooks:reconcile-rosters) asks which of a company's people this app
// has and re-sends user.created only for the ones it is missing.
Route::middleware(ValidateCoreApiKey::class)
    ->get('/api/internal/roster/{ssoCompanyId}', RosterMembersController::class)
    ->name('sso.roster-members');

// List usage — CORE_APP_API_KEY auth. "Used by" on SSO's vehicle and
// location pages asks whether this app holds given SSO vehicles or
// locations for one company (DEV-451). Answered from the mirror; an app
// that does not mirror the list says keeps_list: false. A company this app
// does not have is a normal 200; 503 only when the list is switched on but
// its mirror migration has not run.
Route::middleware(ValidateCoreApiKey::class)
    ->post('/api/internal/master-data/usage', ListUsageController::class)
    ->name('sso.master-data-usage');

// Browser reports for the report-only Content-Security-Policy that the
// SecurityHeaders middleware sends (UNI-1778). Unauthenticated by nature
// (browsers post it), so throttled, sampled and recorded as host +
// directive only. Answers 204 and does nothing while report-only is off.
Route::post('/api/security/csp-report', CspReportController::class)
    ->middleware('throttle:120,1')
    ->name('sso.csp-report');

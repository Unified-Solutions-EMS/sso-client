<?php

declare(strict_types=1);

namespace Unified\SsoClient\Sentry;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\Model;
use Sentry\SentrySdk;
use Sentry\State\HubInterface;
use Sentry\State\Scope;
use Throwable;
use Unified\SsoClient\Assistant\AssistantActor;
use Unified\SsoClient\Metrics\Contracts\MetricContextResolver;
use Unified\SsoClient\Release\ReleaseChannel;

/**
 * Tags every Sentry event with who and where: the SSO user id, the selected
 * agency's SSO id, the app's registry slug and the release channel. Ids only;
 * never a name, email or IP, because events leave our infrastructure.
 *
 * Sentry is optional: with sentry/sentry-laravel not installed every method
 * returns at once. Best-effort like Metrics and SecurityEvents: nothing here
 * may ever break the request, job or command it runs in.
 */
class SentryContext
{
    public const TAG_USER = 'sso_user_id';

    public const TAG_COMPANY = 'sso_company_id';

    public const TAG_APP = 'app_slug';

    public const TAG_CHANNEL = 'channel';

    public const TAG_IMPERSONATING = 'impersonating';

    private const SESSION_IMPERSONATOR = 'impersonator_id';

    /**
     * Local company id => SSO company id. The instance is scoped (one per
     * request or job), so the middleware and the Authenticated listener on
     * the same request share one lookup.
     *
     * @var array<int, int|null>
     */
    private array $companyIds = [];

    public function __construct(private Container $app) {}

    public static function available(): bool
    {
        return class_exists(SentrySdk::class);
    }

    /**
     * App and channel, set once at boot so jobs and commands carry them too.
     * Jobs and commands have no session, so no agency is guessed for them.
     */
    public function applyGlobal(): void
    {
        $dropEverything = $this->runningScriptOutsideApp();

        $this->configure(function (Scope $scope) use ($dropEverything): void {
            $scope->setTag(self::TAG_APP, $this->appSlug());
            $scope->setTag(self::TAG_CHANNEL, ReleaseChannel::current());

            if ($dropEverything) {
                $scope->addEventProcessor(fn (): null => null);
            }
        });
    }

    /**
     * A one-off script that boots the app from outside it (php /tmp/q1.php
     * through a Laravel Cloud command, to look something up) is not the app
     * failing: its typos showed up as stable database errors (CLOUDPCR-AC,
     * CLOUDPCR-AD), and whoever runs it already sees the error. Artisan,
     * tinker, workers and phpunit all start from inside the app folder.
     */
    private function runningScriptOutsideApp(): bool
    {
        if (PHP_SAPI !== 'cli') {
            return false;
        }

        try {
            $script = realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
            $base = realpath(base_path());
        } catch (Throwable) {
            return false;
        }

        if ($script === false || $base === false) {
            return false;
        }

        return ! str_starts_with($script, rtrim($base, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR);
    }

    /**
     * The person signed in on this request (null = a guest) and the agency in
     * the session. A guest clears what an earlier request in a long-running
     * worker (Octane) may have left on the scope.
     */
    public function applyForUser(?Authenticatable $user, ?Session $session): void
    {
        if (! self::available()) {
            return;
        }

        try {
            $ssoUserId = $user === null ? null : $this->ssoUserId($user);
            $ssoCompanyId = $user === null ? null : $this->ssoCompanyId($session?->get('selected_company_id'));
            $impersonating = $user === null ? null : (bool) $session?->has(self::SESSION_IMPERSONATOR);
        } catch (Throwable) {
            return;
        }

        $this->tag($ssoUserId, $ssoCompanyId, $impersonating);
    }

    /**
     * The Assistant tool path: SSO named both ids on a CORE_APP_API_KEY call,
     * so they are used as given, with no lookup.
     */
    public function applyForActor(AssistantActor $actor): void
    {
        if ($actor->isVisitor()) {
            $this->tag(null, null, null);

            return;
        }

        $this->tag($actor->ssoUserId, $actor->ssoCompanyId, $actor->impersonating);
    }

    private function tag(?int $ssoUserId, ?int $ssoCompanyId, ?bool $impersonating): void
    {
        $this->configure(function (Scope $scope) use ($ssoUserId, $ssoCompanyId, $impersonating): void {
            $scope->setTag(self::TAG_APP, $this->appSlug());
            $scope->setTag(self::TAG_CHANNEL, ReleaseChannel::current());

            if ($ssoUserId === null) {
                $scope->removeUser();
                $scope->removeTag(self::TAG_USER);
            } else {
                $scope->setUser(['id' => (string) $ssoUserId]);
                $scope->setTag(self::TAG_USER, (string) $ssoUserId);
            }

            if ($ssoCompanyId === null) {
                $scope->removeTag(self::TAG_COMPANY);
            } else {
                $scope->setTag(self::TAG_COMPANY, (string) $ssoCompanyId);
            }

            if ($impersonating === null) {
                $scope->removeTag(self::TAG_IMPERSONATING);
            } else {
                $scope->setTag(self::TAG_IMPERSONATING, $impersonating ? 'true' : 'false');
            }
        });
    }

    /**
     * @param  callable(Scope): void  $callback
     */
    private function configure(callable $callback): void
    {
        if (! self::available()) {
            return;
        }

        try {
            $this->hub()->configureScope($callback);
        } catch (Throwable) {
        }
    }

    /**
     * sentry-laravel binds its hub in the container and makes it the SDK's
     * current hub when that binding resolves; resolving it here means tags
     * never land on a placeholder hub that is replaced later.
     */
    private function hub(): HubInterface
    {
        if ($this->app->bound(HubInterface::class)) {
            return $this->app->make(HubInterface::class);
        }

        return SentrySdk::getCurrentHub();
    }

    private function appSlug(): string
    {
        return (string) config('sso.app_slug');
    }

    private function ssoUserId(Authenticatable $user): ?int
    {
        if (! $user instanceof Model) {
            return null;
        }

        return $this->positiveInt($user->getAttribute((string) config('metrics.user_sso_id_column', 'sso_id')));
    }

    private function ssoCompanyId(mixed $localCompanyId): ?int
    {
        $localCompanyId = $this->positiveInt($localCompanyId);

        if ($localCompanyId === null) {
            return null;
        }

        if (! array_key_exists($localCompanyId, $this->companyIds)) {
            $this->companyIds[$localCompanyId] = $this->positiveInt($this->app->make(MetricContextResolver::class)->ssoCompanyId($localCompanyId));
        }

        return $this->companyIds[$localCompanyId];
    }

    private function positiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (is_string($value) && ctype_digit($value) && (int) $value > 0) {
            return (int) $value;
        }

        return null;
    }
}

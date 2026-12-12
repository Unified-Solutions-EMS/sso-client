<?php

declare(strict_types=1);

namespace Unified\SsoClient\Tests\Feature\Sentry;

use Sentry\Event;
use Sentry\SentrySdk;
use Sentry\State\Hub;
use Sentry\State\Scope;
use Unified\SsoClient\Tests\Feature\Assistant\AssistantTestCase;

/**
 * A one-off script that boots the app from outside its folder (php /tmp/q1.php)
 * sends nothing to Sentry: its typos were filed as stable database errors.
 */
class AdHocScriptSentryTest extends AssistantTestCase
{
    private ?string $scriptBefore = null;

    private string $script;

    protected function setUp(): void
    {
        if (! class_exists(SentrySdk::class)) {
            $this->markTestSkipped('sentry/sentry is not installed.');
        }

        SentrySdk::setCurrentHub(new Hub(null, new Scope));

        $this->script = tempnam(sys_get_temp_dir(), 'q').'.php';
        touch($this->script);
        $this->scriptBefore = $_SERVER['SCRIPT_FILENAME'] ?? null;
        $_SERVER['SCRIPT_FILENAME'] = $this->script;

        parent::setUp();
    }

    protected function tearDown(): void
    {
        $_SERVER['SCRIPT_FILENAME'] = $this->scriptBefore;
        @unlink($this->script);

        parent::tearDown();
    }

    public function test_a_script_outside_the_app_folder_sends_nothing(): void
    {
        $this->assertNull($this->scopeAppliedTo(Event::createEvent()));
        $this->assertNull($this->scopeAppliedTo(Event::createTransaction()));
    }

    private function scopeAppliedTo(Event $event): ?Event
    {
        $result = $event;
        SentrySdk::getCurrentHub()->configureScope(function (Scope $scope) use ($event, &$result): void {
            $result = $scope->applyToEvent($event);
        });

        return $result;
    }
}

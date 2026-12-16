<?php

declare(strict_types=1);

namespace Unified\SsoClient\Tests\Feature\Training;

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Unified\SsoClient\Http\SsoWebhookController;
use Unified\SsoClient\Tests\Stubs\Models\Company;
use Unified\SsoClient\Tests\Stubs\Models\Role;
use Unified\SsoClient\Tests\Stubs\Models\User;
use Unified\SsoClient\Tests\TestCase;
use Unified\SsoClient\Training\TrainingAccounts;
use Unified\SsoClient\Training\TrainingMessages;

/**
 * An app with the package migrations run, so companies carry
 * `training_for_sso_company_id` (DEV-415).
 */
abstract class TrainingTestCase extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        if (! class_exists('App\\Models\\User')) {
            class_alias(User::class, 'App\\Models\\User');
            class_alias(Company::class, 'App\\Models\\Company');
            class_alias(Role::class, 'App\\Models\\Role');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        SsoWebhookController::flushSchemaCache();
        TrainingAccounts::flushSchemaCache();
        app(TrainingMessages::class)->flush();
    }

    protected function tearDown(): void
    {
        SsoWebhookController::flushSchemaCache();
        TrainingAccounts::flushSchemaCache();

        parent::tearDown();
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('t', 32)));
        $app['config']->set('sso.webhook_secret', 'whsec');
        $app['config']->set('sso.base_url', 'https://sso.test');
        $app['config']->set('sso.app_slug', 'testapp');
        $app['config']->set('app.core_api_key', 'core-key');
        $app['config']->set('sso.training.company_model', Company::class);
        $app['config']->set('sso.training.user_model', User::class);
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        $this->loadMigrationsFrom(dirname(__DIR__, 3).'/database/migrations');
    }

    protected function agency(int $ssoCompanyId, ?int $trainingFor = null, ?string $name = null): int
    {
        return (int) DB::table('companies')->insertGetId([
            'name' => $name ?? "Agency {$ssoCompanyId}",
            'sso_company_id' => (string) $ssoCompanyId,
            TrainingAccounts::COLUMN => $trainingFor === null ? null : (string) $trainingFor,
        ]);
    }

    protected function linkOf(int $ssoCompanyId): ?string
    {
        return DB::table('companies')->where('sso_company_id', (string) $ssoCompanyId)->value(TrainingAccounts::COLUMN);
    }

    protected function member(int $userId, int ...$companyIds): void
    {
        foreach ($companyIds as $companyId) {
            DB::table('company_user')->insert(['user_id' => $userId, 'company_id' => $companyId]);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function postWebhook(string $event, array $payload): TestResponse
    {
        $body = json_encode(['event' => $event, 'timestamp' => now()->toIso8601String()] + $payload);

        return $this->call('POST', '/api/sso/provision', [], [], [], [
            'HTTP_X-SSO-Signature' => hash_hmac('sha256', $body, 'whsec'),
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $body);
    }
}

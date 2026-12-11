<?php

namespace Unified\SsoClient\Tests\Feature\Texts;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Unified\SsoClient\Http\SsoWebhookController;
use Unified\SsoClient\SsoUserSynchronizer;
use Unified\SsoClient\Tests\Stubs\Models\Company;
use Unified\SsoClient\Tests\Stubs\Models\Role;
use Unified\SsoClient\Tests\Stubs\Models\User;
use Unified\SsoClient\Tests\Stubs\StubSynchronizer;
use Unified\SsoClient\Tests\TestCase;

class TextPreferencesSyncTest extends TestCase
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
        SsoUserSynchronizer::flushSchemaCache();
        SsoWebhookController::flushSchemaCache();
    }

    protected function tearDown(): void
    {
        SsoUserSynchronizer::flushSchemaCache();
        SsoWebhookController::flushSchemaCache();
        parent::tearDown();
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('sso.webhook_secret', 'whsec');
    }

    private function postWebhook(array $payload): TestResponse
    {
        $body = json_encode($payload);

        return $this->call('POST', '/api/sso/provision', [], [], [], [
            'HTTP_X-SSO-Signature' => hash_hmac('sha256', $body, 'whsec'),
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $body);
    }

    /**
     * @return array<string, bool>|null
     */
    private function storedChoices(int $userId): ?array
    {
        $raw = DB::table('users')->where('id', $userId)->value('text_preferences');

        return $raw === null ? null : json_decode($raw, true);
    }

    public function test_sign_in_stores_text_choices_and_phone_verified_at(): void
    {
        [$user] = (new StubSynchronizer)->synchronize([
            'user' => [
                'id' => 5001,
                'email' => 'medic@example.com',
                'displayName' => 'Jordan Medic',
                'phoneNumber' => '+15555550100',
                'phoneVerifiedAt' => '2026-12-01T10:00:00+00:00',
                'textPreferences' => ['shift_reminders' => true, 'agency_messages' => false, 'bogus' => 'yes'],
            ],
            'companies' => [['id' => 70, 'name' => 'Acme EMS', 'roles' => ['User']]],
        ]);

        $this->assertSame('+15555550100', $user->phone_number);
        $this->assertSame(['agency_messages' => false, 'shift_reminders' => true], $this->storedChoices($user->id));
        $this->assertStringStartsWith('2026-12-01 10:00:00', (string) DB::table('users')->where('id', $user->id)->value('phone_verified_at'));
    }

    public function test_sign_in_from_an_older_sso_leaves_choices_alone(): void
    {
        $user = User::create(['name' => 'A', 'email' => 'medic@example.com', 'sso_id' => '5001', 'text_preferences' => json_encode(['shift_reminders' => true])]);

        (new StubSynchronizer)->synchronize([
            'user' => ['id' => 5001, 'email' => 'medic@example.com', 'displayName' => 'A'],
            'companies' => [['id' => 70, 'name' => 'Acme EMS', 'roles' => ['User']]],
        ]);

        $this->assertSame(['shift_reminders' => true], $this->storedChoices($user->id));
    }

    public function test_sign_in_skips_columns_the_app_does_not_have(): void
    {
        Schema::table('users', fn ($table) => $table->dropColumn(['text_preferences', 'phone_verified_at']));
        SsoUserSynchronizer::flushSchemaCache();

        [$user] = (new StubSynchronizer)->synchronize([
            'user' => [
                'id' => 5001,
                'email' => 'medic@example.com',
                'displayName' => 'A',
                'phoneVerifiedAt' => '2026-12-01T10:00:00+00:00',
                'textPreferences' => ['shift_reminders' => true],
            ],
            'companies' => [['id' => 70, 'name' => 'Acme EMS', 'roles' => ['User']]],
        ]);

        $this->assertNotNull($user);
    }

    public function test_user_updated_writes_phone_number_verified_at_and_choices(): void
    {
        $user = User::create(['name' => 'Jordan Medic', 'email' => 'medic@example.com', 'sso_id' => '901', 'phone_number' => '+15555550100']);

        $this->postWebhook([
            'event' => 'user.updated',
            'user' => [
                'id' => 901,
                'email' => 'medic@example.com',
                'phone_number' => '+15555550199',
                'phone_verified_at' => '2026-12-09T15:30:00+00:00',
                'text_preferences' => ['shift_reminders' => true, 'schedule_changes' => false],
            ],
        ])->assertOk();

        $user->refresh();
        $this->assertSame('+15555550199', $user->phone_number);
        $this->assertNotNull($user->phone_verified_at);
        $this->assertSame(['schedule_changes' => false, 'shift_reminders' => true], $this->storedChoices($user->id));
    }

    public function test_user_updated_clears_a_removed_number(): void
    {
        $user = User::create(['name' => 'Jordan Medic', 'email' => 'medic@example.com', 'sso_id' => '901', 'phone_number' => '+15555550100', 'phone_verified_at' => now()]);

        $this->postWebhook([
            'event' => 'user.updated',
            'user' => ['id' => 901, 'email' => 'medic@example.com', 'phone_number' => null, 'phone_verified_at' => null],
        ])->assertOk();

        $this->assertDatabaseHas('users', ['id' => $user->id, 'phone_number' => null, 'phone_verified_at' => null]);
    }

    public function test_user_updated_without_the_keys_keeps_the_number(): void
    {
        $user = User::create(['name' => 'Jordan Medic', 'email' => 'medic@example.com', 'sso_id' => '901', 'phone_number' => '+15555550100']);

        $this->postWebhook([
            'event' => 'user.updated',
            'user' => ['id' => 901, 'email' => 'medic@example.com'],
        ])->assertOk();

        $this->assertDatabaseHas('users', ['id' => $user->id, 'phone_number' => '+15555550100']);
    }

    public function test_user_created_stores_choices_on_a_new_user(): void
    {
        $this->postWebhook([
            'event' => 'user.created',
            'user' => [
                'id' => 902,
                'email' => 'new@example.com',
                'first_name' => 'New',
                'last_name' => 'Medic',
                'phone_number' => '+15555550111',
                'phone_verified_at' => null,
                'text_preferences' => ['dispatch_alerts' => false],
            ],
        ])->assertOk();

        $user = User::query()->where('sso_id', '902')->firstOrFail();
        $this->assertSame('+15555550111', $user->phone_number);
        $this->assertSame(['dispatch_alerts' => false], $this->storedChoices($user->id));
    }

    public function test_webhook_skips_columns_the_app_does_not_have(): void
    {
        Schema::table('users', fn ($table) => $table->dropColumn(['text_preferences', 'phone_verified_at', 'phone_number']));
        SsoWebhookController::flushSchemaCache();

        User::create(['name' => 'Jordan Medic', 'email' => 'medic@example.com', 'sso_id' => '901']);

        $this->postWebhook([
            'event' => 'user.updated',
            'user' => [
                'id' => 901,
                'email' => 'medic@example.com',
                'phone_number' => '+15555550199',
                'phone_verified_at' => '2026-12-09T15:30:00+00:00',
                'text_preferences' => ['shift_reminders' => true],
            ],
        ])->assertOk();
    }
}

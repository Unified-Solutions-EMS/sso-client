<?php

namespace Unified\SsoClient\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Unified\SsoClient\Http\SsoWebhookController;
use Unified\SsoClient\Tests\Feature\MasterData\MasterDataTestCase;
use Unified\SsoClient\Tests\Stubs\Models\Company;
use Unified\SsoClient\Tests\Stubs\Models\Role;
use Unified\SsoClient\Tests\Stubs\Models\User;

/**
 * SSO sends `company.activated` to every app when a trial agency becomes a
 * customer. Most apps keep no `status` on their companies table; for them the
 * event is acknowledged with nothing stored instead of failing the delivery.
 */
class CompanyActivatedWebhookTest extends MasterDataTestCase
{
    protected bool $runMirrorMigration = false;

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
    }

    protected function tearDown(): void
    {
        SsoWebhookController::flushSchemaCache();

        parent::tearDown();
    }

    public function test_a_company_without_a_status_column_is_acknowledged_and_left_unchanged(): void
    {
        $this->assertFalse(Schema::hasColumn('companies', 'status'));

        $id = $this->company(40);
        $before = (array) DB::table('companies')->find($id);

        $this->postWebhook('company.activated', ['company' => ['id' => 40]])
            ->assertOk()
            ->assertExactJson([
                'status' => 'ok',
                'action' => 'company.activated',
                'skipped' => true,
                'reason' => 'no_status_column',
            ]);

        $this->assertSame($before, (array) DB::table('companies')->find($id));
    }

    public function test_a_company_with_a_status_column_becomes_active(): void
    {
        Schema::table('companies', function (Blueprint $table): void {
            $table->string('status')->default('trial');
        });

        $id = $this->company(41);

        $this->postWebhook('company.activated', ['company' => ['id' => 41]])
            ->assertOk()
            ->assertExactJson(['status' => 'ok', 'action' => 'company.activated']);

        $this->assertSame('active', DB::table('companies')->where('id', $id)->value('status'));
    }

    public function test_a_company_matched_by_legacy_tenant_id_becomes_active(): void
    {
        Schema::table('companies', function (Blueprint $table): void {
            $table->string('status')->default('trial');
        });

        $id = (int) DB::table('companies')->insertGetId(['name' => 'Legacy agency', 'core_tenant_id' => 'T-9']);

        $this->postWebhook('company.activated', ['company' => ['id' => 42, 'legacy_tenant_id' => 'T-9']])->assertOk();

        $this->assertSame('active', DB::table('companies')->where('id', $id)->value('status'));
    }

    public function test_an_unknown_company_is_acknowledged(): void
    {
        $this->postWebhook('company.activated', ['company' => ['id' => 999]])
            ->assertOk()
            ->assertExactJson(['status' => 'ok', 'action' => 'company.activated']);

        $this->assertSame(0, DB::table('companies')->count());
    }

    public function test_a_bad_signature_is_still_rejected(): void
    {
        $this->company(43);

        $this->call('POST', '/api/sso/provision', [], [], [], [
            'HTTP_X-SSO-Signature' => 'bogus',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], json_encode(['event' => 'company.activated', 'company' => ['id' => 43]]))->assertForbidden();
    }

    public function test_company_updated_without_a_timezone_column_still_renames(): void
    {
        Schema::table('companies', function (Blueprint $table): void {
            $table->dropColumn('timezone');
        });

        $id = $this->company(44);

        $this->postWebhook('company.updated', ['company' => ['id' => 44, 'name' => 'Renamed', 'timezone' => 'America/Chicago']])
            ->assertOk()
            ->assertExactJson(['status' => 'ok', 'action' => 'company.updated']);

        $this->assertSame('Renamed', DB::table('companies')->where('id', $id)->value('name'));
    }

    public function test_a_company_with_an_is_live_column_becomes_live(): void
    {
        $this->addIsLiveColumn();

        $id = $this->company(50);

        $this->postWebhook('company.activated', ['company' => ['id' => 50]])
            ->assertOk()
            ->assertExactJson(['status' => 'ok', 'action' => 'company.activated']);

        $this->assertTrue((bool) DB::table('companies')->where('id', $id)->value('is_live'));
    }

    public function test_status_and_is_live_are_set_in_one_save(): void
    {
        Schema::table('companies', function (Blueprint $table): void {
            $table->string('status')->default('trial');
        });
        $this->addIsLiveColumn();

        $id = $this->company(51);

        $updates = $this->countCompanyUpdates(fn () => $this->postWebhook('company.activated', ['company' => ['id' => 51]])->assertOk());

        $row = DB::table('companies')->where('id', $id)->first();
        $this->assertSame('active', $row->status);
        $this->assertTrue((bool) $row->is_live);
        $this->assertSame(1, $updates);
    }

    public function test_an_already_live_company_is_not_written(): void
    {
        Schema::table('companies', function (Blueprint $table): void {
            $table->string('status')->default('trial');
        });
        $this->addIsLiveColumn();

        $id = $this->company(52);
        DB::table('companies')->where('id', $id)->update(['status' => 'active', 'is_live' => true]);

        $updates = $this->countCompanyUpdates(fn () => $this->postWebhook('company.activated', ['company' => ['id' => 52]])
            ->assertOk()
            ->assertExactJson(['status' => 'ok', 'action' => 'company.activated']));

        $this->assertSame(0, $updates);
    }

    public function test_is_live_is_set_when_status_is_already_active(): void
    {
        Schema::table('companies', function (Blueprint $table): void {
            $table->string('status')->default('active');
        });
        $this->addIsLiveColumn();

        $id = $this->company(53);

        $this->postWebhook('company.activated', ['company' => ['id' => 53]])->assertOk();

        $this->assertTrue((bool) DB::table('companies')->where('id', $id)->value('is_live'));
    }

    public function test_redelivery_keeps_the_company_live(): void
    {
        $this->addIsLiveColumn();

        $id = $this->company(54);

        $this->postWebhook('company.activated', ['company' => ['id' => 54]])->assertOk();
        $this->postWebhook('company.activated', ['company' => ['id' => 54]])->assertOk();

        $this->assertTrue((bool) DB::table('companies')->where('id', $id)->value('is_live'));
    }

    public function test_an_unknown_company_with_an_is_live_column_is_acknowledged(): void
    {
        $this->addIsLiveColumn();

        $this->postWebhook('company.activated', ['company' => ['id' => 998]])
            ->assertOk()
            ->assertExactJson(['status' => 'ok', 'action' => 'company.activated']);

        $this->assertSame(0, DB::table('companies')->count());
    }

    public function test_trial_seed_creates_a_company_on_a_table_without_is_live(): void
    {
        $this->assertFalse(Schema::hasColumn('companies', 'is_live'));

        $this->postWebhook('trial.seed_data', ['company' => ['id' => 45, 'name' => 'Trial agency']])->assertOk();

        $this->assertSame(1, DB::table('companies')->where('sso_company_id', '45')->count());
    }

    private function addIsLiveColumn(): void
    {
        Schema::table('companies', function (Blueprint $table): void {
            $table->boolean('is_live')->default(false);
        });
    }

    private function countCompanyUpdates(callable $callback): int
    {
        $updates = 0;

        DB::listen(function ($query) use (&$updates): void {
            if (preg_match('/^update\s+"?companies"?/i', $query->sql) === 1) {
                $updates++;
            }
        });

        $callback();

        return $updates;
    }
}

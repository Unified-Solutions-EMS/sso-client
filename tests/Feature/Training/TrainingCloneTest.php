<?php

declare(strict_types=1);

namespace Unified\SsoClient\Tests\Feature\Training;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Unified\SsoClient\Security\Jobs\SendSecurityEventToUnified;
use Unified\SsoClient\Tests\Fixtures\Training\StubTrainingCloner;
use Unified\SsoClient\Training\Contracts\TrainingCloner;
use Unified\SsoClient\Training\Jobs\CloneTrainingAccount;
use Unified\SsoClient\Training\TrainingAccounts;

/**
 * `training.clone` (DEV-415): SSO asks an app to copy the main agency's setup
 * into its training account. Confirmed with SSO first (fail closed), copies
 * only what the app's allow list names, never writes to the main agency, and
 * a second run adds nothing it already copied.
 */
class TrainingCloneTest extends TrainingTestCase
{
    private int $main;

    protected function setUp(): void
    {
        parent::setUp();

        $this->main = $this->agency(216, name: 'Advantage Care EMS');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('queue.default', 'sync');
        $app['config']->set('security.enabled', true);
        $app['config']->set('security.token', 'core-key');
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        Schema::create('divisions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('name');
            $table->string('sso_division_id')->nullable();
        });

        Schema::create('stations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('name');
            $table->string('number')->nullable();
            $table->unsignedBigInteger('division_id')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('station_phones', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('station_id');
            $table->string('phone');
        });

        // A child table that keeps a company column of its own.
        Schema::create('station_notes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('station_id');
            $table->unsignedBigInteger('company_id');
            $table->string('note');
        });

        Schema::create('units', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('name');
            $table->unsignedBigInteger('station_id')->nullable();
            $table->text('settings')->nullable();
        });

        Schema::create('templates', function (Blueprint $table): void {
            $table->uuid('uuid')->primary();
            $table->unsignedBigInteger('company_id');
            $table->string('title');
        });

        Schema::create('incidents', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('patient_name');
        });
    }

    private function bindCloner(): void
    {
        $this->app->bind(TrainingCloner::class, StubTrainingCloner::class);
    }

    private function fakeSso(?int $trainingFor = 216, int $status = 200, ?int $companyId = 350): void
    {
        Http::fake([
            'sso.test/api/internal/companies/*/training-link' => Http::response(['company_id' => $companyId, 'training_for_company_id' => $trainingFor], $status),
            'sso.test/api/internal/companies/*/training-clone-status' => Http::response(['ok' => true]),
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function postClone(int $training = 350, int $main = 216, array $extra = []): TestResponse
    {
        return $this->postWebhook('training.clone', [
            'clone_id' => 'clone-1',
            'company' => ['id' => $training, 'name' => 'Advantage Care Training'],
            'main_company' => ['id' => $main, 'name' => 'Advantage Care EMS'],
        ] + $extra);
    }

    private function seedMain(): void
    {
        $division = DB::table('divisions')->insertGetId(['company_id' => $this->main, 'name' => 'North', 'sso_division_id' => '501']);
        $station = DB::table('stations')->insertGetId(['company_id' => $this->main, 'name' => 'Station 1', 'number' => '1', 'division_id' => $division, 'active' => true]);
        DB::table('stations')->insert(['company_id' => $this->main, 'name' => 'Closed station', 'number' => '9', 'active' => false]);
        DB::table('station_phones')->insert(['station_id' => $station, 'phone' => '555-0101']);
        DB::table('station_notes')->insert(['station_id' => $station, 'company_id' => $this->main, 'note' => 'Bay door sticks']);
        DB::table('units')->insert(['company_id' => $this->main, 'name' => 'Medic 1', 'station_id' => $station, 'settings' => json_encode(['home_station_id' => $station, 'color' => 'red'])]);
        DB::table('units')->insert(['company_id' => $this->main, 'name' => 'Orphan unit', 'station_id' => 999999]);
        DB::table('templates')->insert(['uuid' => 'main-template-1', 'company_id' => $this->main, 'title' => 'Cardiac arrest']);
        DB::table('incidents')->insert(['company_id' => $this->main, 'patient_name' => 'Real Patient']);
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function mainSnapshot(): array
    {
        $snapshot = [];

        foreach (['divisions', 'stations', 'station_notes', 'units', 'templates', 'incidents'] as $table) {
            $snapshot[$table] = DB::table($table)->where('company_id', $this->main)->orderBy(DB::raw('1'))->get()->map(fn ($r): array => (array) $r)->all();
        }

        $snapshot['station_phones'] = DB::table('station_phones')
            ->whereIn('station_id', DB::table('stations')->where('company_id', $this->main)->pluck('id'))
            ->orderBy('id')->get()->map(fn ($r): array => (array) $r)->all();

        return $snapshot;
    }

    public function test_an_app_without_a_cloner_answers_not_supported_and_copies_nothing(): void
    {
        $this->seedMain();
        Http::fake();

        $this->postClone()->assertOk()->assertExactJson(['status' => 'ok', 'action' => 'training.clone', 'clone_status' => 'not_supported']);

        Http::assertNothingSent();
        $this->assertNull(DB::table('companies')->where('sso_company_id', '350')->first());
        $this->assertSame(1, DB::table('stations')->where('company_id', $this->main)->where('active', true)->count());
        $this->assertSame(0, DB::table('sso_training_clone_rows')->count());
    }

    public function test_the_clone_copies_only_what_the_plan_names_into_the_training_account(): void
    {
        $this->bindCloner();
        $this->fakeSso();
        $this->seedMain();
        $before = $this->mainSnapshot();

        $this->postClone()->assertOk();
        $training = (int) DB::table('companies')->where('sso_company_id', '350')->value('id');

        // No division copy to point at (SSO sent no id map): null, by the plan's rule.
        $station = DB::table('stations')->where('company_id', $training)->first();
        $this->assertNotNull($station);
        $this->assertSame('Station 1', $station->name);
        $this->assertNull($station->division_id);
        $this->assertSame('216', $this->linkOf(350), 'The confirmed link is stored on the training account.');

        $this->assertSame($before, $this->mainSnapshot(), 'The main agency is never written.');
        $this->assertSame(1, DB::table('stations')->where('company_id', $training)->count(), 'Filtered rows are not copied.');
        $this->assertSame(['555-0101'], DB::table('station_phones')->where('station_id', $station->id)->pluck('phone')->all());

        $note = DB::table('station_notes')->where('station_id', $station->id)->first();
        $this->assertSame('Bay door sticks', $note->note);
        $this->assertSame($training, (int) $note->company_id, 'A child table\'s own company column carries the training account.');
        $this->assertSame(1, DB::table('station_notes')->where('company_id', $this->main)->count());

        $unit = DB::table('units')->where('company_id', $training)->first();
        $this->assertSame('Medic 1', $unit->name);
        $this->assertSame($station->id, (int) $unit->station_id);
        $this->assertSame(['home_station_id' => (string) $station->id, 'color' => 'red'], json_decode($unit->settings, true));
        $this->assertSame(1, DB::table('units')->where('company_id', $training)->count(), 'A row pointing at nothing copied is left out.');

        $template = DB::table('templates')->where('company_id', $training)->first();
        $this->assertSame('Cardiac arrest', $template->title);
        $this->assertNotSame('main-template-1', $template->uuid);

        $this->assertSame(0, DB::table('incidents')->where('company_id', $training)->count(), 'Charts are never copied.');

        Http::assertSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/api/internal/companies/350/training-clone-status')
            && $request['status'] === 'cloned'
            && $request['clone_id'] === 'clone-1'
            && $request['app_slug'] === 'testapp'
            && $request['counts']['stations'] === ['copied' => 1, 'already_copied' => 0, 'left_out' => 0]);
    }

    public function test_running_the_same_clone_twice_creates_no_duplicates(): void
    {
        $this->bindCloner();
        $this->fakeSso();
        $this->seedMain();

        $this->postClone()->assertOk()->assertJson(['clone_status' => 'pending', 'clone_repeatable' => true]);
        $training = (int) DB::table('companies')->where('sso_company_id', '350')->value('id');
        $counts = fn (): array => array_map(fn (string $t): int => DB::table($t)->where('company_id', $training)->count(), ['stations' => 'stations', 'units' => 'units', 'templates' => 'templates']);
        $first = $counts();
        $phones = DB::table('station_phones')->count();

        $this->postClone()->assertOk();

        $this->assertSame($first, $counts());
        $this->assertSame($phones, DB::table('station_phones')->count());

        // Something new at the main agency is added by the next run, once.
        DB::table('stations')->insert(['company_id' => $this->main, 'name' => 'Station 2', 'number' => '2', 'active' => true]);
        $this->postClone()->assertOk();
        $this->postClone()->assertOk();
        $this->assertSame(['Station 1', 'Station 2'], DB::table('stations')->where('company_id', $training)->orderBy('id')->pluck('name')->all());
    }

    public function test_a_mirrored_list_is_pointed_at_the_training_accounts_own_row(): void
    {
        $this->bindCloner();
        $this->fakeSso();
        $this->seedMain();
        $training = $this->agency(350, trainingFor: 216);
        $trainingDivision = DB::table('divisions')->insertGetId(['company_id' => $training, 'name' => 'North', 'sso_division_id' => '601']);

        $this->postClone(extra: ['sso_id_map' => ['divisions' => ['501' => '601']]])->assertOk();

        $this->assertSame($trainingDivision, (int) DB::table('stations')->where('company_id', $training)->value('division_id'));
    }

    /**
     * @return array<string, array{\Closure(): void, string}>
     */
    public static function unconfirmed(): array
    {
        return [
            'linked to another agency' => [fn () => Http::fake(['*' => Http::response(['company_id' => 350, 'training_for_company_id' => 999])]), 'not_a_training_account_of_main'],
            'not a training account' => [fn () => Http::fake(['*' => Http::response(['company_id' => 350, 'training_for_company_id' => null])]), 'not_a_training_account_of_main'],
            'an answer about another company' => [fn () => Http::fake(['*' => Http::response(['company_id' => 351, 'training_for_company_id' => 216])]), 'not_a_training_account_of_main'],
            'an error answer' => [fn () => Http::fake(['*' => Http::response([], 500)]), 'sso_unreachable'],
            'an endpoint SSO does not have yet' => [fn () => Http::fake(['*' => Http::response([], 404)]), 'sso_unreachable'],
            'SSO unreachable' => [fn () => Http::fake(['*' => fn () => throw new ConnectionException('down')]), 'sso_unreachable'],
            'not configured' => [fn () => config(['app.core_api_key' => null]), 'sso_not_configured'],
        ];
    }

    /**
     * @param  \Closure(): void  $arrange
     */
    #[DataProvider('unconfirmed')]
    public function test_a_clone_sso_does_not_confirm_is_refused_and_touches_nothing(\Closure $arrange, string $reason): void
    {
        $this->bindCloner();
        $arrange();
        $this->seedMain();
        $training = $this->agency(350);
        Bus::fake([SendSecurityEventToUnified::class, CloneTrainingAccount::class]);

        $this->postClone()->assertOk()->assertExactJson([
            'status' => 'refused',
            'action' => 'training.clone',
            'clone_status' => 'refused',
            'reason' => $reason,
        ]);

        Bus::assertNotDispatched(CloneTrainingAccount::class);
        Bus::assertDispatched(SendSecurityEventToUnified::class, fn (SendSecurityEventToUnified $job): bool => $job->payload['event'] === 'training.clone_blocked'
            && $job->payload['context']['reason'] === $reason);
        $this->assertNull($this->linkOf(350));
        $this->assertSame(0, DB::table('stations')->where('company_id', $training)->count());
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function badPayloads(): array
    {
        return [
            'no main agency' => [['company' => ['id' => 350]], 'invalid_payload'],
            'no training account' => [['main_company' => ['id' => 216]], 'invalid_payload'],
            'not ids' => [['company' => ['id' => 'abc'], 'main_company' => ['id' => 216]], 'invalid_payload'],
            'the same company twice' => [['company' => ['id' => 216], 'main_company' => ['id' => 216]], 'same_company'],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('badPayloads')]
    public function test_a_malformed_clone_is_refused_before_anything(array $payload, string $reason): void
    {
        $this->bindCloner();
        Http::fake();

        $this->postWebhook('training.clone', $payload)->assertOk()->assertJson(['clone_status' => 'refused', 'reason' => $reason]);

        Http::assertNothingSent();
    }

    public function test_a_main_agency_this_app_does_not_have_is_skipped(): void
    {
        $this->bindCloner();
        Http::fake(['*' => Http::response(['company_id' => 350, 'training_for_company_id' => 217])]);

        $this->postClone(main: 217)->assertOk()->assertExactJson([
            'status' => 'ok', 'action' => 'training.clone', 'clone_status' => 'skipped', 'reason' => 'main_company_not_found',
        ]);

        $this->assertNull(DB::table('companies')->where('sso_company_id', '350')->first());
    }

    public function test_a_main_agency_this_app_holds_as_a_training_account_is_refused(): void
    {
        $this->bindCloner();
        $this->fakeSso();
        DB::table('companies')->where('id', $this->main)->update([TrainingAccounts::COLUMN => '1']);

        $this->postClone()->assertOk()->assertJson(['clone_status' => 'refused', 'reason' => 'main_is_training_account']);
    }

    public function test_a_link_changed_before_the_copy_runs_copies_nothing(): void
    {
        $this->bindCloner();
        $this->fakeSso();
        $this->seedMain();
        $training = $this->agency(350, trainingFor: 216);
        Bus::fake([CloneTrainingAccount::class]);

        $this->postClone()->assertOk()->assertJson(['clone_status' => 'pending']);

        DB::table('companies')->where('id', $training)->update([TrainingAccounts::COLUMN => null]);

        Bus::assertDispatched(CloneTrainingAccount::class, function (CloneTrainingAccount $job): bool {
            app()->call([$job, 'handle']);

            return true;
        });

        $this->assertSame(0, DB::table('stations')->where('company_id', $training)->count());
        Http::assertSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/training-clone-status')
            && $request['status'] === 'failed' && $request['reason'] === 'link_changed');
    }

    public function test_the_main_agency_is_identical_after_two_runs_and_a_new_row(): void
    {
        $this->bindCloner();
        $this->fakeSso();
        $this->seedMain();
        $before = $this->mainSnapshot();

        $this->postClone()->assertOk();
        DB::table('stations')->insert(['company_id' => $this->main, 'name' => 'Station 2', 'number' => '2', 'active' => true]);
        $before = $this->mainSnapshot();
        $this->postClone()->assertOk();

        $this->assertSame($before, $this->mainSnapshot());
        $this->assertSame(0, DB::table('station_notes')->where('company_id', '!=', $this->main)->whereIn('station_id', DB::table('stations')->where('company_id', $this->main)->pluck('id'))->count(), 'No copy hangs off a main-agency row.');
    }
}

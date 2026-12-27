<?php

namespace Unified\SsoClient\Tests\Feature\MasterData\CodeLists;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Illuminate\Testing\TestResponse;
use Unified\SsoClient\MasterData\MasterDataRegistry;
use Unified\SsoClient\MasterData\Medications\MedicationCatalog;
use Unified\SsoClient\MasterData\Procedures\ProcedureCatalog;

/**
 * `states` on medication and procedure rows (SSO DEV-835): each reporting
 * state's own levels, sent only for an agency that reports to several.
 */
class CodeListStateLevelsTest extends CodeListsTestCase
{
    private const MIGRATION = '2026_12_27_110100_add_states_to_code_list_mirrors.php';

    private int $companyId;

    private int $newYork;

    private int $vermont;

    protected function setUp(): void
    {
        parent::setUp();

        $this->migration()->up();
        $this->companyId = $this->company(70);
        $this->newYork = $this->configuration($this->companyId, self::NY, []);
        $this->vermont = $this->configuration($this->companyId, self::VT, []);
    }

    private function migration(): object
    {
        return require __DIR__.'/../../../../database/master-data/'.self::MIGRATION;
    }

    /**
     * @param  list<string>  $levels
     * @return array<string, mixed>
     */
    private function state(string $fips, bool $isHome, array $levels): array
    {
        return ['state' => $fips, 'is_home' => $isHome, 'levels' => $levels, 'member_levels' => array_map(fn (string $level): string => "m{$level}", $levels), 'is_chartable' => $levels !== []];
    }

    /**
     * @param  list<array<string, mixed>>  $records
     */
    private function batch(array $records, string $entity = 'medication'): TestResponse
    {
        return $this->postWebhook("{$entity}.batch_updated", ['company' => ['id' => 70], "{$entity}s" => $records])->assertOk();
    }

    /**
     * @return array<string, mixed>
     */
    private function fentanyl(array $overrides = []): array
    {
        return $this->medicationRecord(901, '4337', 'Fentanyl', [self::AEMT, self::PARAMEDIC], $overrides);
    }

    private function storedStates(): ?string
    {
        return DB::table('sso_medications')->where('sso_medication_id', 901)->value('states');
    }

    public function test_a_row_with_states_is_read_per_state(): void
    {
        $states = [$this->state(self::NY, true, [self::AEMT, self::PARAMEDIC]), $this->state(self::VT, false, [self::PARAMEDIC])];

        $this->postWebhook('medication.created', ['company' => ['id' => 70], 'medication' => $this->fentanyl(['states' => $states])])
            ->assertOk()->assertJson(['result' => 'created']);

        $this->assertSame($states, MedicationCatalog::usableForCompany($this->companyId)[0]['states']);
        $this->assertSame([self::AEMT, self::PARAMEDIC], MedicationCatalog::chartableForCompany($this->companyId)[0]['levels']);

        $vermont = MedicationCatalog::chartableForCompany($this->companyId, self::VT);
        $this->assertSame([self::PARAMEDIC], $vermont[0]['levels']);
        $this->assertSame(['m'.self::PARAMEDIC], $vermont[0]['member_levels']);
        $this->assertSame([], MedicationCatalog::chartableForCompany($this->companyId, '47'));

        $this->assertSame([self::AEMT => ['4337' => 'Fentanyl'], self::PARAMEDIC => ['4337' => 'Fentanyl']], $this->medicationTree($this->newYork));
        $this->assertSame([self::PARAMEDIC => ['4337' => 'Fentanyl']], $this->medicationTree($this->vermont));
    }

    public function test_a_state_without_levels_is_stock_only_there(): void
    {
        $this->batch([$this->fentanyl(['states' => [$this->state(self::NY, true, []), $this->state(self::VT, false, [self::PARAMEDIC])], 'levels' => []])]);

        $this->assertSame([], MedicationCatalog::chartableForCompany($this->companyId, self::NY));
        $this->assertSame(['4337'], array_column(MedicationCatalog::chartableForCompany($this->companyId, self::VT), 'code'));
    }

    public function test_the_same_updated_at_with_other_states_is_applied_and_projected(): void
    {
        $this->batch([$this->fentanyl()])->assertJson(['counts' => ['created' => 1]]);
        $this->assertNull($this->storedStates());

        // A second state is added: SSO resends the row, updated_at unmoved.
        $two = ['states' => [$this->state(self::NY, true, [self::AEMT, self::PARAMEDIC]), $this->state(self::VT, false, [self::PARAMEDIC])]];
        $this->batch([$this->fentanyl($two)])->assertJson(['counts' => ['updated' => 1, 'stale' => 0]]);
        $this->assertSame([self::PARAMEDIC => ['4337' => 'Fentanyl']], $this->medicationTree($this->vermont));
        $this->batch([$this->fentanyl($two)])->assertJson(['counts' => ['updated' => 0, 'unchanged' => 1]]);

        // The home state moves.
        $moved = ['states' => [$this->state(self::VT, true, [self::PARAMEDIC]), $this->state(self::NY, false, [self::AEMT, self::PARAMEDIC])], 'levels' => [self::PARAMEDIC]];
        $this->batch([$this->fentanyl($moved)])->assertJson(['counts' => ['updated' => 1, 'stale' => 0]]);
        $this->assertSame([self::VT, self::NY], array_column(MedicationCatalog::usableForCompany($this->companyId)[0]['states'], 'state'));

        // Back to one state: no key, so one set of levels again.
        $this->batch([$this->fentanyl()])->assertJson(['counts' => ['updated' => 1, 'stale' => 0]]);
        $this->assertNull($this->storedStates());
        $this->assertArrayNotHasKey('states', MedicationCatalog::usableForCompany($this->companyId)[0]);
        $this->assertSame([self::AEMT => ['4337' => 'Fentanyl'], self::PARAMEDIC => ['4337' => 'Fentanyl']], $this->medicationTree($this->vermont));
    }

    public function test_an_older_delivery_never_replaces_the_states(): void
    {
        $this->batch([$this->fentanyl(['states' => [$this->state(self::NY, true, [self::PARAMEDIC])], 'updated_at' => '2026-10-11T13:00:00+00:00'])]);
        $stored = $this->storedStates();

        $this->batch([$this->fentanyl()])->assertJson(['counts' => ['stale' => 1]]);

        $this->assertSame($stored, $this->storedStates());
    }

    public function test_reported_in_no_state_is_not_the_same_as_one_set_of_levels(): void
    {
        $this->batch([$this->fentanyl(['states' => [], 'only_states' => ['47']])]);

        $this->assertSame('[]', $this->storedStates());
        $this->assertSame([], MedicationCatalog::usableForCompany($this->companyId)[0]['states']);
        $this->assertSame([], MedicationCatalog::chartableForCompany($this->companyId, self::NY));
        $this->assertCount(1, MedicationCatalog::chartableForCompany($this->companyId));
    }

    public function test_procedures_follow_the_same_rule_on_a_resync(): void
    {
        $record = $this->procedureRecord(951, '268400002', 'ECG, 12 lead', [self::EMT, self::PARAMEDIC], [
            'states' => [$this->state(self::NY, true, [self::EMT, self::PARAMEDIC]), $this->state(self::VT, false, [self::PARAMEDIC])],
        ]);

        app(MasterDataRegistry::class)->mirror('procedures')->resync($this->companyId, ['procedures' => [$record]]);

        $this->assertSame([self::PARAMEDIC], ProcedureCatalog::chartableForCompany($this->companyId, self::VT)[0]['levels']);
        $this->assertSame([self::EMT, self::PARAMEDIC], ProcedureCatalog::chartableForCompany($this->companyId, self::NY)[0]['levels']);
    }

    public function test_a_one_state_agency_has_the_same_rows_and_items_with_and_without_the_column(): void
    {
        $read = function (): array {
            DB::table('sso_medications')->delete();
            $this->batch([$this->fentanyl(), $this->medicationRecord(902, '237648', 'Glucose', [self::EMT], ['only_states' => [self::NY]])]);
            $without = fn (array $row): array => array_diff_key($row, ['id' => 0, 'states' => 0, 'created_at' => 0, 'updated_at' => 0]);

            return [
                DB::table('sso_medications')->orderBy('sso_medication_id')->get()->map(fn (object $row): array => $without((array) $row))->all(),
                array_map(fn (array $item): array => array_diff_key($item, ['id' => 0]), MedicationCatalog::usableForCompany($this->companyId)),
                array_column(MedicationCatalog::chartableForCompany($this->companyId), 'code'),
                array_column(MedicationCatalog::chartableForCompany($this->companyId, self::NY), 'code'),
                array_column(MedicationCatalog::chartableForCompany($this->companyId, self::VT), 'code'),
                $this->medicationTree($this->newYork),
                $this->medicationTree($this->vermont),
            ];
        };

        $with = $read();
        $this->migration()->down();
        $without = $read();

        $this->assertSame($without, $with);
        $this->assertSame([['4337', '237648'], ['4337', '237648'], ['4337']], array_slice($with, 2, 3));
        $this->assertSame([], array_filter($with[1], fn (array $item): bool => array_key_exists('states', $item)));
    }

    public function test_an_app_without_the_column_ignores_the_key(): void
    {
        $this->migration()->down();
        $states = [$this->state(self::NY, true, [self::AEMT, self::PARAMEDIC]), $this->state(self::VT, false, [self::PARAMEDIC])];

        $this->batch([$this->fentanyl(['states' => $states])])->assertJson(['counts' => ['created' => 1]]);
        $this->batch([$this->fentanyl()])->assertJson(['counts' => ['unchanged' => 1]]);

        $this->assertArrayNotHasKey('states', MedicationCatalog::usableForCompany($this->companyId)[0]);
        $this->assertSame([self::AEMT, self::PARAMEDIC], MedicationCatalog::chartableForCompany($this->companyId, self::VT)[0]['levels']);
        $this->assertSame([self::AEMT => ['4337' => 'Fentanyl'], self::PARAMEDIC => ['4337' => 'Fentanyl']], $this->medicationTree($this->vermont));
    }

    public function test_the_migration_runs_twice_skips_a_missing_table_and_has_its_tags(): void
    {
        $this->migration()->up();
        $this->assertTrue(Schema::hasColumns('sso_medications', ['states']) && Schema::hasColumns('sso_procedures', ['states']));

        Schema::drop('sso_procedures');
        $this->migration()->up();
        $this->assertFalse(Schema::hasTable('sso_procedures'));

        foreach (['sso-master-data-code-list-states', 'sso-master-data-medications', 'sso-master-data-procedures'] as $tag) {
            $this->assertContains(self::MIGRATION, array_map('basename', ServiceProvider::pathsToPublish(null, $tag)));
        }
    }
}

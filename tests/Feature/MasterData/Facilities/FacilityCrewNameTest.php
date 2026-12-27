<?php

namespace Unified\SsoClient\Tests\Feature\MasterData\Facilities;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use Unified\SsoClient\MasterData\Facilities\FacilityCatalog;
use Unified\SsoClient\MasterData\Facilities\FacilityCrewName;
use Unified\SsoClient\MasterData\Facilities\FacilityMirror;

/**
 * SSO's "Name crews see" (`display_name`, DEV-834) on the standard
 * `facilities` table, and the one rule for which name a screen shows.
 */
class FacilityCrewNameTest extends FacilitiesTestCase
{
    protected string $shape = 'standard';

    private const MIGRATION = '2026_12_27_110000_add_sso_display_name_to_facilities_mirror.php';

    private int $companyId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->migration()->up();
        $this->companyId = $this->company(70);
    }

    private function migration(): object
    {
        return require __DIR__.'/../../../../database/master-data/'.self::MIGRATION;
    }

    private function send(array $overrides): string
    {
        return (string) $this->deliver('facility.updated', 70, $this->facilityRecord(601, 'Example Regional', $overrides))->assertOk()->json('result');
    }

    private function stored(): ?string
    {
        return $this->mirrored(601)->sso_display_name;
    }

    public function test_the_name_is_stored_cleared_by_null_and_kept_without_the_key(): void
    {
        $this->assertSame('created', $this->send(['display_name' => 'Regional ER']));
        $this->assertSame('Regional ER', $this->stored());
        $this->assertSame('Example Regional', $this->mirrored(601)->name);

        $this->assertSame('unchanged', $this->send([]), 'An SSO that does not send the key changes nothing.');
        $this->assertSame('updated', $this->send(['fax' => '+15185550100', 'updated_at' => '2026-10-11T13:00:00+00:00']));
        $this->assertSame('Regional ER', $this->stored());

        $this->assertSame('updated', $this->send(['fax' => '+15185550100', 'display_name' => null, 'updated_at' => '2026-10-11T14:00:00+00:00']));
        $this->assertNull($this->stored());
    }

    public function test_the_first_payload_with_the_key_fills_a_row_whose_updated_at_did_not_move(): void
    {
        $this->send([]);

        $this->assertSame('updated', $this->send(['display_name' => 'Regional ER']));
        $this->assertSame('Regional ER', FacilityCrewName::forRow(FacilityCatalog::usableForCompany($this->companyId)->first()));
    }

    public function test_a_batch_and_a_resync_bring_the_same_name_as_a_single_update(): void
    {
        $record = $this->facilityRecord(601, 'Example Regional', ['display_name' => 'Regional ER']);

        $this->postWebhook('facility.batch_updated', ['company' => ['id' => 70], 'facilities' => [$record]])->assertOk();
        $this->assertSame('Regional ER', $this->stored());

        DB::table('facilities')->update(['sso_display_name' => null]);
        $this->assertSame(1, app(FacilityMirror::class)->resync($this->companyId, ['facilities' => [$record]])['updated']);
        $this->assertSame('Regional ER', $this->stored());
        $this->assertSame(1, app(FacilityMirror::class)->resync($this->companyId, ['facilities' => [$record]])['unchanged']);
    }

    public function test_an_app_without_the_column_ignores_the_key_and_its_own_display_name_is_never_written(): void
    {
        $this->migration()->down();
        Schema::table('facilities', fn ($table) => $table->string('display_name')->nullable());
        $this->send([]);
        DB::table('facilities')->update(['display_name' => 'Ours']);

        $this->assertSame('unchanged', $this->send(['display_name' => 'Regional ER']));
        $this->assertSame('Ours', $this->mirrored(601)->display_name);
        $this->assertSame('Example Regional', FacilityCrewName::forRow($this->mirrored(601)));
    }

    public function test_a_null_name_shows_the_name_of_the_state_the_facility_is_in(): void
    {
        $listed = ['state' => '36', 'code' => 'H1', 'name' => 'Example Regional (NY)', 'status' => 'accepts', 'source' => 'listed'];

        $this->send(['display_name' => null, 'registry' => ['state' => '50', 'code' => 'V1'], 'state_codes' => [$listed]]);
        $this->assertSame('Example Regional (NY)', FacilityCrewName::forRow($this->mirrored(601)));

        $this->assertSame('unchanged', $this->send(['display_name' => null, 'registry' => ['state' => '50', 'code' => 'V1']]), 'No state_codes key keeps the stored ones.');

        $this->send(['display_name' => 'Regional ER', 'registry' => ['state' => '50', 'code' => 'V1'], 'state_codes' => [$listed]]);
        $this->assertSame('Regional ER', FacilityCrewName::forRow($this->mirrored(601)));
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function names(): array
    {
        $entry = ['state' => '47', 'name' => 'Tennessee name', 'source' => 'listed', 'status' => 'accepts'];
        $other = ['registryState' => '51', 'addressState' => '47', 'stateCodes' => [$entry]];

        return [
            'own name wins' => ['Own', ['displayName' => 'Own'] + $other],
            'blank own name counts as none' => ['Tennessee name', ['displayName' => ' '] + $other],
            'from another state, listed here' => ['Tennessee name', $other],
            'state codes as JSON text' => ['Tennessee name', ['stateCodes' => json_encode([$entry])] + $other],
            'no address state uses the home state' => ['Tennessee name', ['addressState' => null, 'homeState' => '47'] + $other],
            'no address state and no home state' => ['Name', ['addressState' => null] + $other],
            'from the state it is in' => ['Name', ['registryState' => '47'] + $other],
            'from no list' => ['Name', ['registryState' => null] + $other],
            'own code, not listed' => ['Name', ['stateCodes' => [['source' => 'own_code'] + $entry]] + $other],
            'listed but not accepted' => ['Name', ['stateCodes' => [['status' => 'not_accepted'] + $entry]] + $other],
            'only another state lists it' => ['Name', ['stateCodes' => [['state' => '37'] + $entry]] + $other],
            'listed without a name' => ['Name', ['stateCodes' => [['name' => null] + $entry]] + $other],
            'no state codes' => ['Name', ['stateCodes' => null] + $other],
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    #[DataProvider('names')]
    public function test_which_name_shows(string $expected, array $arguments): void
    {
        $this->assertSame($expected, FacilityCrewName::resolve(...(['name' => 'Name'] + $arguments + ['displayName' => null])));
    }

    public function test_the_push_never_sends_the_name_or_the_state_codes(): void
    {
        $this->localFacility($this->companyId, 'Clinic', ['sso_display_name' => 'Ours', 'state_codes' => '[{"state":"36"}]', 'fax' => '+15185550100']);

        $payload = app(FacilityMirror::class)->buildImportPayload($this->companyId)['payload']['facilities'][0];

        $this->assertSame(['local_id', 'name', 'is_active', 'fax'], array_keys($payload));
    }

    public function test_the_migration_runs_twice_leaves_other_tables_alone_and_has_its_tags(): void
    {
        $this->migration()->up();
        $this->assertTrue(Schema::hasColumns('facilities', ['sso_display_name', 'state_codes']));

        foreach (['sso-master-data-facility-display-name', 'sso-master-data-facilities'] as $tag) {
            $this->assertContains(self::MIGRATION, array_map('basename', ServiceProvider::pathsToPublish(null, $tag)));
        }

        Schema::drop('facilities');
        $this->migration()->up();
        $this->assertFalse(Schema::hasTable('facilities'));
    }
}

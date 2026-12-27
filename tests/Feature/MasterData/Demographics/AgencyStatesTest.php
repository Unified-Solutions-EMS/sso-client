<?php

namespace Unified\SsoClient\Tests\Feature\MasterData\Demographics;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Unified\SsoClient\MasterData\Agency\AgencyStates;

/**
 * agency.states (every state an agency reports to) into the opt-in
 * `sso_agency_states` table: the whole set replaces the company's rows, a
 * payload without the key changes nothing, and an app that never published
 * the table is unaffected.
 */
class AgencyStatesTest extends DemographicsTestCase
{
    protected string $entity = 'agency';

    private const TENNESSEE = [
        'state' => '47', 'state_name' => 'Tennessee', 'is_home' => true, 'state_agency_id' => '1111',
        'agency_number' => '1111', 'agency_name' => null, 'custom_values' => [],
    ];

    private const VIRGINIA = [
        'state' => '51', 'state_name' => 'Virginia', 'is_home' => false, 'state_agency_id' => '00222',
        'agency_number' => '00222', 'agency_name' => 'Example Life Saving Crew',
        'custom_values' => ['itAgency.100' => ['value' => 'Y', 'nv' => null]],
    ];

    private const NORTH_CAROLINA = [
        'state' => '37', 'state_name' => 'North Carolina', 'is_home' => false, 'state_agency_id' => null,
        'agency_number' => null, 'agency_name' => null, 'custom_values' => [],
    ];

    private int $companyId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->migrate('agency_states');
        $this->companyId = $this->company(70);
    }

    /**
     * @param  list<array<string, mixed>>|null  $states  null = an SSO that does not send the key
     * @return array<string, mixed>
     */
    private function agency(?array $states, string $time = '12:00:00', int $id = 31): array
    {
        return [
            'id' => $id,
            'state' => '47',
            'state_agency_id' => '1111',
            'agency_number' => '1111',
            'updated_at' => "2026-12-27T{$time}+00:00",
        ] + ($states === null ? [] : ['states' => $states]);
    }

    /**
     * @param  array<string, mixed>  $agency
     */
    private function deliverAgency(array $agency, string $event = 'agency.updated', int $ssoCompanyId = 70): TestResponse
    {
        return $this->deliver($event, $ssoCompanyId, $agency)->assertOk();
    }

    /**
     * @return list<string>
     */
    private function codes(?int $companyId = null): array
    {
        return AgencyStates::forCompany($companyId ?? $this->companyId)->pluck('state')->all();
    }

    public function test_every_state_lands_in_ssos_order_with_its_own_values(): void
    {
        $this->deliverAgency($this->agency([self::TENNESSEE, self::VIRGINIA]), 'agency.created')->assertJson(['result' => 'created']);

        $this->assertSame([self::TENNESSEE, self::VIRGINIA], AgencyStates::forCompany($this->companyId)->all());
        $this->assertSame('1111', DB::table('sso_agency_profiles')->value('state_agency_id'), 'The profile stays the home state\'s.');
    }

    public function test_the_set_is_replaced_by_state_and_an_unchanged_state_is_not_written(): void
    {
        $this->deliverAgency($this->agency([self::TENNESSEE, self::VIRGINIA, self::NORTH_CAROLINA]));
        DB::table(AgencyStates::TABLE)->update(['updated_at' => '2020-01-01 00:00:00']);
        $before = DB::table(AgencyStates::TABLE)->get()->keyBy('state');

        $this->deliverAgency($this->agency([self::TENNESSEE, ['agency_number' => '333'] + self::NORTH_CAROLINA], '13:00:00'));

        $after = DB::table(AgencyStates::TABLE)->get()->keyBy('state');
        $this->assertSame(['47', '37'], $this->codes());
        $this->assertEquals($before['47'], $after['47']);
        $this->assertSame($before['37']->id, $after['37']->id, 'A kept state keeps its row.');
        $this->assertSame('333', $after['37']->agency_number);
        $this->assertSame(1, (int) $after['37']->sort_order);

        $this->deliverAgency($this->agency([['is_home' => true] + self::VIRGINIA, ['is_home' => false] + self::TENNESSEE], '14:00:00'));
        $this->assertSame([['51', true], ['47', false]], AgencyStates::forCompany($this->companyId)->map(fn (array $state): array => [$state['state'], $state['is_home']])->all());

        $this->deliverAgency($this->agency([], '15:00:00'));
        $this->assertSame([], $this->codes());
    }

    public function test_a_payload_without_the_states_key_changes_nothing(): void
    {
        $this->deliverAgency($this->agency([self::TENNESSEE, self::VIRGINIA]));

        $this->deliverAgency(['agency_number' => '9'] + $this->agency(null, '13:00:00'))->assertJson(['result' => 'updated']);
        $this->assertSame('9', DB::table('sso_agency_profiles')->value('agency_number'));

        Http::fake(['sso.test/api/internal/companies/70/agency' => Http::sequence()
            ->push(['company' => ['id' => 70, 'name' => 'Agency 70'], 'agency' => $this->agency(null, '14:00:00')])
            ->push(['company' => ['id' => 70, 'name' => 'Agency 70'], 'agency' => null])]);
        $this->artisan('sso:resync-master-data', ['entity' => 'agency'])->assertSuccessful();
        $this->artisan('sso:resync-master-data', ['entity' => 'agency'])->assertSuccessful();

        $this->assertSame([self::TENNESSEE, self::VIRGINIA], AgencyStates::forCompany($this->companyId)->all());
    }

    public function test_a_stale_delivery_is_ignored_and_one_from_the_same_second_is_not(): void
    {
        $this->deliverAgency($this->agency([self::TENNESSEE, self::VIRGINIA]));

        $this->deliverAgency($this->agency([self::TENNESSEE], '11:00:00'))->assertJson(['status' => 'stale']);
        $this->assertSame(['47', '51'], $this->codes());

        $this->deliverAgency($this->agency([self::TENNESSEE, ['state_agency_id' => '00333'] + self::VIRGINIA]))->assertJson(['result' => 'unchanged']);
        $this->assertSame('00333', AgencyStates::forCompany($this->companyId)[1]['state_agency_id']);
    }

    public function test_a_pending_adoption_waits_for_the_resync_which_brings_the_same_rows_as_a_delivery(): void
    {
        DB::table('sso_agency_profiles')->insert(['company_id' => $this->companyId, 'npi' => 'local npi']);

        $this->deliverAgency($this->agency([self::TENNESSEE, self::VIRGINIA]))->assertJson(['result' => 'linked']);
        $this->deliverAgency($this->agency([self::TENNESSEE, self::VIRGINIA], '13:00:00'))->assertJson(['result' => 'pending']);
        $this->assertSame([], $this->codes());

        Http::fake(['sso.test/api/internal/companies/70/agency' => Http::response([
            'company' => ['id' => 70, 'name' => 'Agency 70'],
            'agency' => $this->agency([self::TENNESSEE, self::VIRGINIA], '13:00:00'),
        ])]);
        $this->artisan('sso:resync-master-data', ['entity' => 'agency'])->assertSuccessful();

        $this->assertSame([self::TENNESSEE, self::VIRGINIA], AgencyStates::forCompany($this->companyId)->all());
    }

    public function test_a_resync_fills_a_table_published_after_the_profile_was_mirrored(): void
    {
        Schema::drop(AgencyStates::TABLE);
        $this->deliverAgency($this->agency([self::TENNESSEE, self::VIRGINIA]))->assertJson(['result' => 'created']);
        $this->assertSame([], $this->codes(), 'Without the table nothing is stored and nothing fails.');

        $this->migrate('agency_states');
        $this->migrate('agency_states');

        Http::fake(['sso.test/api/internal/companies/70/agency' => Http::response([
            'company' => ['id' => 70, 'name' => 'Agency 70'],
            'agency' => $this->agency([self::TENNESSEE, self::VIRGINIA]),
        ])]);
        $this->artisan('sso:resync-master-data', ['entity' => 'agency'])
            ->expectsOutputToContain('created=0 updated=0 linked=0 unchanged=1 deactivated=0')
            ->assertSuccessful();

        $this->assertSame(['47', '51'], $this->codes());
    }

    public function test_another_companys_states_are_never_touched(): void
    {
        $other = $this->company(80);
        $this->deliverAgency($this->agency([self::TENNESSEE, self::VIRGINIA], id: 32), ssoCompanyId: 80);
        $this->deliverAgency($this->agency([self::TENNESSEE, self::VIRGINIA]));

        $this->deliverAgency($this->agency([self::TENNESSEE], '13:00:00'));

        $this->assertSame(['47'], $this->codes());
        $this->assertSame(['47', '51'], $this->codes($other));
    }

    public function test_the_states_are_not_pushed_and_a_disabled_entity_writes_none(): void
    {
        $this->deliverAgency($this->agency([self::TENNESSEE, self::VIRGINIA]));
        config(['sso.master_data.agency' => false]);
        $this->deliverAgency($this->agency([self::TENNESSEE], '13:00:00'))->assertJson(['status' => 'ignored']);
        $this->assertSame(['47', '51'], $this->codes());

        Http::fake(['sso.test/api/internal/companies/70/agency/import' => Http::response(['created' => 0, 'matched' => 1, 'conflicts' => [], 'mapping' => []])]);
        $this->artisan('sso:push-master-data', ['entity' => 'agency', '--company' => '70'])->assertSuccessful();

        Http::assertSent(fn (Request $request): bool => $request['agency']['state_agency_id'] === '1111' && ! array_key_exists('states', $request['agency']));
    }

    #[DataProvider('publishTags')]
    public function test_only_its_own_tag_publishes_the_table(string $tag, bool $published): void
    {
        $files = array_map('basename', array_keys(ServiceProvider::pathsToPublish(null, $tag)));

        $this->assertNotSame([], $files);
        $this->assertSame($published, in_array('2026_12_27_100000_create_agency_states_mirror.php', $files, true));
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function publishTags(): array
    {
        return ['its own tag' => ['sso-master-data-agency-states', true], 'the agency tag' => ['sso-master-data-agency', false]];
    }
}

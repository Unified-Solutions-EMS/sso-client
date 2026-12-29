<?php

declare(strict_types=1);

namespace Unified\SsoClient\Tests\Feature\Staff;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Unified\SsoClient\SsoUserSynchronizer;
use Unified\SsoClient\Staff\UnifiedTeam;
use Unified\SsoClient\Tests\Feature\Training\TrainingTestCase;
use Unified\SsoClient\Tests\Stubs\Models\Company;
use Unified\SsoClient\Tests\Stubs\Models\RoleSyncingUser;

/**
 * DEV-899: every app knows who is Unified staff and which agencies are
 * Unified's own, and leaves Unified team accounts out of an agency's lists
 * of people with one shared call. Membership and access are never touched.
 */
class UnifiedTeamTest extends TrainingTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        UnifiedTeam::flushSchemaCache();
    }

    protected function tearDown(): void
    {
        UnifiedTeam::flushSchemaCache();

        parent::tearDown();
    }

    /** @param  list<string>|null  $staffRoles */
    private function person(string $email, ?array $staffRoles, int ...$companyIds): int
    {
        $id = (int) DB::table('users')->insertGetId([
            'name' => $email,
            'email' => $email,
            'sso_id' => (string) (1000 + DB::table('users')->count()),
            'staff_roles' => $staffRoles === null ? null : json_encode($staffRoles),
        ]);

        $this->member($id, ...$companyIds);

        return $id;
    }

    private function staffRolesOf(string $email): mixed
    {
        $value = DB::table('users')->where('email', $email)->value('staff_roles');

        return $value === null ? null : json_decode((string) $value, true);
    }

    private function isInternal(int $ssoCompanyId): bool
    {
        return (bool) DB::table('companies')->where('sso_company_id', (string) $ssoCompanyId)->value('is_internal');
    }

    /** @return list<string> */
    private function peopleOf(int $companyId): array
    {
        return RoleSyncingUser::query()
            ->whereHas('companies', fn ($q) => $q->where('companies.id', $companyId))
            ->agencyPeople($companyId)
            ->orderBy('email')
            ->pluck('email')
            ->all();
    }

    public function test_the_migration_adds_the_internal_switch_off_by_default(): void
    {
        $this->agency(10);

        $this->assertTrue(Schema::hasColumn('companies', 'is_internal'));
        $this->assertFalse($this->isInternal(10));
    }

    public function test_a_staff_account_synced_by_webhook_is_marked_without_signing_in(): void
    {
        $this->agency(10);

        $this->postWebhook('user.created', [
            'user' => ['id' => 501, 'email' => 'biller@unified-solutions.io', 'first_name' => 'Bea', 'last_name' => 'Biller', 'is_staff' => true, 'staff_roles' => ['billing-ops']],
            'companies' => [['id' => 10, 'name' => 'Agency 10', 'roles' => ['User']]],
        ])->assertOk();

        $this->assertSame(['billing-ops'], $this->staffRolesOf('biller@unified-solutions.io'));
    }

    public function test_a_user_block_settles_everyone_else_as_not_staff_and_clears_a_dropped_role(): void
    {
        $this->agency(10);
        $payload = fn (array $user): array => [
            'user' => ['id' => 502, 'email' => 'medic@agency.test', 'first_name' => 'Mo', 'last_name' => 'Medic'] + $user,
            'companies' => [['id' => 10, 'name' => 'Agency 10', 'roles' => ['User']]],
        ];

        $this->postWebhook('user.created', $payload(['is_staff' => true, 'staff_roles' => ['support']]))->assertOk();
        $this->assertSame(['support'], $this->staffRolesOf('medic@agency.test'));

        $this->postWebhook('user.updated', $payload(['is_staff' => false, 'staff_roles' => []]))->assertOk();
        $this->assertSame([], $this->staffRolesOf('medic@agency.test'));
    }

    public function test_a_user_block_that_does_not_say_leaves_the_stored_roles_alone(): void
    {
        $this->agency(10);
        $this->person('lead@unified-solutions.io', ['global-admin'], 1);
        DB::table('users')->where('email', 'lead@unified-solutions.io')->update(['sso_id' => '503']);

        // An older SSO: the boolean only. It cannot name the roles.
        $this->postWebhook('user.updated', [
            'user' => ['id' => 503, 'email' => 'lead@unified-solutions.io', 'first_name' => 'Lee', 'last_name' => 'Lead', 'is_staff' => true],
            'companies' => [['id' => 10, 'name' => 'Agency 10', 'roles' => ['User']]],
        ])->assertOk();
        $this->assertSame(['global-admin'], $this->staffRolesOf('lead@unified-solutions.io'));

        // No word at all.
        $this->postWebhook('user.updated', [
            'user' => ['id' => 503, 'email' => 'lead@unified-solutions.io', 'first_name' => 'Lee', 'last_name' => 'Lead'],
            'companies' => [['id' => 10, 'name' => 'Agency 10', 'roles' => ['User']]],
        ])->assertOk();
        $this->assertSame(['global-admin'], $this->staffRolesOf('lead@unified-solutions.io'));

        // The boolean alone can still clear the mark.
        $this->postWebhook('user.updated', [
            'user' => ['id' => 503, 'email' => 'lead@unified-solutions.io', 'first_name' => 'Lee', 'last_name' => 'Lead', 'is_staff' => false],
            'companies' => [['id' => 10, 'name' => 'Agency 10', 'roles' => ['User']]],
        ])->assertOk();
        $this->assertSame([], $this->staffRolesOf('lead@unified-solutions.io'));
    }

    public function test_the_staff_role_changed_event_still_writes_the_roles(): void
    {
        $this->person('lead@unified-solutions.io', [], 1);
        DB::table('users')->where('email', 'lead@unified-solutions.io')->update(['sso_id' => '504']);

        $this->postWebhook('user.staff_role_changed', [
            'user' => ['id' => 504, 'email' => 'lead@unified-solutions.io'],
            'staff_roles' => ['liaison'],
        ])->assertOk();

        $this->assertSame(['liaison'], $this->staffRolesOf('lead@unified-solutions.io'));
    }

    public function test_sign_in_mirrors_the_internal_switch_and_keeps_staff_roles_and_membership(): void
    {
        $this->agency(31);

        $signIn = fn (bool $internal) => app(SsoUserSynchronizer::class)->synchronize([
            'user' => ['id' => '505', 'email' => 'biller@unified-solutions.io', 'displayName' => 'Bea Biller'],
            'companies' => [['id' => 31, 'name' => 'Agency 31', 'isInternal' => $internal, 'roles' => ['Admin']]],
            'staffRoles' => ['billing-ops'],
        ]);

        [$user, $company] = $signIn(true);
        $this->assertTrue($this->isInternal(31));
        $this->assertSame(['billing-ops'], $this->staffRolesOf('biller@unified-solutions.io'));
        $this->assertTrue(DB::table('company_user')->where(['user_id' => $user->id, 'company_id' => $company->id])->exists());

        $signIn(false);
        $this->assertFalse($this->isInternal(31));

        // A block without the key leaves the stored value alone.
        DB::table('companies')->where('sso_company_id', '31')->update(['is_internal' => true]);
        app(SsoUserSynchronizer::class)->synchronize([
            'user' => ['id' => '505', 'email' => 'biller@unified-solutions.io', 'displayName' => 'Bea Biller'],
            'companies' => [['id' => 31, 'name' => 'Agency 31', 'roles' => ['Admin']]],
            'staffRoles' => ['billing-ops'],
        ]);
        $this->assertTrue($this->isInternal(31));
    }

    public function test_a_company_created_at_sign_in_gets_the_internal_switch(): void
    {
        app(SsoUserSynchronizer::class)->synchronize([
            'user' => ['id' => '506', 'email' => 'demo@unified-solutions.io', 'displayName' => 'Demo Person'],
            'companies' => [['id' => 77, 'name' => 'Demo Agency', 'isInternal' => true, 'roles' => ['Admin']]],
            'staffRoles' => [],
        ]);

        $this->assertTrue($this->isInternal(77));
    }

    public function test_company_events_mirror_the_internal_switch(): void
    {
        $this->agency(10);

        $this->postWebhook('company.updated', ['company' => ['id' => 10, 'name' => 'Agency 10', 'is_internal' => true]])->assertOk();
        $this->assertTrue($this->isInternal(10));

        $this->postWebhook('company.updated', ['company' => ['id' => 10, 'name' => 'Agency 10']])->assertOk();
        $this->assertTrue($this->isInternal(10), 'A missing key leaves it alone.');

        $this->postWebhook('user.updated', [
            'user' => ['id' => 507, 'email' => 'medic@agency.test', 'first_name' => 'Mo', 'last_name' => 'Medic'],
            'companies' => [['id' => 10, 'name' => 'Agency 10', 'is_internal' => false, 'roles' => ['User']]],
        ])->assertOk();
        $this->assertFalse($this->isInternal(10));
    }

    public function test_agency_people_leaves_out_staff_and_unified_addresses(): void
    {
        $agency = $this->agency(10, name: 'County EMS');

        $this->person('medic@agency.test', [], $agency);
        $this->person('never.synced@agency.test', null, $agency);
        $this->person('support@gmail.com', ['support'], $agency);
        $this->person('new.biller@unified-solutions.io', [], $agency);
        $this->person('Old.Hand@CloudPCR.net', null, $agency);
        $this->person('chief@unified-solutions.io.agency.test', [], $agency);

        $this->assertSame(
            ['chief@unified-solutions.io.agency.test', 'medic@agency.test', 'never.synced@agency.test'],
            $this->peopleOf($agency),
        );
    }

    public function test_an_internal_agency_shows_everyone(): void
    {
        $billing = $this->agency(31, name: 'Unified Billing');
        DB::table('companies')->where('id', $billing)->update(['is_internal' => true]);

        $this->person('biller@unified-solutions.io', ['billing-ops'], $billing);
        $this->person('new.biller@unified-solutions.io', [], $billing);

        $this->assertSame(['biller@unified-solutions.io', 'new.biller@unified-solutions.io'], $this->peopleOf($billing));
        $this->assertSame($this->peopleOf($billing), RoleSyncingUser::query()->agencyPeople(Company::query()->find($billing))->orderBy('email')->pluck('email')->all());

        // No agency named: always left out.
        $this->assertSame([], RoleSyncingUser::query()->agencyPeople(null)->pluck('email')->all());
    }

    public function test_one_person_can_be_asked_directly(): void
    {
        $agency = $this->agency(10);
        $billing = $this->agency(31);
        DB::table('companies')->where('id', $billing)->update(['is_internal' => true]);

        $staff = RoleSyncingUser::query()->find($this->person('biller@gmail.com', ['billing-ops'], $agency, $billing));
        $address = RoleSyncingUser::query()->find($this->person('new@cloudpcr.net', [], $agency));
        $medic = RoleSyncingUser::query()->find($this->person('medic@agency.test', [], $agency));

        $this->assertTrue($staff->isUnifiedTeamAccount());
        $this->assertTrue($staff->isHiddenFromAgencyLists($agency));
        $this->assertFalse($staff->isHiddenFromAgencyLists($billing));
        $this->assertTrue($staff->isStaff());

        $this->assertTrue($address->isUnifiedTeamAccount());
        $this->assertTrue($address->isHiddenFromAgencyLists($agency));
        $this->assertFalse($address->isStaff(), 'An address never makes someone staff for access.');

        $this->assertFalse($medic->isUnifiedTeamAccount());
        $this->assertFalse($medic->isHiddenFromAgencyLists($agency));
    }

    public function test_the_catch_up_marks_clears_and_reports_and_a_second_run_changes_nothing(): void
    {
        $agency = $this->agency(10);
        $this->agency(31);
        DB::table('companies')->where('sso_company_id', '10')->update(['is_internal' => true]);

        $this->person('biller@unified-solutions.io', null, $agency);
        $this->person('left.the.team@gmail.com', ['support'], $agency);
        $this->person('lead@unified-solutions.io', ['global-admin'], $agency);
        $this->person('medic@agency.test', null, $agency);
        DB::table('users')->where('email', 'biller@unified-solutions.io')->update(['sso_id' => '601']);
        DB::table('users')->where('email', 'left.the.team@gmail.com')->update(['sso_id' => '602']);
        DB::table('users')->where('email', 'lead@unified-solutions.io')->update(['sso_id' => '603']);

        Http::fake(['sso.test/api/internal/unified-team' => Http::response([
            'staff' => [
                ['id' => 601, 'email' => 'biller@unified-solutions.io', 'staff_roles' => ['billing-ops']],
                ['id' => 603, 'email' => 'lead@unified-solutions.io', 'staff_roles' => ['global-admin']],
                ['id' => 999, 'email' => 'not.in.this.app@unified-solutions.io', 'staff_roles' => ['support']],
            ],
            'internal_company_ids' => [31],
        ])]);

        $this->artisan('sso:resync-unified-team', ['--dry-run' => true])
            ->expectsOutputToContain('Staff roles: 1 marked, 1 cleared (would change), 1 already right.')
            ->expectsOutputToContain('Internal agencies: 1 set, 1 unset (would change), 0 already right.')
            ->assertSuccessful();
        $this->assertNull($this->staffRolesOf('biller@unified-solutions.io'));
        $this->assertTrue($this->isInternal(10));

        $this->artisan('sso:resync-unified-team')
            ->expectsOutputToContain('Staff roles: 1 marked, 1 cleared (changed), 1 already right.')
            ->expectsOutputToContain('Internal agencies: 1 set, 1 unset (changed), 0 already right.')
            ->assertSuccessful();

        $this->assertSame(['billing-ops'], $this->staffRolesOf('biller@unified-solutions.io'));
        $this->assertSame([], $this->staffRolesOf('left.the.team@gmail.com'));
        $this->assertSame(['global-admin'], $this->staffRolesOf('lead@unified-solutions.io'));
        $this->assertNull($this->staffRolesOf('medic@agency.test'));
        $this->assertFalse($this->isInternal(10));
        $this->assertTrue($this->isInternal(31));
        $this->assertSame(4, DB::table('company_user')->count(), 'Membership is never touched.');

        $this->artisan('sso:resync-unified-team')
            ->expectsOutputToContain('Staff roles: 0 marked, 0 cleared (changed), 2 already right.')
            ->expectsOutputToContain('Internal agencies: 0 set, 0 unset (changed), 2 already right.')
            ->assertSuccessful();
    }

    public function test_the_catch_up_changes_nothing_when_sso_does_not_answer_properly(): void
    {
        $agency = $this->agency(10);
        $this->person('left.the.team@gmail.com', ['support'], $agency);

        Http::fake(['sso.test/api/internal/unified-team' => Http::response(['message' => 'Server Error'], 500)]);
        $this->artisan('sso:resync-unified-team')->assertFailed();

        Http::fake(['sso.test/api/internal/unified-team' => Http::response(['staff' => 'nope'])]);
        $this->artisan('sso:resync-unified-team')->assertFailed();

        $this->assertSame(['support'], $this->staffRolesOf('left.the.team@gmail.com'));
    }
}

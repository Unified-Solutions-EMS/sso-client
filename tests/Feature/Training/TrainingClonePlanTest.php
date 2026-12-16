<?php

declare(strict_types=1);

namespace Unified\SsoClient\Tests\Feature\Training;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use PHPUnit\Framework\AssertionFailedError;
use Unified\SsoClient\Testing\AssertsTrainingClonePlan;
use Unified\SsoClient\Training\Clone\ClonePlan;
use Unified\SsoClient\Training\Clone\CloneTable;

/**
 * The allow list and the shared test every app runs against its own plan:
 * a table with a company column that is in neither list fails it.
 */
class TrainingClonePlanTest extends TrainingTestCase
{
    use AssertsTrainingClonePlan;

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        Schema::create('stations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('name');
        });

        Schema::create('incidents', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
        });

        Schema::create('stations_with_refs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('station_id')->nullable();
            $table->unsignedBigInteger('country_id')->nullable();
            $table->unsignedBigInteger('home_station')->nullable();
            $table->foreign('station_id')->references('id')->on('stations');
            $table->foreign('home_station')->references('id')->on('stations');
            $table->foreign('country_id')->references('id')->on('countries');
        });

        Schema::create('countries', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
    }

    private function completePlan(): ClonePlan
    {
        return ClonePlan::make()
            ->copy('stations', fn (CloneTable $t) => $t->columns(['name']))
            ->skip('incidents', 'Patient charts are never copied.')
            ->skip('stations_with_refs', 'Not copied in these tests.');
    }

    private function assertFailsWith(callable $check, string $needle): void
    {
        try {
            $check();
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString($needle, $e->getMessage());

            return;
        }

        $this->fail('The shared training clone test should have failed.');
    }

    public function test_a_plan_that_decides_every_agency_table_passes(): void
    {
        $this->assertTrainingClonePlanCoversEveryTable($this->completePlan());
    }

    public function test_a_table_nobody_classified_fails_the_shared_test(): void
    {
        $plan = ClonePlan::make()->copy('stations', fn (CloneTable $t) => $t->columns(['name']));

        $this->assertFailsWith(fn () => $this->assertTrainingClonePlanCoversEveryTable($plan), 'incidents (company_id)');
    }

    public function test_a_new_agency_table_fails_until_it_is_decided(): void
    {
        $this->assertTrainingClonePlanCoversEveryTable($this->completePlan());

        Schema::create('protocols', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('agency_id');
        });

        $this->assertTrainingClonePlanCoversEveryTable($this->completePlan());
        $this->assertFailsWith(fn () => $this->assertTrainingClonePlanCoversEveryTable($this->completePlan(), ['company_id', 'agency_id']), 'protocols (agency_id)');
        $this->assertTrainingClonePlanCoversEveryTable($this->completePlan()->skip('protocols', 'Rebuilt by the state each year.'), ['company_id', 'agency_id']);
    }

    public function test_a_copied_table_or_column_that_does_not_exist_fails_the_shared_test(): void
    {
        $this->assertFailsWith(fn () => $this->assertTrainingClonePlanCoversEveryTable(
            $this->completePlan()->copy('ghosts', fn (CloneTable $t) => $t->columns(['name'])),
        ), 'ghosts: no such table');

        $plan = ClonePlan::make()
            ->copy('stations', fn (CloneTable $t) => $t->columns(['name', 'colour']))
            ->skip('incidents', 'Patient charts are never copied.')
            ->skip('stations_with_refs', 'Not copied in these tests.');

        $this->assertFailsWith(fn () => $this->assertTrainingClonePlanCoversEveryTable($plan), 'stations.colour: no such column');
    }

    public function test_with_no_plan_and_no_cloner_the_shared_test_fails(): void
    {
        $this->assertFailsWith(fn () => $this->assertTrainingClonePlanCoversEveryTable(), 'No training cloner is bound');
    }

    public function test_the_package_tables_are_decided_already(): void
    {
        $this->assertTrue(Schema::hasColumn('company_user', 'company_id'));
        $this->assertTrue(Schema::hasColumn('roles', 'company_id'));
        $this->assertTrue($this->completePlan()->decides('company_user'));
        $this->assertArrayHasKey('company_user_roles', $this->completePlan()->notCopiedTables());
    }

    public function test_a_not_copied_table_needs_a_reason(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('needs a reason');

        ClonePlan::make()->skip('incidents', '  ');
    }

    public function test_a_table_is_named_once(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ClonePlan::make()->skip('incidents', 'Charts.')->copy('incidents', fn (CloneTable $t) => $t->columns(['id_number']));
    }

    public function test_a_reference_must_point_at_a_table_copied_earlier(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must be copied earlier');

        ClonePlan::make()->copy('units', fn (CloneTable $t) => $t->columns(['name'])->remap('station_id', 'stations'));
    }

    public function test_the_key_and_company_column_are_never_copied_across(): void
    {
        foreach (['id', 'company_id'] as $column) {
            try {
                ClonePlan::make()->copy('stations', fn (CloneTable $t) => $t->columns(['name', $column]));
                $this->fail("Copying [{$column}] should be refused.");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString("may not copy [{$column}]", $e->getMessage());
            }
        }
    }

    public function test_a_column_is_named_once_and_a_table_names_at_least_one(): void
    {
        try {
            ClonePlan::make()->copy('stations', fn (CloneTable $t) => $t->columns(['name'])->set('name', 'x'));
            $this->fail('A column named twice should be refused.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('more than once', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('names no columns');

        ClonePlan::make()->copy('stations', fn (CloneTable $t) => $t);
    }

    public function test_a_child_table_never_copies_or_sets_its_company_column(): void
    {
        $definitions = [
            'columns' => fn (CloneTable $t) => $t->childOf('station_id', 'stations')->columns(['company_id']),
            'remap' => fn (CloneTable $t) => $t->childOf('station_id', 'stations')->columns(['note'])->remap('company_id', 'stations'),
            'transform' => fn (CloneTable $t) => $t->childOf('station_id', 'stations')->transform('company_id', fn ($v) => $v),
            'set' => fn (CloneTable $t) => $t->childOf('station_id', 'stations')->set('company_id', 1),
            'shared' => fn (CloneTable $t) => $t->childOf('station_id', 'stations')->shared('company_id', 'no'),
            'own company column' => fn (CloneTable $t) => $t->companyColumn('agency_id')->childOf('station_id', 'stations')->columns(['agency_id']),
        ];

        foreach ($definitions as $label => $define) {
            try {
                ClonePlan::make()->copy('stations', fn (CloneTable $t) => $t->columns(['name']))->copy('station_notes', $define);
                $this->fail("A child table writing its company column through {$label} should be refused.");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('may not copy', $e->getMessage(), $label);
            }
        }
    }

    private function planWithRefs(\Closure $define): ClonePlan
    {
        return ClonePlan::make()
            ->copy('stations', fn (CloneTable $t) => $t->columns(['name']))
            ->skip('incidents', 'Patient charts are never copied.')
            ->copy('stations_with_refs', $define);
    }

    public function test_a_raw_copied_foreign_key_to_an_agency_table_fails_the_shared_test(): void
    {
        $this->assertFailsWith(fn () => $this->assertTrainingClonePlanCoversEveryTable(
            $this->planWithRefs(fn (CloneTable $t) => $t->columns(['home_station'])),
        ), 'stations_with_refs.home_station points at stations, which is copied');

        $this->assertFailsWith(fn () => $this->assertTrainingClonePlanCoversEveryTable(
            $this->planWithRefs(fn (CloneTable $t) => $t->shared('station_id', 'Claimed shared, but it is an agency row.')),
        ), 'stations_with_refs.station_id points at stations');

        // A foreign key to an agency table the plan does not copy fails too.
        $plan = ClonePlan::make()
            ->skip('stations', 'Not copied here.')
            ->skip('incidents', 'Charts.')
            ->copy('stations_with_refs', fn (CloneTable $t) => $t->columns(['home_station']));
        $this->assertFailsWith(fn () => $this->assertTrainingClonePlanCoversEveryTable($plan), 'points at the agency table stations');
    }

    public function test_a_raw_copied_id_column_must_be_declared_shared_with_a_reason(): void
    {
        $this->assertFailsWith(fn () => $this->assertTrainingClonePlanCoversEveryTable(
            $this->planWithRefs(fn (CloneTable $t) => $t->columns(['country_id'])),
        ), "stations_with_refs.country_id is copied as it is: remap(...) it, or declare shared('country_id', reason)");

        $this->assertTrainingClonePlanCoversEveryTable(
            $this->planWithRefs(fn (CloneTable $t) => $t->shared('country_id', 'Countries are one platform-wide list.')->remap('station_id', 'stations')),
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('needs a reason');
        (new CloneTable('stations_with_refs'))->shared('country_id', ' ');
    }
}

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

        Schema::create('countries', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
    }

    private function completePlan(): ClonePlan
    {
        return ClonePlan::make()
            ->copy('stations', fn (CloneTable $t) => $t->columns(['name']))
            ->skip('incidents', 'Patient charts are never copied.');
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
            ->skip('incidents', 'Patient charts are never copied.');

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
}

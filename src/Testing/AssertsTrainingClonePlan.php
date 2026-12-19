<?php

declare(strict_types=1);

namespace Unified\SsoClient\Testing;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Assert;
use Unified\SsoClient\Training\Clone\ClonePlan;
use Unified\SsoClient\Training\TrainingCloners;

/**
 * The shared test for an app's training clone allow list (DEV-415). Use it
 * in a feature test that has run the app's migrations:
 *
 *     use Unified\SsoClient\Testing\AssertsTrainingClonePlan;
 *
 *     public function test_every_agency_table_is_decided_for_training_clones(): void
 *     {
 *         $this->assertTrainingClonePlanCoversEveryTable();
 *     }
 *
 * It fails when a table with a company column is in neither the copied nor
 * the not-copied list (so a new table has to be decided on), when a
 * copied table or column does not exist, and when an id is copied as it is:
 * a column with a foreign key to an agency table, or any `*_id` column not
 * declared with `shared(column, reason)`. A not-copied table always carries
 * its reason: the plan refuses a blank one.
 */
trait AssertsTrainingClonePlan
{
    /**
     * @param  ClonePlan|null  $plan  null = the app's bound cloner's plan
     * @param  list<string>  $companyColumns  the column names that make a table an agency's
     */
    protected function assertTrainingClonePlanCoversEveryTable(?ClonePlan $plan = null, array $companyColumns = ['company_id'], ?string $connection = null): void
    {
        if ($plan === null) {
            $cloner = TrainingCloners::resolve();
            Assert::assertNotNull($cloner, 'No training cloner is bound: bind Unified\\SsoClient\\Training\\Contracts\\TrainingCloner or pass the plan.');
            $plan = $cloner->plan();
        }

        $schema = Schema::connection($connection);
        $tables = self::trainingCloneTableNames($connection);

        $undecided = [];

        foreach ($tables as $table) {
            if ($plan->decides($table)) {
                continue;
            }

            foreach ($companyColumns as $column) {
                if ($schema->hasColumn($table, $column)) {
                    $undecided[] = "{$table} ({$column})";

                    break;
                }
            }
        }

        Assert::assertSame([], $undecided, "These agency tables are in neither the training clone's copied list nor its not-copied list. Decide on each: copy(...) with the columns, or skip(...) with the reason:\n- ".implode("\n- ", $undecided));

        $broken = [];

        foreach ($plan->copiedTables() as $table => $definition) {
            if (! in_array($table, $tables, true)) {
                $broken[] = "{$table}: no such table";

                continue;
            }

            $columns = array_filter([$definition->keyName(), $definition->companyColumnName(), ...$definition->writtenColumns()]);

            foreach ($columns as $column) {
                if (! $schema->hasColumn($table, $column)) {
                    $broken[] = "{$table}.{$column}: no such column";
                }
            }
        }

        Assert::assertSame([], $broken, "The training clone plan names tables or columns that do not exist:\n- ".implode("\n- ", $broken));

        $rawIds = [];

        foreach ($plan->copiedTables() as $table => $definition) {
            $references = self::trainingCloneForeignTables($table, $connection);

            foreach ([...$definition->copiedColumns(), ...array_keys($definition->sharedColumns())] as $column) {
                $foreign = $references[$column] ?? null;

                if ($foreign !== null && ($plan->copiedTables()[$foreign] ?? null) !== null) {
                    $rawIds[] = "{$table}.{$column} points at {$foreign}, which is copied: remap(...) it";
                } elseif ($foreign !== null && self::trainingCloneIsAgencyTable($foreign, $companyColumns, $connection)) {
                    $rawIds[] = "{$table}.{$column} points at the agency table {$foreign}: remap(...) or remapMirrored(...) it, or leave the column out";
                } elseif (str_ends_with($column, '_id') && ! array_key_exists($column, $definition->sharedColumns())) {
                    $rawIds[] = "{$table}.{$column} is copied as it is: remap(...) it, or declare shared('{$column}', reason) if every agency shares what it points at";
                }
            }
        }

        Assert::assertSame([], $rawIds, "The training clone plan copies ids as they are, so the training account would point at the main agency's rows:\n- ".implode("\n- ", $rawIds));

        foreach ($plan->notCopiedTables() as $table => $reason) {
            Assert::assertNotSame('', trim($reason), "The training clone plan skips [{$table}] without a reason.");
        }
    }

    /**
     * @return array<string, string> local column => the table it references
     */
    private static function trainingCloneForeignTables(string $table, ?string $connection): array
    {
        $references = [];

        foreach (Schema::connection($connection)->getForeignKeys($table) as $key) {
            $key = (array) $key;
            $columns = (array) ($key['columns'] ?? []);

            if (count($columns) === 1 && isset($key['foreign_table'])) {
                $references[(string) $columns[0]] = (string) $key['foreign_table'];
            }
        }

        return $references;
    }

    /**
     * @param  list<string>  $companyColumns
     */
    private static function trainingCloneIsAgencyTable(string $table, array $companyColumns, ?string $connection): bool
    {
        foreach ($companyColumns as $column) {
            if (Schema::connection($connection)->hasColumn($table, $column)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function trainingCloneTableNames(?string $connection): array
    {
        $db = DB::connection($connection);
        $driver = $db->getDriverName();
        $schemaName = in_array($driver, ['mysql', 'mariadb'], true) ? $db->getDatabaseName() : null;

        $names = [];

        foreach (Schema::connection($connection)->getTables($schemaName) as $row) {
            $row = (array) $row;

            if ($driver === 'sqlite' && isset($row['schema']) && $row['schema'] !== 'main') {
                continue;
            }

            $names[] = (string) $row['name'];
        }

        return array_values(array_unique($names));
    }
}

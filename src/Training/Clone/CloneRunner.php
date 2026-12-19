<?php

declare(strict_types=1);

namespace Unified\SsoClient\Training\Clone;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

/**
 * Copies a main agency's setup into its training account by an app's
 * {@see ClonePlan}. It only ever reads the main agency's rows and only ever
 * inserts rows carrying the training account's company id (or, for a child
 * table, a copied parent), plus its own record of what it copied
 * (`sso_training_clone_rows`). A row copied before is never copied again, so
 * running the same clone twice adds only what is new at the main agency.
 */
class CloneRunner
{
    public const TABLE = 'sso_training_clone_rows';

    private const CHUNK = 500;

    /** @var array<string, bool> */
    private array $columnPresence = [];

    /** @var array<string, ?string> mirror lookups, "table|key|value" => result */
    private array $mirrorLookups = [];

    /**
     * @param  array<string, array<string, string>>  $ssoIdMap  entity => [main SSO id => training SSO id]
     * @return array<string, array{copied: int, already_copied: int, left_out: int}>
     */
    public function run(ClonePlan $plan, int|string $mainCompanyId, int|string $trainingCompanyId, array $ssoIdMap = []): array
    {
        if ((string) $mainCompanyId === (string) $trainingCompanyId) {
            throw new LogicException('Training clone: the main agency and the training account are the same company.');
        }

        if (! Schema::hasTable(self::TABLE)) {
            throw new LogicException('Training clone: run the package migrations first ('.self::TABLE.' is missing).');
        }

        $context = new CloneContext($mainCompanyId, $trainingCompanyId, $ssoIdMap);
        $counts = [];

        foreach ($plan->copiedTables() as $table => $definition) {
            $counts[$table] = $this->copyTable($definition, $context);
        }

        return $counts;
    }

    /**
     * @return array{copied: int, already_copied: int, left_out: int}
     */
    private function copyTable(CloneTable $definition, CloneContext $context): array
    {
        $table = $definition->table;
        $key = $definition->keyName();
        $counts = ['copied' => 0, 'already_copied' => 0, 'left_out' => 0];

        $done = DB::table(self::TABLE)
            ->where('training_company_id', $context->trainingCompanyId)
            ->where('table_name', $table)
            ->pluck('target_id', 'source_id')
            ->all();

        foreach ($done as $sourceId => $targetId) {
            $context->record($table, $sourceId, $targetId);
        }

        $source = $this->sourceQuery($definition, $context);

        if ($source === null) {
            return $counts;
        }

        $source->chunkById(self::CHUNK, function ($rows) use ($definition, $context, $table, $key, &$counts): void {
            foreach ($rows as $row) {
                $row = (array) $row;
                $sourceId = (string) $row[$key];

                if ($context->copyOf($table, $sourceId) !== null) {
                    $counts['already_copied']++;

                    continue;
                }

                $attributes = $this->copyAttributes($definition, $row, $context);

                if ($attributes === null) {
                    $counts['left_out']++;

                    continue;
                }

                $targetId = DB::transaction(function () use ($definition, $attributes, $context, $table, $sourceId, $key): string {
                    $maker = $definition->newKeyMaker();

                    if ($maker !== null) {
                        $attributes[$key] = $maker();
                        DB::table($table)->insert($attributes);
                        $targetId = (string) $attributes[$key];
                    } else {
                        $targetId = (string) DB::table($table)->insertGetId($attributes, $key);
                    }

                    $now = Carbon::now();
                    DB::table(self::TABLE)->insert([
                        'training_company_id' => $context->trainingCompanyId,
                        'table_name' => $table,
                        'source_id' => $sourceId,
                        'target_id' => $targetId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    return $targetId;
                });

                $context->record($table, $sourceId, $targetId);
                $counts['copied']++;
            }
        }, $key);

        return $counts;
    }

    /**
     * The main agency's rows of this table, and nothing else: by its company
     * column, or for a child table by the main agency's parent rows.
     */
    private function sourceQuery(CloneTable $definition, CloneContext $context): ?Builder
    {
        $query = DB::table($definition->table);
        $companyColumn = $definition->companyColumnName();
        $parent = $definition->parent();

        if ($companyColumn !== null) {
            $query->where($companyColumn, $context->mainCompanyId);
        } elseif ($parent !== null) {
            $parentIds = array_keys($context->copiesOf($parent['table']));

            if ($parentIds === []) {
                return null;
            }

            $query->whereIn($parent['column'], $parentIds);

            if ($this->hasColumn($definition->table, $definition->protectedCompanyColumn())) {
                $query->where($definition->protectedCompanyColumn(), $context->mainCompanyId);
            }
        } else {
            return null;
        }

        $filter = $definition->filter();

        if ($filter !== null) {
            $query->where(fn ($inner) => $filter($inner));
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null null leaves the row out
     */
    private function copyAttributes(CloneTable $definition, array $row, CloneContext $context): ?array
    {
        $attributes = [];

        foreach ([...$definition->copiedColumns(), ...array_keys($definition->sharedColumns())] as $column) {
            $attributes[$column] = $row[$column] ?? null;
        }

        $parent = $definition->parent();

        if ($parent !== null) {
            $copy = $context->copyOf($parent['table'], $row[$parent['column']] ?? null);

            if ($copy === null) {
                return null;
            }

            $attributes[$parent['column']] = $copy;
        }

        foreach ($definition->remaps() as $column => $remap) {
            $value = $row[$column] ?? null;

            if ($value === null || $value === '') {
                $attributes[$column] = null;

                continue;
            }

            $copy = $context->copyOf($remap['table'], $value);

            if ($copy === null && $remap['on_missing'] === CloneTable::SKIP_ROW) {
                return null;
            }

            $attributes[$column] = $copy;
        }

        foreach ($definition->mirrorRemaps() as $column => $remap) {
            $value = $row[$column] ?? null;

            if ($value === null || $value === '') {
                $attributes[$column] = null;

                continue;
            }

            $copy = $this->mirroredCopy($remap, $value, $context);

            if ($copy === null && $remap['on_missing'] === CloneTable::SKIP_ROW) {
                return null;
            }

            $attributes[$column] = $copy;
        }

        foreach ($definition->transforms() as $column => $transform) {
            $value = $transform($row[$column] ?? null, $context);

            if ($value === CloneContext::SKIP_ROW) {
                return null;
            }

            $attributes[$column] = $value;
        }

        foreach ($definition->fixed() as $column => $value) {
            $attributes[$column] = $value;
        }

        // Every copy belongs to the training account, a child table's too
        // when it keeps a company column of its own.
        $companyColumn = $definition->protectedCompanyColumn();

        if ($definition->companyColumnName() !== null || $this->hasColumn($definition->table, $companyColumn)) {
            $attributes[$companyColumn] = $context->trainingCompanyId;
        }

        foreach (['created_at', 'updated_at'] as $stamp) {
            if (! array_key_exists($stamp, $attributes) && $this->hasColumn($definition->table, $stamp)) {
                $attributes[$stamp] = Carbon::now();
            }
        }

        return $attributes;
    }

    /**
     * The main agency's list row -> its SSO id -> the training account's SSO
     * id -> the training account's own row.
     *
     * @param  array{table: string, sso_column: string, entity: string, company_column: string, key: string, on_missing: string}  $remap
     */
    private function mirroredCopy(array $remap, mixed $value, CloneContext $context): ?string
    {
        $mainSsoId = $this->lookup($remap['table'], [$remap['company_column'] => $context->mainCompanyId, $remap['key'] => $value], $remap['sso_column']);
        $trainingSsoId = $context->trainingSsoId($remap['entity'], $mainSsoId);

        if ($trainingSsoId === null) {
            return null;
        }

        return $this->lookup($remap['table'], [$remap['company_column'] => $context->trainingCompanyId, $remap['sso_column'] => $trainingSsoId], $remap['key']);
    }

    /**
     * @param  array<string, mixed>  $where
     */
    private function lookup(string $table, array $where, string $column): ?string
    {
        $memoKey = $table.'|'.$column.'|'.json_encode($where);

        if (! array_key_exists($memoKey, $this->mirrorLookups)) {
            $value = DB::table($table)->where($where)->value($column);
            $this->mirrorLookups[$memoKey] = $value === null || $value === '' ? null : (string) $value;
        }

        return $this->mirrorLookups[$memoKey];
    }

    private function hasColumn(string $table, string $column): bool
    {
        return $this->columnPresence["{$table}.{$column}"] ??= Schema::hasColumn($table, $column);
    }
}

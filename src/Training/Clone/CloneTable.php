<?php

declare(strict_types=1);

namespace Unified\SsoClient\Training\Clone;

use Closure;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;

/**
 * One table a training clone copies: exactly the columns named here, with
 * ids pointing at other copied rows remapped to the copies. The primary key
 * and the company column are never copied; the copy gets a new key and the
 * training account's company id.
 */
final class CloneTable
{
    /** A reference with no copy to point at: the row is not copied. */
    public const SKIP_ROW = 'skip_row';

    /** A reference with no copy to point at: the copy gets null there. */
    public const NULL = 'null';

    /** @var list<string> */
    private array $columns = [];

    /** @var array<string, string> column => why the raw value is the same for every agency */
    private array $shared = [];

    /** @var array<string, array{table: string, on_missing: string}> */
    private array $remaps = [];

    /** @var array<string, array{table: string, sso_column: string, entity: string, company_column: string, key: string, on_missing: string}> */
    private array $mirrorRemaps = [];

    /** @var array<string, Closure(mixed, CloneContext): mixed> */
    private array $transforms = [];

    /** @var array<string, mixed> */
    private array $fixed = [];

    private string $companyColumn = 'company_id';

    private string $key = 'id';

    private ?Closure $newKey = null;

    private ?Closure $where = null;

    /** @var array{column: string, table: string}|null */
    private ?array $parent = null;

    public function __construct(public readonly string $table) {}

    /**
     * Columns copied as they are.
     *
     * @param  list<string>  $columns
     */
    public function columns(array $columns): self
    {
        foreach ($columns as $column) {
            $this->claim($column);
            $this->columns[] = $column;
        }

        return $this;
    }

    /**
     * An id copied as it is because it points at something every agency
     * shares (a platform code list, a state, a user), never at a row of the
     * main agency's own. The shared test makes every raw `*_id` column say so.
     */
    public function shared(string $column, string $reason): self
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException("Training clone: shared column [{$column}] of [{$this->table}] needs a reason.");
        }

        $this->claim($column);
        $this->shared[$column] = trim($reason);

        return $this;
    }

    /** An id of a row in another copied table (named earlier in the plan), swapped for its copy's id. */
    public function remap(string $column, string $table, string $onMissing = self::SKIP_ROW): self
    {
        $this->claim($column);
        $this->remaps[$column] = ['table' => $table, 'on_missing' => $this->onMissing($onMissing)];

        return $this;
    }

    /**
     * An id of a row in a list SSO owns (a mirror table such as divisions or
     * vehicles), swapped for the training account's own row of that list.
     * SSO copies its lists first and sends which of its ids became which
     * (`sso_id_map.{entity}` on `training.clone`).
     */
    public function remapMirrored(
        string $column,
        string $table,
        string $ssoColumn,
        string $entity,
        string $onMissing = self::SKIP_ROW,
        string $companyColumn = 'company_id',
        string $key = 'id',
    ): self {
        $this->claim($column);
        $this->mirrorRemaps[$column] = [
            'table' => $table,
            'sso_column' => $ssoColumn,
            'entity' => $entity,
            'company_column' => $companyColumn,
            'key' => $key,
            'on_missing' => $this->onMissing($onMissing),
        ];

        return $this;
    }

    /**
     * A column whose value needs work before it is copied (ids inside a
     * JSON settings blob, say). Return {@see CloneContext::SKIP_ROW} to leave
     * the row out.
     *
     * @param  Closure(mixed, CloneContext): mixed  $transform
     */
    public function transform(string $column, Closure $transform): self
    {
        $this->claim($column);
        $this->transforms[$column] = $transform;

        return $this;
    }

    /** A fixed value on every copy (`is_default` => false, say). */
    public function set(string $column, mixed $value): self
    {
        $this->claim($column);
        $this->fixed[$column] = $value;

        return $this;
    }

    public function companyColumn(string $column): self
    {
        $this->companyColumn = $column;

        return $this;
    }

    /**
     * The primary key. A table whose key is not auto-incrementing (a UUID)
     * names how a new one is made.
     *
     * @param  (Closure(): (int|string))|null  $newKey
     */
    public function key(string $column, ?Closure $newKey = null): self
    {
        $this->key = $column;
        $this->newKey = $newKey;

        return $this;
    }

    /**
     * Only the main agency's rows this filter keeps (active ones, say).
     *
     * @param  Closure(Builder): mixed  $where
     */
    public function where(Closure $where): self
    {
        $this->where = $where;

        return $this;
    }

    /**
     * A table with no company column of its own, whose rows belong to a row
     * of a copied table (`station_phones.station_id` -> `stations`). Only
     * the children of the main agency's rows are read; the parent column is
     * remapped to the copy, and a child whose parent was not copied is left out.
     */
    public function childOf(string $parentColumn, string $parentTable): self
    {
        $this->claim($parentColumn);
        $this->parent = ['column' => $parentColumn, 'table' => $parentTable];

        return $this;
    }

    /** @return list<string> */
    public function copiedColumns(): array
    {
        return $this->columns;
    }

    /** @return array<string, string> column => reason */
    public function sharedColumns(): array
    {
        return $this->shared;
    }

    /** @return array<string, array{table: string, on_missing: string}> */
    public function remaps(): array
    {
        return $this->remaps;
    }

    /** @return array<string, array{table: string, sso_column: string, entity: string, company_column: string, key: string, on_missing: string}> */
    public function mirrorRemaps(): array
    {
        return $this->mirrorRemaps;
    }

    /** @return array<string, Closure(mixed, CloneContext): mixed> */
    public function transforms(): array
    {
        return $this->transforms;
    }

    /** @return array<string, mixed> */
    public function fixed(): array
    {
        return $this->fixed;
    }

    /** The column the main agency's rows are read by; null for a child table, read through its parent. */
    public function companyColumnName(): ?string
    {
        return $this->parent === null ? $this->companyColumn : null;
    }

    /**
     * The company column, child tables included: never copied, remapped,
     * transformed or set by a plan. Where the table has it, the copy always
     * carries the training account's id.
     */
    public function protectedCompanyColumn(): string
    {
        return $this->companyColumn;
    }

    public function keyName(): string
    {
        return $this->key;
    }

    public function newKeyMaker(): ?Closure
    {
        return $this->newKey;
    }

    public function filter(): ?Closure
    {
        return $this->where;
    }

    /** @return array{column: string, table: string}|null */
    public function parent(): ?array
    {
        return $this->parent;
    }

    /**
     * Every column the copy writes, so a plan cannot name one twice or copy
     * the key or company id across.
     *
     * @return list<string>
     */
    public function writtenColumns(): array
    {
        return array_values(array_unique([
            ...$this->columns,
            ...array_keys($this->shared),
            ...array_keys($this->remaps),
            ...array_keys($this->mirrorRemaps),
            ...array_keys($this->transforms),
            ...array_keys($this->fixed),
            ...($this->parent !== null ? [$this->parent['column']] : []),
        ]));
    }

    /** @return list<string> the tables this one points at, which must be copied first */
    public function dependsOn(): array
    {
        $tables = array_column($this->remaps, 'table');

        if ($this->parent !== null) {
            $tables[] = $this->parent['table'];
        }

        return array_values(array_unique($tables));
    }

    private function claim(string $column): void
    {
        if ($column === '' || in_array($column, $this->writtenColumns(), true)) {
            throw new InvalidArgumentException("Training clone: column [{$column}] of [{$this->table}] is named more than once.");
        }
    }

    private function onMissing(string $onMissing): string
    {
        if (! in_array($onMissing, [self::SKIP_ROW, self::NULL], true)) {
            throw new InvalidArgumentException("Training clone: unknown missing-reference rule [{$onMissing}] on [{$this->table}].");
        }

        return $onMissing;
    }
}

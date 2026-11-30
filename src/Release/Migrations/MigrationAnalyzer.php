<?php

declare(strict_types=1);

namespace Unified\SsoClient\Release\Migrations;

use PhpToken;

/**
 * Reads a migration's up() with PHP's own tokenizer (no database, no extra
 * dependency) and reports every statement the release still running on the
 * same database might not survive.
 *
 * Judged per statement: Schema:: calls, the Blueprint calls inside a
 * Schema::table() closure, and DB::statement() / DB::unprepared(). Code the
 * migration reaches through its own helper methods is not followed.
 */
final class MigrationAnalyzer
{
    public const RULES = [
        'drop-table' => 'Drops a table that the stable release may still read or write.',
        'drop-column' => 'Drops a column that the stable release may still read or write.',
        'rename-table' => 'Renames a table, so the stable release can no longer find it under its old name.',
        'rename-column' => 'Renames a column, so the stable release can no longer find it under its old name.',
        'not-null-column' => 'Adds a column to an existing table with neither nullable() nor a default, so the stable release\'s inserts fail.',
        'change-column' => 'Changes an existing column with ->change(), which can tighten its type, length or nullability; a person must check it against the stable release.',
        'unique-index' => 'Adds a unique or primary key to an existing table, which the stable release\'s writes may break.',
        'foreign-key' => 'Adds a foreign key to an existing table, which the stable release\'s writes may break.',
        'not-null' => 'Makes a column NOT NULL, so the stable release\'s writes that leave it empty fail.',
        'raw-sql' => 'Runs raw SQL that alters, drops, renames or truncates something the stable release may still use.',
        'raw-sql-unreadable' => 'Runs raw SQL that cannot be read here (not a plain string), so a person must check it against the stable release.',
        'edited-migration' => 'Edits a migration that is already on the base branch, so it has already run in production and the change will never run there.',
    ];

    private const COLUMN_TYPES = [
        'bigIncrements', 'bigInteger', 'binary', 'boolean', 'char', 'dateTimeTz', 'dateTime', 'date', 'decimal',
        'double', 'enum', 'float', 'foreignId', 'foreignIdFor', 'foreignUlid', 'foreignUuid', 'geography',
        'geometry', 'id', 'increments', 'integer', 'ipAddress', 'json', 'jsonb', 'longText', 'macAddress',
        'mediumIncrements', 'mediumInteger', 'mediumText', 'morphs', 'nullableMorphs', 'nullableTimestamps',
        'nullableUlidMorphs', 'nullableUuidMorphs', 'rememberToken', 'set', 'smallIncrements', 'smallInteger',
        'softDeletesTz', 'softDeletes', 'string', 'text', 'timeTz', 'time', 'timestampTz', 'timestamp',
        'timestampsTz', 'timestamps', 'datetimes', 'tinyIncrements', 'tinyInteger', 'tinyText',
        'unsignedBigInteger', 'unsignedDecimal', 'unsignedInteger', 'unsignedMediumInteger',
        'unsignedSmallInteger', 'unsignedTinyInteger', 'ulidMorphs', 'uuidMorphs', 'ulid', 'uuid', 'vector',
        'year', 'point', 'polygon', 'lineString', 'multiPoint', 'multiPolygon', 'multiLineString',
        'geometryCollection', 'addColumn',
    ];

    /** Column methods whose columns are nullable without being told. */
    private const NULLABLE_BY_NATURE = [
        'nullableMorphs', 'nullableTimestamps', 'nullableUlidMorphs', 'nullableUuidMorphs', 'rememberToken',
        'softDeletes', 'softDeletesTz', 'timestamps', 'timestampsTz', 'datetimes',
    ];

    /** Auto-increment keys: every row gets a value, but they add a primary key. */
    private const INCREMENTS = [
        'id', 'increments', 'bigIncrements', 'mediumIncrements', 'smallIncrements', 'tinyIncrements',
    ];

    private const DROP_COLUMN_METHODS = [
        'dropColumn', 'dropColumns', 'removeColumn', 'dropTimestamps', 'dropTimestampsTz', 'dropSoftDeletes',
        'dropSoftDeletesTz', 'dropRememberToken', 'dropMorphs', 'dropConstrainedForeignId', 'dropForeignIdFor',
        'dropConstrainedForeignIdFor', 'dropDatetimes',
    ];

    private const IGNORED_TOKENS = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_CLOSE_TAG, T_INLINE_HTML];

    /** @var list<PhpToken> */
    private array $tokens = [];

    /** @var array<int, int> */
    private array $match = [];

    /** @var list<Finding> */
    private array $findings = [];

    /** @var array<int, true> */
    private array $codeLines = [];

    /** @var array<int, array{rule: string, reason: string}> */
    private array $allowComments = [];

    /** @var array<int, string> */
    private array $brokenAllowComments = [];

    /** @var array<string, true> */
    private array $newTables = [];

    /** @var list<array{line: int, calls: list<array{name: string, line: int, args: list<array{int, int}>}>, table: string}> */
    private array $blueprintStatements = [];

    /** @var array<string, array<string, true>> new nullable columns without a default, per table */
    private array $looseColumns = [];

    /**
     * Table names a migration creates in its up(). A table created by a
     * migration in the same release is not "existing": the stable release
     * has never seen it.
     *
     * @return list<string>
     */
    public static function createdTables(string $code): array
    {
        $analyzer = new self;
        $analyzer->load($code);
        [$start, $end] = $analyzer->upBody() ?? [0, -1];
        $tables = [];

        for ($i = $start; $i <= $end; $i++) {
            if (! $analyzer->isFacade($i, 'Schema')) {
                continue;
            }

            $calls = $analyzer->chain($i + 1)['calls'];
            $action = $analyzer->schemaAction($calls);

            if ($action !== null && in_array(strtolower($action['name']), ['create', 'createifnotexists'], true)) {
                $table = $analyzer->stringArg($action['args'][0] ?? null);
                if ($table !== null) {
                    $tables[] = $table;
                }
            }
        }

        return $tables;
    }

    /**
     * @param  list<string>  $newTables  tables created elsewhere in this release
     * @return list<Finding>
     */
    public function analyze(string $code, string $file, array $newTables = []): array
    {
        $this->load($code);
        $this->newTables = array_fill_keys(array_map('strtolower', [...$newTables, ...self::createdTables($code)]), true);

        $body = $this->upBody();
        if ($body === null) {
            return [];
        }

        [$start, $end] = $body;
        $i = $start;

        while ($i <= $end) {
            if ($this->isFacade($i, 'Schema')) {
                $i = $this->schemaCall($i);

                continue;
            }

            if ($this->isFacade($i, 'DB')) {
                $i = $this->dbCall($i);

                continue;
            }

            $i++;
        }

        foreach ($this->blueprintStatements as $statement) {
            $this->blueprintStatement($statement['line'], $statement['calls'], $this->looseColumns[$statement['table']] ?? []);
        }

        $findings = $this->findings;
        usort($findings, fn (Finding $a, Finding $b): int => $a->line <=> $b->line);

        return array_map(fn (Finding $finding): Finding => $finding->withFile($file), $findings);
    }

    /**
     * An edited migration is judged on the file, not a statement. The allow
     * comment may sit anywhere in it.
     */
    public function editedFinding(string $code, string $file): Finding
    {
        $this->load($code);
        $rule = 'edited-migration';

        return new Finding($file, 1, $rule, self::RULES[$rule], $this->fileWideAllowReason($rule));
    }

    private function fileWideAllowReason(string $rule): ?string
    {
        foreach ($this->allowComments as $allow) {
            if ($allow['rule'] === $rule) {
                return $allow['reason'];
            }
        }

        return null;
    }

    private function load(string $code): void
    {
        $this->tokens = [];
        $this->match = [];
        $this->findings = [];
        $this->blueprintStatements = [];
        $this->looseColumns = [];
        $this->codeLines = [];
        $this->allowComments = [];
        $this->brokenAllowComments = [];
        $stack = [];

        foreach (PhpToken::tokenize($code) as $token) {
            if ($token->is(T_COMMENT)) {
                $this->readAllowComment($token);
            }

            if ($token->is(self::IGNORED_TOKENS)) {
                continue;
            }

            $lastLine = $token->line + substr_count($token->text, "\n");
            for ($line = $token->line; $line <= $lastLine; $line++) {
                $this->codeLines[$line] = true;
            }

            $index = count($this->tokens);
            $this->tokens[] = $token;

            if ($token->is(['(', '[', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $stack[] = $index;
            } elseif ($token->is([')', ']', '}']) && $stack !== []) {
                $open = array_pop($stack);
                $this->match[$open] = $index;
                $this->match[$index] = $open;
            }
        }
    }

    private function readAllowComment(PhpToken $token): void
    {
        $text = trim($token->text);

        if (! preg_match('~^(?://|#)\s*release-check:\s*allow\b\s*(.*)$~i', $text, $m)) {
            return;
        }

        if (preg_match('~^([a-z-]+)\s+[-\x{2013}\x{2014}]+\s*(\S.*)$~u', trim($m[1]), $parts)) {
            $this->allowComments[$token->line] = ['rule' => strtolower($parts[1]), 'reason' => trim($parts[2])];

            return;
        }

        $this->brokenAllowComments[$token->line] = 'An allow comment above this needs the form "// release-check: allow <rule> - <reason>", so it was not applied.';
    }

    /**
     * @return array{int, int}|null first and last token index inside up()'s braces
     */
    private function upBody(): ?array
    {
        $count = count($this->tokens);

        for ($i = 0; $i < $count - 1; $i++) {
            if (! $this->tokens[$i]->is(T_FUNCTION)) {
                continue;
            }

            $name = $this->tokens[$i + 1];
            if (! $name->is(T_STRING) || strtolower($name->text) !== 'up') {
                continue;
            }

            for ($j = $i + 2; $j < $count; $j++) {
                if ($this->tokens[$j]->is('{')) {
                    return [$j + 1, ($this->match[$j] ?? $count) - 1];
                }
                if ($this->tokens[$j]->is(';')) {
                    return null;
                }
            }
        }

        return null;
    }

    private function isFacade(int $i, string $name): bool
    {
        $token = $this->tokens[$i] ?? null;
        $next = $this->tokens[$i + 1] ?? null;

        if ($token === null || $next === null || ! $next->is(T_DOUBLE_COLON)) {
            return false;
        }

        if ($token->is(T_STRING)) {
            return $token->text === $name;
        }

        if ($token->is([T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED])) {
            return str_ends_with($token->text, '\\'.$name);
        }

        return false;
    }

    /**
     * Reads a method chain starting at a `::` or `->`.
     *
     * @return array{calls: list<array{name: string, line: int, args: list<array{int, int}>}>, end: int}
     */
    private function chain(int $i): array
    {
        $calls = [];

        while (isset($this->tokens[$i]) && $this->tokens[$i]->is([T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])) {
            $name = $this->tokens[$i + 1] ?? null;
            if ($name === null || ! $name->is(T_STRING)) {
                break;
            }

            $args = [];
            $i += 2;

            if (isset($this->tokens[$i]) && $this->tokens[$i]->is('(')) {
                $close = $this->match[$i] ?? $i;
                $args = $this->splitArgs($i + 1, $close - 1);
                $i = $close + 1;
            }

            $calls[] = ['name' => $name->text, 'line' => $name->line, 'args' => $args];
        }

        return ['calls' => $calls, 'end' => $i];
    }

    /**
     * @return list<array{int, int}>
     */
    private function splitArgs(int $start, int $end): array
    {
        if ($start > $end) {
            return [];
        }

        $args = [];
        $argStart = $start;

        for ($i = $start; $i <= $end; $i++) {
            $token = $this->tokens[$i];

            if ($token->is(['(', '[', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES]) && isset($this->match[$i])) {
                $i = $this->match[$i];

                continue;
            }

            if ($token->is(',')) {
                $args[] = [$argStart, $i - 1];
                $argStart = $i + 1;
            }
        }

        if ($argStart <= $end) {
            $args[] = [$argStart, $end];
        }

        return $args;
    }

    /**
     * @param  list<array{name: string, line: int, args: list<array{int, int}>}>  $calls
     * @return array{name: string, line: int, args: list<array{int, int}>}|null
     */
    private function schemaAction(array $calls): ?array
    {
        foreach ($calls as $call) {
            if (! in_array(strtolower($call['name']), ['connection', 'getfacaderoot'], true)) {
                return $call;
            }
        }

        return null;
    }

    /**
     * @param  array{int, int}|null  $arg
     */
    private function stringArg(?array $arg): ?string
    {
        if ($arg === null || $arg[0] !== $arg[1]) {
            return null;
        }

        $token = $this->tokens[$arg[0]];

        return $token->is(T_CONSTANT_ENCAPSED_STRING) ? stripcslashes(substr($token->text, 1, -1)) : null;
    }

    /**
     * @param  array{int, int}|null  $arg
     * @return list<string>
     */
    private function stringList(?array $arg): array
    {
        if ($arg === null) {
            return [];
        }

        $strings = [];
        for ($i = $arg[0]; $i <= $arg[1]; $i++) {
            if ($this->tokens[$i]->is(T_CONSTANT_ENCAPSED_STRING)) {
                $strings[] = stripcslashes(substr($this->tokens[$i]->text, 1, -1));
            }
        }

        return $strings;
    }

    private function isNewTable(?string $table): bool
    {
        return $table !== null && isset($this->newTables[strtolower($table)]);
    }

    private function schemaCall(int $i): int
    {
        $line = $this->tokens[$i]->line;
        $chain = $this->chain($i + 1);
        $action = $this->schemaAction($chain['calls']);

        if ($action === null) {
            return $chain['end'];
        }

        $method = strtolower($action['name']);
        $table = $this->stringArg($action['args'][0] ?? null);

        match ($method) {
            'drop', 'dropifexists' => $this->isNewTable($table) || $this->flag($line, 'drop-table'),
            'dropcolumns' => $this->isNewTable($table) || $this->flag($line, 'drop-column'),
            'rename' => $this->isNewTable($table) || $this->flag($line, 'rename-table'),
            'renamecolumn' => $this->isNewTable($table) || $this->flag($line, 'rename-column'),
            'dropalltables', 'dropallviews', 'dropalltypes' => $this->flag($line, 'drop-table'),
            'table' => $this->isNewTable($table) || $this->blueprintClosure($action['args'][1] ?? null, (string) $table),
            default => null,
        };

        return $chain['end'];
    }

    /**
     * @param  array{int, int}|null  $arg
     */
    private function blueprintClosure(?array $arg, string $table): bool
    {
        if ($arg === null) {
            return true;
        }

        [$start, $end] = $arg;
        $variable = null;
        $bodyStart = $start;

        for ($i = $start; $i <= $end; $i++) {
            if ($variable === null && $this->tokens[$i]->is(T_VARIABLE)) {
                $variable = $this->tokens[$i]->text;
            }

            if ($this->tokens[$i]->is([T_DOUBLE_ARROW, '{'])) {
                $bodyStart = $i + 1;

                break;
            }
        }

        if ($variable === null) {
            return true;
        }

        $table = strtolower($table);

        for ($i = $bodyStart; $i <= $end; $i++) {
            $token = $this->tokens[$i];
            $next = $this->tokens[$i + 1] ?? null;

            if ($token->is(T_VARIABLE) && $token->text === $variable && $next !== null && $next->is(T_OBJECT_OPERATOR)) {
                $chain = $this->chain($i + 1);
                $this->blueprintStatements[] = ['line' => $token->line, 'calls' => $chain['calls'], 'table' => $table];
                $column = $this->addedColumn($chain['calls']);
                if ($column !== null && $column['loose']) {
                    $this->looseColumns[$table][strtolower($column['name'])] = true;
                }
                $i = max($i, $chain['end'] - 1);
            } elseif ($this->isFacade($i, 'DB')) {
                $i = $this->dbCall($i) - 1;
            }
        }

        return true;
    }

    /**
     * The column a statement adds, and whether it is "loose": nullable with
     * no default, so the stable release never puts a value in it and a key
     * on it alone cannot refuse the stable release's writes.
     *
     * @param  list<array{name: string, line: int, args: list<array{int, int}>}>  $calls
     * @return array{name: string, type: string, nullable: bool, defaulted: bool, loose: bool, explicitlyNotNull: bool}|null
     */
    private function addedColumn(array $calls): ?array
    {
        $first = $calls[0] ?? null;

        if ($first === null || ! in_array($first['name'], self::COLUMN_TYPES, true) || $this->has($calls, 'change')) {
            return null;
        }

        $nullable = in_array($first['name'], self::NULLABLE_BY_NATURE, true);
        $explicitlyNotNull = false;
        $defaulted = false;

        foreach (array_slice($calls, 1) as $call) {
            $name = strtolower($call['name']);

            if ($name === 'nullable') {
                $isFalse = $this->argIsFalse($call['args'][0] ?? null);
                $nullable = ! $isFalse;
                $explicitlyNotNull = $isFalse;
            }

            if (in_array($name, ['default', 'usecurrent', 'storedas', 'virtualas', 'autoincrement', 'generatedas'], true)) {
                $defaulted = true;
            }
        }

        $argIndex = $first['name'] === 'addColumn' ? 1 : 0;
        $name = $this->stringArg($first['args'][$argIndex] ?? null) ?? $first['name'];

        return [
            'name' => $name,
            'type' => $first['name'],
            'nullable' => $nullable,
            'defaulted' => $defaulted,
            'loose' => $nullable && ! $defaulted,
            'explicitlyNotNull' => $explicitlyNotNull,
        ];
    }

    /**
     * @param  list<array{name: string, line: int, args: list<array{int, int}>}>  $calls
     * @param  array<string, true>  $looseColumns
     */
    private function blueprintStatement(int $line, array $calls, array $looseColumns): void
    {
        $first = $calls[0] ?? null;
        if ($first === null) {
            return;
        }

        $method = $first['name'];

        if (in_array($method, ['drop', 'dropIfExists'], true)) {
            $this->flag($line, 'drop-table');

            return;
        }

        if ($method === 'rename') {
            $this->flag($line, 'rename-table');

            return;
        }

        if ($method === 'renameColumn') {
            $this->flag($line, 'rename-column');

            return;
        }

        if (in_array($method, self::DROP_COLUMN_METHODS, true)) {
            $this->flag($line, 'drop-column');

            return;
        }

        if (in_array($method, ['unique', 'primary'], true)) {
            if (! $this->includesLoose($this->stringList($first['args'][0] ?? null), $looseColumns)) {
                $this->flag($line, 'unique-index');
            }

            return;
        }

        if ($method === 'foreign') {
            if (! $this->includesLoose($this->stringList($first['args'][0] ?? null), $looseColumns)) {
                $this->flag($line, 'foreign-key');
            }

            return;
        }

        if ($this->has($calls, 'change')) {
            $this->flag($line, 'change-column');

            foreach ($calls as $call) {
                if (strtolower($call['name']) === 'nullable' && $this->argIsFalse($call['args'][0] ?? null)) {
                    $this->flag($line, 'not-null');
                }
            }

            if ($this->has($calls, 'unique') || $this->has($calls, 'primary')) {
                $this->flag($line, 'unique-index');
            }

            if ($this->has($calls, 'constrained') || $this->has($calls, 'references')) {
                $this->flag($line, 'foreign-key');
            }

            return;
        }

        $column = $this->addedColumn($calls);
        if ($column === null) {
            return;
        }

        if (in_array($column['type'], self::INCREMENTS, true)) {
            $this->flag($line, 'unique-index');

            return;
        }

        if ($column['explicitlyNotNull'] && ! $column['defaulted']) {
            $this->flag($line, 'not-null');
        } elseif (! $column['nullable'] && ! $column['defaulted']) {
            $this->flag($line, 'not-null-column');
        }

        if ($column['loose']) {
            return;
        }

        if ($this->has($calls, 'unique') || $this->has($calls, 'primary')) {
            $this->flag($line, 'unique-index');
        }

        if ($this->has($calls, 'constrained') || $this->has($calls, 'references')) {
            $this->flag($line, 'foreign-key');
        }
    }

    /**
     * MySQL does not enforce a unique or foreign key on a row where any of
     * its columns is NULL, so a key that includes a column the stable release
     * never writes cannot refuse the stable release's writes.
     *
     * @param  list<string>  $columns
     * @param  array<string, true>  $looseColumns
     */
    private function includesLoose(array $columns, array $looseColumns): bool
    {
        foreach ($columns as $column) {
            if (isset($looseColumns[strtolower($column)])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array{name: string, line: int, args: list<array{int, int}>}>  $calls
     */
    private function has(array $calls, string $method): bool
    {
        foreach ($calls as $call) {
            if (strcasecmp($call['name'], $method) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array{int, int}|null  $arg
     */
    private function argIsFalse(?array $arg): bool
    {
        return $arg !== null
            && $arg[0] === $arg[1]
            && strtolower($this->tokens[$arg[0]]->text) === 'false';
    }

    private function dbCall(int $i): int
    {
        $line = $this->tokens[$i]->line;
        $chain = $this->chain($i + 1);

        foreach ($chain['calls'] as $call) {
            if (! in_array(strtolower($call['name']), ['statement', 'unprepared'], true)) {
                continue;
            }

            $arg = $call['args'][0] ?? null;
            if ($arg === null) {
                continue;
            }

            $sql = '';
            $readable = true;
            for ($t = $arg[0]; $t <= $arg[1]; $t++) {
                $token = $this->tokens[$t];

                if ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_START_HEREDOC, T_END_HEREDOC, '"', '.'])) {
                    $sql .= ' '.$token->text;
                } elseif ($token->is([T_VARIABLE, T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                    $readable = false;
                }
            }

            if (preg_match('~\b(ALTER|DROP|RENAME|TRUNCATE)\b~i', $sql)) {
                $this->flag($line, 'raw-sql');
            } elseif (! $readable) {
                $this->flag($line, 'raw-sql-unreadable');
            }
        }

        return $chain['end'];
    }

    private function flag(int $line, string $rule): bool
    {
        foreach ($this->findings as $finding) {
            if ($finding->line === $line && $finding->rule === $rule) {
                return true;
            }
        }

        $allowedBecause = null;
        $note = null;

        for ($above = $line - 1; $above > 0 && ! isset($this->codeLines[$above]); $above--) {
            if (isset($this->allowComments[$above]) && $this->allowComments[$above]['rule'] === $rule) {
                $allowedBecause = $this->allowComments[$above]['reason'];
            }

            if (isset($this->brokenAllowComments[$above])) {
                $note = $this->brokenAllowComments[$above];
            }
        }

        $this->findings[] = new Finding('', $line, $rule, self::RULES[$rule], $allowedBecause, $allowedBecause === null ? $note : null);

        return true;
    }
}

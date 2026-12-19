<?php

declare(strict_types=1);

namespace Unified\SsoClient\Training\Clone;

use Closure;
use InvalidArgumentException;
use Unified\SsoClient\Testing\AssertsTrainingClonePlan;

/**
 * An app's allow list for copying a main agency's setup into its training
 * account (DEV-415). Every table is either copied (with exactly the columns
 * named) or not copied, with the reason; a table in neither list is never
 * copied, and the shared coverage test
 * ({@see AssertsTrainingClonePlan}) fails until
 * someone decides on it. Tables are copied in the order they are named, so
 * a table comes after the tables it points at.
 */
final class ClonePlan
{
    /**
     * Tables the package or SSO fills for every company: never copied, and
     * counted as decided by the coverage test. A plan may still name one.
     */
    public const PACKAGE_TABLES = [
        'company_user' => 'Who belongs to an agency comes from SSO.',
        'company_user_roles' => 'People\'s roles come from SSO at sign-in.',
        'roles' => 'Roles are created per agency from SSO at sign-in.',
        'company_user_qualifications' => 'People\'s qualifications come from SSO.',
        'sso_training_clone_rows' => 'The record of what a training clone copied.',
    ];

    /** @var array<string, CloneTable> in copy order */
    private array $copied = [];

    /** @var array<string, string> table => reason */
    private array $notCopied = [];

    public static function make(): self
    {
        return new self;
    }

    /**
     * @param  Closure(CloneTable): mixed  $define
     */
    public function copy(string $table, Closure $define): self
    {
        $this->assertNew($table);

        $definition = new CloneTable($table);
        $define($definition);

        if ($definition->writtenColumns() === []) {
            throw new InvalidArgumentException("Training clone: [{$table}] names no columns to copy.");
        }

        foreach ([$definition->keyName(), $definition->protectedCompanyColumn()] as $forbidden) {
            if ($forbidden !== null && in_array($forbidden, $definition->writtenColumns(), true)) {
                throw new InvalidArgumentException("Training clone: [{$table}] may not copy [{$forbidden}]; the copy gets its own.");
            }
        }

        foreach ($definition->dependsOn() as $dependency) {
            if (! isset($this->copied[$dependency])) {
                throw new InvalidArgumentException("Training clone: [{$table}] points at [{$dependency}], which must be copied earlier in the plan.");
            }
        }

        $this->copied[$table] = $definition;

        return $this;
    }

    public function skip(string $table, string $reason): self
    {
        $this->assertNew($table);

        if (trim($reason) === '') {
            throw new InvalidArgumentException("Training clone: [{$table}] is not copied, so it needs a reason.");
        }

        $this->notCopied[$table] = trim($reason);

        return $this;
    }

    /** @return array<string, CloneTable> */
    public function copiedTables(): array
    {
        return $this->copied;
    }

    /**
     * The tables not copied, the package's own included, with their reasons.
     *
     * @return array<string, string>
     */
    public function notCopiedTables(): array
    {
        $own = array_diff_key(self::PACKAGE_TABLES, $this->copied);

        return $this->notCopied + $own;
    }

    public function decides(string $table): bool
    {
        return isset($this->copied[$table]) || array_key_exists($table, $this->notCopiedTables());
    }

    private function assertNew(string $table): void
    {
        if (trim($table) === '') {
            throw new InvalidArgumentException('Training clone: a table needs a name.');
        }

        if (isset($this->copied[$table]) || isset($this->notCopied[$table])) {
            throw new InvalidArgumentException("Training clone: [{$table}] is named more than once.");
        }
    }
}

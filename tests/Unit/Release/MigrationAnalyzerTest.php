<?php

declare(strict_types=1);

namespace Unified\SsoClient\Tests\Unit\Release;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Unified\SsoClient\Release\Migrations\Finding;
use Unified\SsoClient\Release\Migrations\MigrationAnalyzer;

class MigrationAnalyzerTest extends TestCase
{
    /**
     * @param  list<string>  $newTables
     * @return list<string> "line rule" for each finding, plus " allowed" when an allow comment covers it
     */
    private function findings(string $fixture, array $newTables = []): array
    {
        $code = (string) file_get_contents(__DIR__.'/../../Fixtures/migrations/'.$fixture.'.php');

        return array_map(
            fn (Finding $f): string => $f->line.' '.$f->rule.($f->isAllowed() ? ' allowed' : ''),
            (new MigrationAnalyzer)->analyze($code, $fixture.'.php', $newTables),
        );
    }

    public function test_a_new_table_is_fine_with_any_columns_and_keys(): void
    {
        $this->assertSame([], $this->findings('new_table'));
    }

    public function test_nullable_defaulted_and_indexed_additions_are_fine(): void
    {
        $this->assertSame([], $this->findings('additive'));
    }

    public function test_drops_and_renames_are_flagged(): void
    {
        $this->assertSame([
            '11 drop-table',
            '12 drop-table',
            '13 rename-table',
            '16 drop-column',
            '17 rename-column',
            '18 drop-column',
            '21 drop-column',
        ], $this->findings('drops_and_renames'));
    }

    public function test_a_column_stable_cannot_insert_without_is_flagged(): void
    {
        $this->assertSame([
            '12 not-null-column',
            '13 not-null-column',
            '13 foreign-key',
            '14 not-null',
            '15 not-null-column',
        ], $this->findings('not_null_column'));
    }

    public function test_change_is_always_flagged_with_any_constraint_it_tightens(): void
    {
        $this->assertSame([
            '12 change-column',
            '13 change-column',
            '13 not-null',
            '14 change-column',
            '14 unique-index',
        ], $this->findings('change_column'));
    }

    public function test_unique_primary_and_foreign_keys_on_existing_columns_are_flagged(): void
    {
        $this->assertSame([
            '12 unique-index',
            '13 foreign-key',
            '14 unique-index',
            '15 unique-index',
        ], $this->findings('constraints'));
    }

    public function test_a_key_that_includes_a_new_nullable_column_is_fine_even_from_another_closure(): void
    {
        $this->assertSame(['20 unique-index'], $this->findings('keys_on_new_columns'));
    }

    public function test_raw_sql_that_alters_drops_renames_or_truncates_is_flagged(): void
    {
        $this->assertSame([
            '10 raw-sql',
            '11 raw-sql',
            '14 raw-sql',
            '15 raw-sql-unreadable',
        ], $this->findings('raw_sql'));
    }

    public function test_an_allow_comment_needs_the_right_rule_and_a_reason(): void
    {
        $this->assertSame([
            '13 drop-column allowed',
            '16 rename-column',
            '19 rename-column',
        ], $this->findings('allowed'));

        $code = (string) file_get_contents(__DIR__.'/../../Fixtures/migrations/allowed.php');
        $findings = (new MigrationAnalyzer)->analyze($code, 'allowed.php');

        $this->assertSame('stable stopped reading legacy_notes in release 2026.11.02', $findings[0]->allowedBecause);
        $this->assertNull($findings[1]->note);
        $this->assertStringContainsString('release-check: allow <rule> - <reason>', (string) $findings[2]->note);
    }

    public function test_only_up_is_read(): void
    {
        $rules = array_column(array_map(fn (string $f): array => ['rule' => explode(' ', $f)[1]], $this->findings('additive')), 'rule');

        $this->assertNotContains('drop-column', $rules);
    }

    public function test_a_table_created_elsewhere_in_the_release_is_not_existing(): void
    {
        $this->assertSame([], $this->findings('not_null_column', ['trucks']));
        $this->assertSame(['widgets'], MigrationAnalyzer::createdTables((string) file_get_contents(__DIR__.'/../../Fixtures/migrations/new_table.php')));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function editedFiles(): array
    {
        return [
            'plain edit' => ["<?php\n\nreturn new class {};\n", false],
            'allowed edit' => ["<?php\n\n// release-check: allow edited-migration - fixes a typo in a comment only\nreturn new class {};\n", true],
        ];
    }

    #[DataProvider('editedFiles')]
    public function test_an_edited_migration_is_one_finding_for_the_file(string $code, bool $allowed): void
    {
        $finding = (new MigrationAnalyzer)->editedFinding($code, 'database/migrations/x.php');

        $this->assertSame('edited-migration', $finding->rule);
        $this->assertSame(1, $finding->line);
        $this->assertSame($allowed, $finding->isAllowed());
    }

    public function test_every_rule_has_a_one_sentence_reason(): void
    {
        foreach (MigrationAnalyzer::RULES as $rule => $reason) {
            $this->assertMatchesRegularExpression('/^[a-z-]+$/', $rule);
            $this->assertStringEndsWith('.', $reason);
        }
    }
}

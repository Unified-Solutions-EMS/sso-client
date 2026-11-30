<?php

declare(strict_types=1);

namespace Unified\SsoClient\Console;

use Illuminate\Console\Command;
use RuntimeException;
use Unified\SsoClient\Release\Migrations\Finding;
use Unified\SsoClient\Release\Migrations\MigrationAnalyzer;
use Unified\SsoClient\Release\Migrations\MigrationChanges;

/**
 * Stable and beta run on one database, so every migration that reaches beta
 * must leave stable's code working. This reads the migrations added or edited
 * since the base ref (never connecting to a database) and fails on anything
 * that drops, renames or tightens what stable relies on.
 */
class CheckMigrationsCommand extends Command
{
    protected $signature = 'release:check-migrations
        {--base=origin/main : The ref the stable release is built from}
        {--path=database/migrations : Migration directory, relative to the app root}
        {--format=text : text or json}';

    protected $description = 'Fail when a migration added since the stable release would break stable on the shared database.';

    public function handle(): int
    {
        $base = $this->stringOption('base', 'origin/main');
        $path = trim($this->stringOption('path', 'database/migrations'), '/');
        $json = $this->option('format') === 'json';

        try {
            $changes = (new MigrationChanges(base_path(), $base, $path))->find();
        } catch (RuntimeException $e) {
            if ($json) {
                $this->line((string) json_encode(['base' => $base, 'error' => $e->getMessage()], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            } else {
                $this->error($e->getMessage());
            }

            return self::INVALID;
        }

        $findings = $this->findings($changes, new MigrationChanges(base_path(), $base, $path));
        $blocked = array_values(array_filter($findings, fn (Finding $f): bool => ! $f->isAllowed()));
        $allowed = array_values(array_filter($findings, fn (Finding $f): bool => $f->isAllowed()));

        if ($json) {
            $this->line((string) json_encode([
                'base' => $base,
                'path' => $path,
                'added' => $changes['added'],
                'edited' => $changes['edited'],
                'failed' => $blocked !== [],
                'findings' => array_map(fn (Finding $f): array => $f->toArray(), $findings),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->report($base, $changes, $blocked, $allowed);
        }

        return $blocked === [] ? self::SUCCESS : self::FAILURE;
    }

    private function stringOption(string $name, string $default): string
    {
        $value = $this->option($name);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    /**
     * @param  array{added: list<string>, edited: list<string>}  $changes
     * @return list<Finding>
     */
    private function findings(array $changes, MigrationChanges $reader): array
    {
        $sources = [];
        foreach ($changes['added'] as $file) {
            $sources[$file] = (string) $reader->read($file);
        }

        $newTables = [];
        foreach ($sources as $code) {
            array_push($newTables, ...MigrationAnalyzer::createdTables($code));
        }

        $findings = [];
        foreach ($sources as $file => $code) {
            array_push($findings, ...(new MigrationAnalyzer)->analyze($code, $file, $newTables));
        }

        foreach ($changes['edited'] as $file) {
            $findings[] = (new MigrationAnalyzer)->editedFinding((string) $reader->read($file), $file);
        }

        return $findings;
    }

    /**
     * @param  array{added: list<string>, edited: list<string>}  $changes
     * @param  list<Finding>  $blocked
     * @param  list<Finding>  $allowed
     */
    private function report(string $base, array $changes, array $blocked, array $allowed): void
    {
        $count = count($changes['added']) + count($changes['edited']);
        $this->line("Checked {$count} migration file(s) added or edited since {$base}.");

        if ($blocked !== []) {
            $this->newLine();
            $this->error(' BLOCKED: '.count($blocked).' change(s) would break the stable release on the shared database ');
            $this->printFindings($blocked);
            $this->newLine();
            $this->line('Make the change additive (see the release discipline docs in unified/sso-client), or, after a');
            $this->line('person has confirmed stable keeps working, put this line directly above the statement:');
            $this->line('    // release-check: allow <rule> - <why the stable release still works>');
        }

        if ($allowed !== []) {
            $this->newLine();
            $this->warn(' !!! ALLOWED BY COMMENT: A PERSON MUST CONFIRM THE STABLE RELEASE STILL WORKS !!! ');
            $this->line('These migrations are high risk: review them line by line against the stable release before merging.');
            $this->printFindings($allowed);
        }

        if ($blocked === [] && $allowed === []) {
            $this->info('No unsafe migrations found.');
        }
    }

    /**
     * @param  list<Finding>  $findings
     */
    private function printFindings(array $findings): void
    {
        foreach ($findings as $finding) {
            $this->line("  {$finding->file}:{$finding->line}  [{$finding->rule}] {$finding->reason}");

            if ($finding->allowedBecause !== null) {
                $this->line("      allowed because: {$finding->allowedBecause}");
            }

            if ($finding->note !== null) {
                $this->line("      note: {$finding->note}");
            }
        }
    }
}

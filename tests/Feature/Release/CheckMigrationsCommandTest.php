<?php

declare(strict_types=1);

namespace Unified\SsoClient\Tests\Feature\Release;

use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Process\Process;
use Unified\SsoClient\Tests\TestCase;

class CheckMigrationsCommandTest extends TestCase
{
    private string $repo;

    private string $originalBasePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalBasePath = $this->app->basePath();
        $this->repo = sys_get_temp_dir().'/sso-release-check-'.bin2hex(random_bytes(6));
        mkdir($this->repo.'/database/migrations', 0777, true);

        $this->git('init', '-q', '-b', 'main');
        $this->git('config', 'user.email', 'test@example.com');
        $this->git('config', 'user.name', 'Test');
        $this->git('config', 'commit.gpgsign', 'false');
        $this->putFixture('2026_01_01_000000_create_trucks_table.php', 'new_table');
        $this->commit('stable');
        $this->git('checkout', '-q', '-b', 'alpha');

        $this->app->setBasePath($this->repo);
    }

    protected function tearDown(): void
    {
        $this->app->setBasePath($this->originalBasePath);
        (new Process(['rm', '-rf', $this->repo]))->run();

        parent::tearDown();
    }

    public function test_no_changes_passes(): void
    {
        $this->artisan('release:check-migrations', ['--base' => 'main'])
            ->expectsOutputToContain('No unsafe migrations found.')
            ->assertExitCode(0);
    }

    public function test_an_unsafe_committed_migration_fails_with_file_line_and_reason(): void
    {
        $this->putFixture('2026_02_01_000000_drop_stuff.php', 'drops_and_renames');
        $this->commit('drop');

        $this->artisan('release:check-migrations', ['--base' => 'main'])
            ->expectsOutputToContain('BLOCKED: 7 change(s)')
            ->expectsOutputToContain('database/migrations/2026_02_01_000000_drop_stuff.php:16  [drop-column]')
            ->assertExitCode(1);
    }

    public function test_untracked_and_additive_migrations_are_read_and_pass(): void
    {
        $this->putFixture('2026_02_01_000000_add_nickname.php', 'additive');

        $this->artisan('release:check-migrations', ['--base' => 'main'])
            ->expectsOutputToContain('Checked 1 migration file(s)')
            ->assertExitCode(0);
    }

    public function test_a_table_created_by_another_migration_in_the_release_is_new(): void
    {
        $this->putFixture('2026_02_01_000000_create.php', 'new_table');
        file_put_contents($this->repo.'/database/migrations/2026_02_01_000000_create.php', str_replace("'widgets'", "'trucks'", (string) file_get_contents($this->repo.'/database/migrations/2026_02_01_000000_create.php')));
        $this->putFixture('2026_02_02_000000_columns.php', 'not_null_column');

        $this->artisan('release:check-migrations', ['--base' => 'main'])->assertExitCode(0);
    }

    public function test_editing_a_migration_on_the_base_ref_fails(): void
    {
        file_put_contents($this->repo.'/database/migrations/2026_01_01_000000_create_trucks_table.php', "\n// tweak\n", FILE_APPEND);
        $this->commit('edit');

        $this->artisan('release:check-migrations', ['--base' => 'main'])
            ->expectsOutputToContain('2026_01_01_000000_create_trucks_table.php:1  [edited-migration]')
            ->assertExitCode(1);
    }

    public function test_an_allowed_finding_is_printed_loudly_and_passes(): void
    {
        $code = "<?php\n\nuse Illuminate\\Support\\Facades\\Schema;\n\nreturn new class {\n    public function up(): void\n    {\n        // release-check: allow drop-table - stable stopped using it in 2026.11\n        Schema::drop('old');\n    }\n};\n";
        file_put_contents($this->repo.'/database/migrations/2026_02_01_000000_drop_old.php', $code);

        $this->artisan('release:check-migrations', ['--base' => 'main'])
            ->expectsOutputToContain('ALLOWED BY COMMENT: A PERSON MUST CONFIRM THE STABLE RELEASE STILL WORKS')
            ->expectsOutputToContain('allowed because: stable stopped using it in 2026.11')
            ->assertExitCode(0);
    }

    public function test_json_output(): void
    {
        $this->putFixture('2026_02_01_000000_raw.php', 'raw_sql');

        $exit = Artisan::call('release:check-migrations', ['--base' => 'main', '--format' => 'json']);
        $json = json_decode(Artisan::output(), true);

        $this->assertSame(1, $exit);
        $this->assertTrue($json['failed']);
        $this->assertSame(['database/migrations/2026_02_01_000000_raw.php'], $json['added']);
        $this->assertSame(['raw-sql', 'raw-sql', 'raw-sql', 'raw-sql-unreadable'], array_column($json['findings'], 'rule'));
        $this->assertSame(10, $json['findings'][0]['line']);
        $this->assertFalse($json['findings'][0]['allowed']);
    }

    public function test_a_missing_base_ref_is_a_clear_error(): void
    {
        $this->artisan('release:check-migrations', ['--base' => 'origin/main'])
            ->expectsOutputToContain('The base ref origin/main does not exist here')
            ->assertExitCode(2);
    }

    public function test_a_shallow_checkout_is_a_clear_error(): void
    {
        $this->commit('second', allowEmpty: true);
        $shallow = $this->repo.'-shallow';
        (new Process(['git', 'clone', '-q', '--depth', '1', '--branch', 'alpha', 'file://'.$this->repo, $shallow]))->mustRun();
        $this->app->setBasePath($shallow);

        try {
            $this->artisan('release:check-migrations', ['--base' => 'origin/alpha'])
                ->expectsOutputToContain('This checkout is shallow')
                ->assertExitCode(2);
        } finally {
            (new Process(['rm', '-rf', $shallow]))->run();
        }
    }

    private function putFixture(string $name, string $fixture): void
    {
        copy(__DIR__.'/../../Fixtures/migrations/'.$fixture.'.php', $this->repo.'/database/migrations/'.$name);
    }

    private function commit(string $message, bool $allowEmpty = false): void
    {
        $this->git('add', '-A');
        $this->git('commit', '-q', '-m', $message, ...($allowEmpty ? ['--allow-empty'] : []));
    }

    private function git(string ...$arguments): void
    {
        (new Process(['git', ...$arguments], $this->repo))->mustRun();
    }
}

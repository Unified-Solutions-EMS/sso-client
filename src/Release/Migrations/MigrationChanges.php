<?php

declare(strict_types=1);

namespace Unified\SsoClient\Release\Migrations;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The migration files this checkout adds or edits relative to a base ref.
 *
 * Compares the working tree against the merge base of the base ref and HEAD,
 * so a CI checkout and a local one with uncommitted or untracked migrations
 * are judged the same way. A file already on the base ref with the same
 * content (a hotfix cherry-picked to both) is not a change.
 */
final class MigrationChanges
{
    public function __construct(
        private readonly string $repository,
        private readonly string $base,
        private readonly string $path,
    ) {}

    /**
     * @return array{added: list<string>, edited: list<string>}
     *
     * @throws RuntimeException with a message for a person
     */
    public function find(): array
    {
        if ($this->git(['rev-parse', '--is-inside-work-tree'], false) !== 'true') {
            throw new RuntimeException("{$this->repository} is not a git checkout.");
        }

        if ($this->git(['rev-parse', '--is-shallow-repository'], false) === 'true') {
            throw new RuntimeException('This checkout is shallow, so the migrations on '.$this->base.' cannot be compared. Fetch full history (actions/checkout with fetch-depth: 0, or git fetch --unshallow).');
        }

        if ($this->git(['rev-parse', '--verify', '--quiet', $this->base.'^{commit}'], false) === null) {
            throw new RuntimeException("The base ref {$this->base} does not exist here. Fetch it first (git fetch origin main) or pass --base.");
        }

        $mergeBase = $this->git(['merge-base', $this->base, 'HEAD'], false);
        if ($mergeBase === null || $mergeBase === '') {
            throw new RuntimeException("{$this->base} and HEAD share no history, so there is nothing to compare against.");
        }

        $changed = $this->git(['diff', '--name-status', '--no-renames', $mergeBase, '--', $this->path]) ?? '';
        $untracked = $this->git(['ls-files', '--others', '--exclude-standard', '--', $this->path]) ?? '';

        $files = [];
        foreach (array_filter(explode("\n", $changed)) as $line) {
            [$status, $file] = array_pad(explode("\t", $line, 2), 2, '');
            $files[$file] = $status[0];
        }
        foreach (array_filter(explode("\n", $untracked)) as $file) {
            $files[$file] = 'A';
        }

        $added = [];
        $edited = [];
        ksort($files);

        foreach ($files as $file => $status) {
            if (! str_ends_with($file, '.php')) {
                continue;
            }

            $onBase = $this->git(['show', $this->base.':'.$file], false, false);
            $local = $this->read($file);

            if ($onBase === null) {
                if ($local !== null) {
                    $added[] = $file;
                }

                continue;
            }

            if ($local !== $onBase) {
                $edited[] = $file;
            }
        }

        return ['added' => $added, 'edited' => $edited];
    }

    public function read(string $file): ?string
    {
        $full = $this->repository.DIRECTORY_SEPARATOR.$file;

        return is_file($full) ? (string) file_get_contents($full) : null;
    }

    /**
     * @param  list<string>  $arguments
     */
    private function git(array $arguments, bool $mustSucceed = true, bool $trim = true): ?string
    {
        $process = new Process(['git', ...$arguments], $this->repository);
        $process->run();

        if (! $process->isSuccessful()) {
            if ($mustSucceed) {
                throw new RuntimeException('git '.implode(' ', $arguments).' failed: '.trim($process->getErrorOutput()));
            }

            return null;
        }

        return $trim ? trim($process->getOutput()) : $process->getOutput();
    }
}

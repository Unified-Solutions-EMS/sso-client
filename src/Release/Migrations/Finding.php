<?php

declare(strict_types=1);

namespace Unified\SsoClient\Release\Migrations;

/**
 * One statement in a migration that the stable release, still running on the
 * same database, may not survive.
 */
final class Finding
{
    public function __construct(
        public readonly string $file,
        public readonly int $line,
        public readonly string $rule,
        public readonly string $reason,
        public readonly ?string $allowedBecause = null,
        public readonly ?string $note = null,
    ) {}

    public function isAllowed(): bool
    {
        return $this->allowedBecause !== null;
    }

    public function withFile(string $file): self
    {
        return new self($file, $this->line, $this->rule, $this->reason, $this->allowedBecause, $this->note);
    }

    /**
     * @return array{file: string, line: int, rule: string, reason: string, allowed: bool, allowed_because: ?string, note: ?string}
     */
    public function toArray(): array
    {
        return [
            'file' => $this->file,
            'line' => $this->line,
            'rule' => $this->rule,
            'reason' => $this->reason,
            'allowed' => $this->isAllowed(),
            'allowed_because' => $this->allowedBecause,
            'note' => $this->note,
        ];
    }
}

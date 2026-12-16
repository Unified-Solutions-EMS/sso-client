<?php

declare(strict_types=1);

namespace Unified\SsoClient\Training\Clone;

/**
 * What a column transform can ask while a training clone runs: the two
 * companies, and which copy a main-agency row (or SSO list row) became.
 */
final class CloneContext
{
    /** Returned by a transform to leave the row out. */
    public const SKIP_ROW = "\0unified-training-clone-skip-row";

    /** @var array<string, array<string, string>> table => [source id => copy id] */
    private array $copies = [];

    /**
     * @param  array<string, array<string, string>>  $ssoIdMap  entity => [main SSO id => training SSO id]
     */
    public function __construct(
        public readonly int|string $mainCompanyId,
        public readonly int|string $trainingCompanyId,
        private readonly array $ssoIdMap = [],
    ) {}

    /** @internal the runner records each copy here */
    public function record(string $table, int|string $sourceId, int|string $copyId): void
    {
        $this->copies[$table][(string) $sourceId] = (string) $copyId;
    }

    /**
     * @internal
     *
     * @return array<string, string> source id => copy id
     */
    public function copiesOf(string $table): array
    {
        return $this->copies[$table] ?? [];
    }

    /** The id of the copy of a main-agency row of a table copied earlier, or null. */
    public function copyOf(string $table, int|string|null $sourceId): ?string
    {
        if ($sourceId === null || $sourceId === '') {
            return null;
        }

        return $this->copies[$table][(string) $sourceId] ?? null;
    }

    /** The training account's SSO id for a main agency's SSO list row, or null. */
    public function trainingSsoId(string $entity, int|string|null $mainSsoId): ?string
    {
        if ($mainSsoId === null || $mainSsoId === '') {
            return null;
        }

        $value = $this->ssoIdMap[$entity][(string) $mainSsoId] ?? null;

        return $value === null ? null : (string) $value;
    }
}

<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Immutable storage port for approved document layout snapshots pinned to a revision and approval.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
interface ApprovedLayoutStore
{
    /**
     * @param  list<array<string, mixed>>  $sourceDigests
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    public function capture(
        int|string $tenantId,
        int|string $documentId,
        int|string $revisionId,
        string $approvalId,
        ?string $holdId,
        int $generation,
        int $position,
        string $contentHash,
        int $schemaVersion,
        string $projection,
        string $profileId,
        ?string $templateVersion,
        array $sourceDigests,
        array $snapshot,
        bool $requiredLayout,
        string $createdBySubject,
    ): array;

    /**
     * @return array<string, mixed>|null
     */
    public function find(
        int|string $tenantId,
        int|string $documentId,
        int|string $revisionId,
        string $approvalId,
    ): ?array;
}

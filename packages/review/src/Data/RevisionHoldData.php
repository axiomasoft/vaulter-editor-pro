<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Data;

use DateTimeImmutable;
use Packman\Attributes\Api;
use Vaulter\EditorPro\Review\Enums\HoldReason;

/** Immutable representation of a multi-reason revision retention hold (`v_document_revision_holds`). */
#[Api(since: '1.0')]
final readonly class RevisionHoldData
{
    public function __construct(
        public string $id,
        public string $documentId,
        public string $revisionId,
        public HoldReason $holdReason,
        public string $ownerType,
        public string $ownerRef,
        public int $sourceGeneration,
        public int $sourcePosition,
        public ?string $contentSha256,
        public string $heldBySubject,
        public DateTimeImmutable $heldAt,
        public ?DateTimeImmutable $expiresAt = null,
        public ?DateTimeImmutable $releasedAt = null,
        public ?string $releasedBySubject = null,
    ) {}

    public function isActive(?DateTimeImmutable $now = null): bool
    {
        if ($this->releasedAt !== null) {
            return false;
        }
        if ($this->expiresAt === null) {
            return true;
        }

        return $this->expiresAt > ($now ?? new DateTimeImmutable);
    }
}

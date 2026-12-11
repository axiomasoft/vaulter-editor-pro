<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Data;

use DateTimeImmutable;
use Packman\Attributes\Api;
use Vaulter\EditorPro\Review\Enums\ApprovalState;

/** Immutable representation of an external approval binding (`v_document_revision_approvals`). */
#[Api(since: '1.0')]
final readonly class RevisionApprovalData
{
    /**
     * @param  list<ApprovalSourceData>  $sources
     */
    public function __construct(
        public string $id,
        public string $documentId,
        public string $revisionId,
        public ?string $holdId,
        public string $externalSystem,
        public string $externalAssignmentId,
        public ?string $anchorBlockId,
        public ?string $anchorCommentId,
        public ApprovalState $state,
        public int $sourceVersion,
        public string $eventHash,
        public string $requestedBySubject,
        public string $assigneeSubject,
        public ?DateTimeImmutable $dueAt,
        public ?string $decidedBySubject,
        public ?DateTimeImmutable $decidedAt,
        public ?string $decisionNote,
        public string $snapshotDigest,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
        public array $sources = [],
    ) {}
}

<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Contracts;

use DateTimeImmutable;

final readonly class OfficeMirrorState
{
    public function __construct(
        public string $tenantId,
        public string $projectId,
        public string $resourceId,
        public string $documentId,
        public string $proposalId,
        public int $sourceVersion,
        public MirrorPhase $phase,
        public string $initiatorSubject,
        public ?string $decidedBySubject,
        public ?DateTimeImmutable $decidedAt,
        public DateTimeImmutable $occurredAt,
        public int $generation,
        public int $basePosition,
        public int $schemaVersion,
        public string $planDigest,
        public ?string $receiptId,
        public ?MirrorTextTarget $target,
        public ?string $reason = null,
        public ?string $legacyAuthorSubject = null,
        public ?string $executorSubject = null,
        public ?string $decisionId = null,
        public ?string $commandId = null,
    ) {}
}

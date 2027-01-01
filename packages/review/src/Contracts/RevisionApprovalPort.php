<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Contracts;

use Packman\Attributes\Api;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Vaulter\Documents\Data\Snapshots\DocumentRevisionSnapshot;
use Vaulter\Drive\Data\Snapshots\NodeSnapshot;
use Vaulter\EditorPro\Review\Data\BindRevisionApprovalInput;
use Vaulter\EditorPro\Review\Data\RecordApprovalOutcomeInput;
use Vaulter\EditorPro\Review\Data\RevisionApprovalData;

/**
 * External approval / workflow binding SPI allowing host workflow engines (e.g. Vaulter AI or
 * Project Office) to bind assignments to immutable revisions and advance outcomes monotonically.
 */
#[Api(since: '1.0')]
#[Spi(kind: SpiKind::Call, since: '1.0')]
interface RevisionApprovalPort
{
    public function bind(
        NodeSnapshot|string|int $document,
        DocumentRevisionSnapshot|string|int $revision,
        BindRevisionApprovalInput $input,
    ): RevisionApprovalData;

    public function recordOutcome(
        NodeSnapshot|string|int $document,
        string $approvalId,
        RecordApprovalOutcomeInput $input,
    ): RevisionApprovalData;

    public function releaseRetention(
        NodeSnapshot|string|int $document,
        string $approvalId,
        ?string $reason = null,
    ): RevisionApprovalData;

    /** @return list<RevisionApprovalData> */
    public function list(NodeSnapshot|string|int $document): array;

    public function findByExternal(
        NodeSnapshot|string|int $document,
        string $externalSystem,
        string $externalAssignmentId,
    ): ?RevisionApprovalData;
}

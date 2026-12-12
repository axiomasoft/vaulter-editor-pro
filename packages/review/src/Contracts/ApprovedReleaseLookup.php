<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Vaulter\EditorPro\Review\Data\RevisionApprovalData;

/** Reads an approved revision binding and its active hold for a release commit. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
interface ApprovedReleaseLookup
{
    public function approvedForRelease(
        string $approvalId,
        string $documentId,
        string $revisionId,
        ?string $contentHash,
        bool $lock,
    ): ?RevisionApprovalData;
}

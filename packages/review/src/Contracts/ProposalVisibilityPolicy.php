<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Contracts;

use Vaulter\Drive\Operations\DriveContext;

interface ProposalVisibilityPolicy
{
    /** Apply for the current viewer before lists, counts, previews, history and export. */
    public function canRead(DriveContext $viewer, string $documentId, string $proposalId, string $blockId): bool;
}

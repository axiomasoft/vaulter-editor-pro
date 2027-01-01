<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Contracts;

use Vaulter\Drive\Operations\DriveContext;

interface BatchProposalVisibilityPolicy extends ProposalVisibilityPolicy
{
    /**
     * Check every proposal and block pair in one lookup. Deny missing or unreadable pairs.
     *
     * @param  list<array{office_proposal_id:string,target_block_id:string}>  $targets
     */
    public function canReadAll(DriveContext $viewer, string $documentId, array $targets): bool;
}

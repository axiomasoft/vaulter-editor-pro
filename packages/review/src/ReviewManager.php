<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review;

use Packman\Attributes\Api;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\EditorPro\Review\Operations\AnchoredCommentOperations;
use Vaulter\EditorPro\Review\Operations\RevisionApprovalOperations;
use Vaulter\EditorPro\Review\Operations\RevisionHoldOperations;
use Vaulter\EditorPro\Review\Operations\RevisionPinOperations;
use Vaulter\EditorPro\Review\Operations\SuggestionOperations;

/**
 * Public entrypoint for Vaulter Editor Pro Review operations on a drive:
 * revision pins, multi-owner holds, approvals, comments, and text suggestions.
 */
#[Api(since: '1.0')]
final readonly class ReviewManager
{
    public function pins(DriveHandle $drive): RevisionPinOperations
    {
        return $drive->extension(RevisionPinOperations::class);
    }

    public function holds(DriveHandle $drive): RevisionHoldOperations
    {
        return $drive->extension(RevisionHoldOperations::class);
    }

    public function approvals(DriveHandle $drive): RevisionApprovalOperations
    {
        return $drive->extension(RevisionApprovalOperations::class);
    }

    public function comments(DriveHandle $drive): AnchoredCommentOperations
    {
        return $drive->extension(AnchoredCommentOperations::class);
    }

    public function suggestions(DriveHandle $drive): SuggestionOperations
    {
        return $drive->extension(SuggestionOperations::class);
    }
}

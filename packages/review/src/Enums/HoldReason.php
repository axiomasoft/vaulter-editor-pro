<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Enums;

use Packman\Attributes\Api;

/** Reasons a document revision can be held against compaction or pruning. */
#[Api(since: '1.0')]
enum HoldReason: string
{
    case ManualVersion = 'manual_version';
    case ReviewBase = 'review_base';
    case CommentHistory = 'comment_history';
    case ExchangeSource = 'exchange_source';
    case ApprovalAssignment = 'approval_assignment';
    case ReleasedReport = 'released_report';

    public static function fromPinReason(PinReason $reason): self
    {
        return match ($reason) {
            PinReason::ManualVersion => self::ManualVersion,
            PinReason::ReviewBase => self::ReviewBase,
            PinReason::CommentHistory => self::CommentHistory,
            PinReason::ExchangeSource => self::ExchangeSource,
        };
    }
}

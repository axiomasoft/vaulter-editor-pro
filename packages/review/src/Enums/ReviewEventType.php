<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Enums;

use Packman\Attributes\Api;
use Vaulter\Attributes\EventSpec;
use Vaulter\Attributes\Label;
use Vaulter\Events\Concerns\DescribesEvent;
use Vaulter\Events\EventTypeContract;

/**
 * Domain event types emitted by `vaulter-editor-pro-review` to the Vaulter outbox.
 */
#[Api(since: '1.0')]
enum ReviewEventType: string implements EventTypeContract
{
    use DescribesEvent;

    #[Label('Revision hold acquired')]
    #[EventSpec(
        subject: 'node',
        data: ['hold_id' => 'string', 'revision_id' => 'string', 'hold_reason' => 'string', 'owner_type' => 'string', 'owner_ref' => 'string'],
        activity: false,
        external: true,
        journal: null,
        description: 'A named retention hold was acquired on a document revision.',
    )]
    case HoldAcquired = 'review.hold.acquired';

    #[Label('Revision hold released')]
    #[EventSpec(
        subject: 'node',
        data: ['hold_id' => 'string', 'revision_id' => 'string', 'hold_reason' => 'string', 'owner_type' => 'string', 'owner_ref' => 'string', 'released_retention' => 'bool'],
        activity: false,
        external: true,
        journal: null,
        description: 'A revision retention hold was released.',
    )]
    case HoldReleased = 'review.hold.released';

    #[Label('Revision approval bound')]
    #[EventSpec(
        subject: 'node',
        data: ['approval_id' => 'string', 'revision_id' => 'string', 'hold_id?' => 'string', 'external_system' => 'string', 'external_assignment_id' => 'string', 'state' => 'string', 'snapshot_digest' => 'string'],
        activity: false,
        external: true,
        journal: null,
        description: 'An external approval assignment was bound to an immutable document revision.',
    )]
    case ApprovalBound = 'review.approval.bound';

    #[Label('Revision approval decided')]
    #[EventSpec(
        subject: 'node',
        data: ['approval_id' => 'string', 'revision_id' => 'string', 'external_system' => 'string', 'external_assignment_id' => 'string', 'state' => 'string', 'source_version' => 'int'],
        activity: false,
        external: true,
        journal: null,
        description: 'An external approval assignment received a state transition or reassignment.',
    )]
    case ApprovalDecided = 'review.approval.decided';

    #[Label('Comment anchored')]
    #[EventSpec(
        subject: 'node',
        data: ['comment_id' => 'string', 'block_id' => 'string', 'generation' => 'int', 'selector_kind' => 'string'],
        activity: false,
        external: true,
        journal: null,
        description: 'An anchored comment was created on a document node.',
    )]
    case CommentAnchored = 'review.comment.anchored';

    #[Label('Comment reanchored')]
    #[EventSpec(
        subject: 'node',
        data: ['comment_id' => 'string', 'block_id' => 'string', 'generation' => 'int', 'selector_kind' => 'string', 'anchor_version' => 'int'],
        activity: false,
        external: true,
        journal: null,
        description: 'A user selected a new target for a comment.',
    )]
    case CommentReanchored = 'review.comment.reanchored';

    #[Label('Suggestion decided')]
    #[EventSpec(
        subject: 'node',
        data: ['decision' => 'string', 'generation' => 'int', 'suggestion_ids' => 'list<string>', 'group_id?' => 'string'],
        activity: false,
        external: true,
        journal: null,
        description: 'One or more review suggestions were accepted or rejected.',
    )]
    case SuggestionDecided = 'review.suggestion.decided';
}

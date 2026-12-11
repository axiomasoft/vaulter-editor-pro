<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Override;
use Packman\Attributes\Internal;
use Vaulter\EditorPro\Review\Data\ApprovalSourceData;
use Vaulter\EditorPro\Review\Data\RevisionApprovalData;
use Vaulter\EditorPro\Review\Support\ReviewTags;

/** JSON representation of a `v_document_revision_approvals` record with companion source digests. */
#[Internal]
final class RevisionApprovalResource extends JsonResource
{
    public function __construct(RevisionApprovalData $approval)
    {
        parent::__construct($approval);
    }

    /** @return array<string, mixed> */
    #[Override]
    public function toArray(Request $request): array
    {
        /** @var RevisionApprovalData $a */
        $a = $this->resource;

        return [
            'id' => $a->id,
            'document_id' => $a->documentId,
            'revision_id' => $a->revisionId,
            'hold_id' => $a->holdId,
            'external_system' => $a->externalSystem,
            'external_assignment_id' => $a->externalAssignmentId,
            'anchor_block_id' => $a->anchorBlockId,
            'anchor_comment_id' => $a->anchorCommentId,
            'state' => $a->state->value,
            'source_version' => $a->sourceVersion,
            'event_hash' => $a->eventHash,
            'requested_by_subject' => $a->requestedBySubject,
            'assignee_subject' => $a->assigneeSubject,
            'due_at' => ReviewTags::iso($a->dueAt),
            'decided_by_subject' => $a->decidedBySubject,
            'decided_at' => ReviewTags::iso($a->decidedAt),
            'decision_note' => $a->decisionNote,
            'snapshot_digest' => $a->snapshotDigest,
            'created_at' => ReviewTags::iso($a->createdAt),
            'updated_at' => ReviewTags::iso($a->updatedAt),
            'sources' => array_map(
                static fn (ApprovalSourceData $s): array => [
                    'id' => $s->id,
                    'source_kind' => $s->sourceKind,
                    'source_node_id' => $s->sourceNodeId,
                    'source_revision_id' => $s->sourceRevisionId,
                    'source_selector' => $s->sourceSelector,
                    'resolved_value' => $s->resolvedValue,
                    'value_sha256' => $s->valueSha256,
                    'created_at' => ReviewTags::iso($s->createdAt),
                ],
                $a->sources,
            ),
        ];
    }
}

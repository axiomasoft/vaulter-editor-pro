<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Idempotency;

use InvalidArgumentException;
use LogicException;
use Packman\Attributes\Internal;
use Vaulter\EditorPro\Review\Data\ApprovalSourceData;
use Vaulter\EditorPro\Review\Data\RevisionApprovalData;
use Vaulter\EditorPro\Review\Enums\ApprovalState;
use Vaulter\EditorPro\Review\Support\Payload;
use Vaulter\EditorPro\Review\Support\ReceiptFields;
use Vaulter\Idempotency\ReceiptCodec;
use Vaulter\Idempotency\ResourceRef;

/** Encodes/decodes a `RevisionApprovalData` idempotency receipt. Version 1. */
#[Internal]
final readonly class RevisionApprovalReceiptCodec implements ReceiptCodec
{
    public const string KIND = 'review.revision-approval';

    public function __construct(private string $nodeId) {}

    public function kind(): string
    {
        return self::KIND;
    }

    public function version(): int
    {
        return 1;
    }

    public function encode(mixed $result): array
    {
        if (! $result instanceof RevisionApprovalData) {
            throw new InvalidArgumentException(sprintf('[Vaulter Review] %s expects RevisionApprovalData, %s given.', self::KIND, get_debug_type($result)));
        }

        return [
            'approval' => [
                'id' => $result->id,
                'document_id' => $result->documentId,
                'revision_id' => $result->revisionId,
                'hold_id' => $result->holdId,
                'external_system' => $result->externalSystem,
                'external_assignment_id' => $result->externalAssignmentId,
                'anchor_block_id' => $result->anchorBlockId,
                'anchor_comment_id' => $result->anchorCommentId,
                'state' => $result->state->value,
                'source_version' => $result->sourceVersion,
                'event_hash' => $result->eventHash,
                'requested_by_subject' => $result->requestedBySubject,
                'assignee_subject' => $result->assigneeSubject,
                'due_at' => $result->dueAt?->format(ReceiptFields::TIME_FORMAT),
                'decided_by_subject' => $result->decidedBySubject,
                'decided_at' => $result->decidedAt?->format(ReceiptFields::TIME_FORMAT),
                'decision_note' => $result->decisionNote,
                'snapshot_digest' => $result->snapshotDigest,
                'created_at' => $result->createdAt->format(ReceiptFields::TIME_FORMAT),
                'updated_at' => $result->updatedAt->format(ReceiptFields::TIME_FORMAT),
                'sources' => array_map(
                    static fn (ApprovalSourceData $src): array => [
                        'id' => $src->id,
                        'approval_id' => $src->approvalId,
                        'source_kind' => $src->sourceKind,
                        'source_node_id' => $src->sourceNodeId,
                        'source_revision_id' => $src->sourceRevisionId,
                        'source_selector' => $src->sourceSelector,
                        'resolved_value' => $src->resolvedValue,
                        'value_sha256' => $src->valueSha256,
                        'created_at' => $src->createdAt->format(ReceiptFields::TIME_FORMAT),
                    ],
                    $result->sources,
                ),
            ],
        ];
    }

    public function decode(array $body, int $version): RevisionApprovalData
    {
        ReceiptFields::assertVersion($version, self::KIND);

        $a = $body['approval'] ?? null;
        if (! is_array($a)) {
            throw new LogicException('[Vaulter Review] Missing approval payload in receipt.');
        }

        $sourcesRaw = is_array($a['sources'] ?? null) ? $a['sources'] : [];
        $sources = [];
        foreach ($sourcesRaw as $src) {
            if (! is_array($src)) {
                continue;
            }
            $sources[] = new ApprovalSourceData(
                id: ReceiptFields::requireString($src, 'id', nonEmpty: true),
                approvalId: ReceiptFields::requireString($src, 'approval_id', nonEmpty: true),
                sourceKind: ReceiptFields::requireString($src, 'source_kind', nonEmpty: true),
                sourceNodeId: ReceiptFields::requireString($src, 'source_node_id', nonEmpty: true),
                sourceRevisionId: ReceiptFields::optionalString($src['source_revision_id'] ?? null),
                sourceSelector: Payload::stringMapOrEmpty($src['source_selector'] ?? null),
                resolvedValue: Payload::stringMapOrEmpty($src['resolved_value'] ?? null),
                valueSha256: ReceiptFields::requireString($src, 'value_sha256', nonEmpty: true),
                createdAt: ReceiptFields::parseTime(ReceiptFields::requireString($src, 'created_at', nonEmpty: true)),
            );
        }

        return new RevisionApprovalData(
            id: ReceiptFields::requireString($a, 'id', nonEmpty: true),
            documentId: ReceiptFields::requireString($a, 'document_id', nonEmpty: true),
            revisionId: ReceiptFields::requireString($a, 'revision_id', nonEmpty: true),
            holdId: ReceiptFields::optionalString($a['hold_id'] ?? null),
            externalSystem: ReceiptFields::requireString($a, 'external_system', nonEmpty: true),
            externalAssignmentId: ReceiptFields::requireString($a, 'external_assignment_id', nonEmpty: true),
            anchorBlockId: ReceiptFields::optionalString($a['anchor_block_id'] ?? null),
            anchorCommentId: ReceiptFields::optionalString($a['anchor_comment_id'] ?? null),
            state: ApprovalState::from(ReceiptFields::requireString($a, 'state', nonEmpty: true)),
            sourceVersion: ReceiptFields::requireInt($a, 'source_version'),
            eventHash: ReceiptFields::requireString($a, 'event_hash', nonEmpty: true),
            requestedBySubject: ReceiptFields::requireString($a, 'requested_by_subject', nonEmpty: true),
            assigneeSubject: ReceiptFields::requireString($a, 'assignee_subject', nonEmpty: true),
            dueAt: ReceiptFields::nullableTime($a['due_at'] ?? null),
            decidedBySubject: ReceiptFields::optionalString($a['decided_by_subject'] ?? null),
            decidedAt: ReceiptFields::nullableTime($a['decided_at'] ?? null),
            decisionNote: ReceiptFields::optionalString($a['decision_note'] ?? null),
            snapshotDigest: ReceiptFields::requireString($a, 'snapshot_digest', nonEmpty: true),
            createdAt: ReceiptFields::parseTime(ReceiptFields::requireString($a, 'created_at', nonEmpty: true)),
            updatedAt: ReceiptFields::parseTime(ReceiptFields::requireString($a, 'updated_at', nonEmpty: true)),
            sources: $sources,
        );
    }

    public function resource(mixed $result): ResourceRef
    {
        return new ResourceRef('node', $this->nodeId);
    }
}

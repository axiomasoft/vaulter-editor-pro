<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Idempotency;

use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use Packman\Attributes\Internal;
use Vaulter\EditorPro\Review\Data\ApprovalSourceData;
use Vaulter\EditorPro\Review\Data\RevisionApprovalData;
use Vaulter\EditorPro\Review\Enums\ApprovalState;
use Vaulter\Idempotency\ReceiptCodec;
use Vaulter\Idempotency\ResourceRef;

/** Encodes/decodes a `RevisionApprovalData` idempotency receipt. Version 1. */
#[Internal]
final class RevisionApprovalReceiptCodec implements ReceiptCodec
{
    public const string KIND = 'review.revision-approval';

    private const string TIME_FORMAT = 'Y-m-d\TH:i:s.uP';

    public function __construct(private readonly string $nodeId) {}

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
                'due_at' => $result->dueAt?->format(self::TIME_FORMAT),
                'decided_by_subject' => $result->decidedBySubject,
                'decided_at' => $result->decidedAt?->format(self::TIME_FORMAT),
                'decision_note' => $result->decisionNote,
                'snapshot_digest' => $result->snapshotDigest,
                'created_at' => $result->createdAt->format(self::TIME_FORMAT),
                'updated_at' => $result->updatedAt->format(self::TIME_FORMAT),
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
                        'created_at' => $src->createdAt->format(self::TIME_FORMAT),
                    ],
                    $result->sources,
                ),
            ],
        ];
    }

    public function decode(array $body, int $version): RevisionApprovalData
    {
        if ($version !== 1) {
            throw new LogicException(sprintf('[Vaulter Review] Unknown receipt version %d for %s.', $version, self::KIND));
        }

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
            /** @var array<string, mixed> $selector */
            $selector = is_array($src['source_selector'] ?? null) ? $src['source_selector'] : [];
            /** @var array<string, mixed> $resolved */
            $resolved = is_array($src['resolved_value'] ?? null) ? $src['resolved_value'] : [];
            $sources[] = new ApprovalSourceData(
                id: $this->requireString($src, 'id'),
                approvalId: $this->requireString($src, 'approval_id'),
                sourceKind: $this->requireString($src, 'source_kind'),
                sourceNodeId: $this->requireString($src, 'source_node_id'),
                sourceRevisionId: is_string($src['source_revision_id'] ?? null) ? $src['source_revision_id'] : null,
                sourceSelector: $selector,
                resolvedValue: $resolved,
                valueSha256: $this->requireString($src, 'value_sha256'),
                createdAt: $this->parseTime($this->requireString($src, 'created_at')),
            );
        }

        return new RevisionApprovalData(
            id: $this->requireString($a, 'id'),
            documentId: $this->requireString($a, 'document_id'),
            revisionId: $this->requireString($a, 'revision_id'),
            holdId: is_string($a['hold_id'] ?? null) ? $a['hold_id'] : null,
            externalSystem: $this->requireString($a, 'external_system'),
            externalAssignmentId: $this->requireString($a, 'external_assignment_id'),
            anchorBlockId: is_string($a['anchor_block_id'] ?? null) ? $a['anchor_block_id'] : null,
            anchorCommentId: is_string($a['anchor_comment_id'] ?? null) ? $a['anchor_comment_id'] : null,
            state: ApprovalState::from($this->requireString($a, 'state')),
            sourceVersion: $this->requireInt($a, 'source_version'),
            eventHash: $this->requireString($a, 'event_hash'),
            requestedBySubject: $this->requireString($a, 'requested_by_subject'),
            assigneeSubject: $this->requireString($a, 'assignee_subject'),
            dueAt: is_string($a['due_at'] ?? null) ? $this->parseTime($a['due_at']) : null,
            decidedBySubject: is_string($a['decided_by_subject'] ?? null) ? $a['decided_by_subject'] : null,
            decidedAt: is_string($a['decided_at'] ?? null) ? $this->parseTime($a['decided_at']) : null,
            decisionNote: is_string($a['decision_note'] ?? null) ? $a['decision_note'] : null,
            snapshotDigest: $this->requireString($a, 'snapshot_digest'),
            createdAt: $this->parseTime($this->requireString($a, 'created_at')),
            updatedAt: $this->parseTime($this->requireString($a, 'updated_at')),
            sources: $sources,
        );
    }

    public function resource(mixed $result): ResourceRef
    {
        return new ResourceRef('node', $this->nodeId);
    }

    /** @param array<array-key, mixed> $row */
    private function requireString(array $row, string $key): string
    {
        $v = $row[$key] ?? null;
        if (! is_string($v) || $v === '') {
            throw new LogicException(sprintf('[Vaulter Review] Missing string %s in receipt.', $key));
        }

        return $v;
    }

    /** @param array<array-key, mixed> $row */
    private function requireInt(array $row, string $key): int
    {
        $v = $row[$key] ?? null;
        if (! is_int($v)) {
            throw new LogicException(sprintf('[Vaulter Review] Missing int %s in receipt.', $key));
        }

        return $v;
    }

    private function parseTime(string $iso): DateTimeImmutable
    {
        $dt = DateTimeImmutable::createFromFormat(self::TIME_FORMAT, $iso);
        if ($dt === false) {
            $dt = DateTimeImmutable::createFromFormat(DateTimeImmutable::ATOM, $iso);
        }
        if ($dt === false) {
            throw new LogicException(sprintf('[Vaulter Review] Invalid timestamp [%s] in receipt.', $iso));
        }

        return $dt;
    }
}

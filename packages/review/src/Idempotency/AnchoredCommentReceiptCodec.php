<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Idempotency;

use InvalidArgumentException;
use LogicException;
use Packman\Attributes\Internal;
use Vaulter\Documents\Data\Snapshots\CommentSnapshot;
use Vaulter\EditorPro\Review\Data\AnchoredCommentData;
use Vaulter\EditorPro\Review\Data\CommentAnchorData;
use Vaulter\EditorPro\Review\Enums\AnchorState;
use Vaulter\EditorPro\Review\Enums\SelectorKind;
use Vaulter\EditorPro\Review\Support\Payload;
use Vaulter\EditorPro\Review\Support\ReceiptFields;
use Vaulter\Idempotency\ReceiptCodec;
use Vaulter\Idempotency\ResourceRef;

/** Encodes/decodes an `AnchoredCommentData` idempotency receipt. Version 1. */
#[Internal]
final class AnchoredCommentReceiptCodec implements ReceiptCodec
{
    public const string KIND = 'review.anchored-comment';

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
        if (! $result instanceof AnchoredCommentData) {
            throw new InvalidArgumentException(sprintf('[Vaulter Review] %s expects AnchoredCommentData, %s given.', self::KIND, get_debug_type($result)));
        }

        $c = $result->comment;
        $a = $result->anchor;

        return [
            'etag' => $result->etag,
            'edited_at' => $result->editedAt?->format(ReceiptFields::TIME_FORMAT),
            'archived_at' => $result->archivedAt?->format(ReceiptFields::TIME_FORMAT),
            'archived_by' => $result->archivedBy,
            'comment' => [
                'id' => $c->id,
                'node_id' => $c->nodeId,
                'parent_id' => $c->parentId,
                'author_type' => $c->authorType,
                'author_id' => $c->authorId,
                'body' => $c->body,
                'anchor' => $c->anchor,
                'resolved_at' => $c->resolvedAt?->format(ReceiptFields::TIME_FORMAT),
                'resolved_by' => $c->resolvedBy,
                'created_at' => $c->createdAt->format(ReceiptFields::TIME_FORMAT),
                'version' => $c->version,
            ],
            'anchor' => $a === null ? null : [
                'id' => $a->id,
                'comment_id' => $a->commentId,
                'document_id' => $a->documentId,
                'generation' => $a->generation,
                'source_position' => $a->sourcePosition,
                'schema_version' => $a->schemaVersion,
                'block_id' => $a->blockId,
                'selector_kind' => $a->selectorKindName(),
                'selector_payload' => $a->selectorPayload,
                'quote_text' => $a->quoteText,
                'anchor_state' => $a->anchorState->value,
                'version' => $a->version,
                'etag' => $a->etag,
                'created_at' => $a->createdAt->format(ReceiptFields::TIME_FORMAT),
                'updated_at' => $a->updatedAt->format(ReceiptFields::TIME_FORMAT),
            ],
        ];
    }

    public function decode(array $body, int $version): AnchoredCommentData
    {
        ReceiptFields::assertVersion($version, self::KIND);

        $c = $body['comment'] ?? null;
        if (! is_array($c)) {
            throw new LogicException('[Vaulter Review] Missing comment payload in receipt.');
        }

        $comment = new CommentSnapshot(
            id: ReceiptFields::requireString($c, 'id'),
            nodeId: ReceiptFields::requireString($c, 'node_id'),
            parentId: ReceiptFields::optionalString($c['parent_id'] ?? null),
            authorType: ReceiptFields::requireString($c, 'author_type'),
            authorId: ReceiptFields::requireString($c, 'author_id'),
            body: ReceiptFields::requireString($c, 'body'),
            anchor: is_array($c['anchor'] ?? null) ? Payload::stringMap($c['anchor']) : null,
            resolvedAt: ReceiptFields::nullableTime($c['resolved_at'] ?? null),
            resolvedBy: ReceiptFields::optionalString($c['resolved_by'] ?? null),
            createdAt: ReceiptFields::requiredTime($c['created_at'] ?? null),
            version: ReceiptFields::requireInt($c, 'version'),
        );

        $anchorData = null;
        $a = $body['anchor'] ?? null;
        if (is_array($a)) {
            $rawSelectorKind = ReceiptFields::requireString($a, 'selector_kind');
            $anchorData = new CommentAnchorData(
                id: ReceiptFields::requireString($a, 'id'),
                commentId: ReceiptFields::requireString($a, 'comment_id'),
                documentId: ReceiptFields::requireString($a, 'document_id'),
                generation: ReceiptFields::requireInt($a, 'generation'),
                sourcePosition: ReceiptFields::requireInt($a, 'source_position'),
                schemaVersion: ReceiptFields::requireInt($a, 'schema_version'),
                blockId: ReceiptFields::requireString($a, 'block_id'),
                selectorKind: SelectorKind::tryFrom($rawSelectorKind) ?? $rawSelectorKind,
                selectorPayload: Payload::stringMapOrEmpty($a['selector_payload'] ?? null),
                quoteText: ReceiptFields::requireString($a, 'quote_text'),
                anchorState: AnchorState::from(ReceiptFields::requireString($a, 'anchor_state')),
                version: ReceiptFields::requireInt($a, 'version'),
                etag: ReceiptFields::requireString($a, 'etag'),
                createdAt: ReceiptFields::requiredTime($a['created_at'] ?? null),
                updatedAt: ReceiptFields::requiredTime($a['updated_at'] ?? null),
            );
        }

        return new AnchoredCommentData(
            comment: $comment,
            anchor: $anchorData,
            etag: ReceiptFields::requireString($body, 'etag'),
            editedAt: ReceiptFields::nullableTime($body['edited_at'] ?? null),
            archivedAt: ReceiptFields::nullableTime($body['archived_at'] ?? null),
            archivedBy: ReceiptFields::optionalString($body['archived_by'] ?? null),
        );
    }

    public function resource(mixed $result): ResourceRef
    {
        if (! $result instanceof AnchoredCommentData) {
            throw new InvalidArgumentException(sprintf('[Vaulter Review] %s expects AnchoredCommentData, %s given.', self::KIND, get_debug_type($result)));
        }

        return new ResourceRef('node', $result->comment->nodeId);
    }
}

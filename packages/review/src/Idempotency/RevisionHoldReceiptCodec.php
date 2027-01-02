<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Idempotency;

use InvalidArgumentException;
use LogicException;
use Packman\Attributes\Internal;
use Vaulter\EditorPro\Review\Data\RevisionHoldData;
use Vaulter\EditorPro\Review\Enums\HoldReason;
use Vaulter\EditorPro\Review\Support\ReceiptFields;
use Vaulter\Idempotency\ReceiptCodec;
use Vaulter\Idempotency\ResourceRef;

/** Encodes/decodes a `RevisionHoldData` or release boolean idempotency receipt. Version 1. */
#[Internal]
final readonly class RevisionHoldReceiptCodec implements ReceiptCodec
{
    public const string KIND = 'review.revision-hold';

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
        if (is_bool($result)) {
            return ['type' => 'release', 'released' => $result];
        }

        if (! $result instanceof RevisionHoldData) {
            throw new InvalidArgumentException(sprintf('[Vaulter Review] %s expects RevisionHoldData|bool, %s given.', self::KIND, get_debug_type($result)));
        }

        return [
            'type' => 'hold',
            'hold' => [
                'id' => $result->id,
                'document_id' => $result->documentId,
                'revision_id' => $result->revisionId,
                'hold_reason' => $result->holdReason->value,
                'owner_type' => $result->ownerType,
                'owner_ref' => $result->ownerRef,
                'source_generation' => $result->sourceGeneration,
                'source_position' => $result->sourcePosition,
                'content_sha256' => $result->contentSha256,
                'held_by_subject' => $result->heldBySubject,
                'held_at' => $result->heldAt->format(ReceiptFields::TIME_FORMAT),
                'expires_at' => $result->expiresAt?->format(ReceiptFields::TIME_FORMAT),
                'released_at' => $result->releasedAt?->format(ReceiptFields::TIME_FORMAT),
                'released_by_subject' => $result->releasedBySubject,
            ],
        ];
    }

    public function decode(array $body, int $version): RevisionHoldData|bool
    {
        ReceiptFields::assertVersion($version, self::KIND);

        if (($body['type'] ?? null) === 'release') {
            return (bool) ($body['released'] ?? false);
        }

        $h = $body['hold'] ?? null;
        if (! is_array($h)) {
            throw new LogicException('[Vaulter Review] Missing hold payload in receipt.');
        }

        return new RevisionHoldData(
            id: ReceiptFields::requireString($h, 'id', nonEmpty: true),
            documentId: ReceiptFields::requireString($h, 'document_id', nonEmpty: true),
            revisionId: ReceiptFields::requireString($h, 'revision_id', nonEmpty: true),
            holdReason: HoldReason::from(ReceiptFields::requireString($h, 'hold_reason', nonEmpty: true)),
            ownerType: ReceiptFields::requireString($h, 'owner_type', nonEmpty: true),
            ownerRef: ReceiptFields::requireString($h, 'owner_ref', nonEmpty: true),
            sourceGeneration: ReceiptFields::requireInt($h, 'source_generation'),
            sourcePosition: ReceiptFields::requireInt($h, 'source_position'),
            contentSha256: ReceiptFields::optionalString($h['content_sha256'] ?? null),
            heldBySubject: ReceiptFields::requireString($h, 'held_by_subject', nonEmpty: true),
            heldAt: ReceiptFields::parseTime(ReceiptFields::requireString($h, 'held_at', nonEmpty: true)),
            expiresAt: ReceiptFields::nullableTime($h['expires_at'] ?? null),
            releasedAt: ReceiptFields::nullableTime($h['released_at'] ?? null),
            releasedBySubject: ReceiptFields::optionalString($h['released_by_subject'] ?? null),
        );
    }

    public function resource(mixed $result): ResourceRef
    {
        return new ResourceRef('node', $this->nodeId);
    }
}

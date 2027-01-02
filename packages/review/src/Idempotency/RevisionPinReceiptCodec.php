<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Idempotency;

use InvalidArgumentException;
use LogicException;
use Packman\Attributes\Internal;
use Vaulter\EditorPro\Review\Data\RevisionPinData;
use Vaulter\EditorPro\Review\Enums\PinReason;
use Vaulter\EditorPro\Review\Support\ReceiptFields;
use Vaulter\Idempotency\ReceiptCodec;
use Vaulter\Idempotency\ResourceRef;

/** Encodes/decodes a `RevisionPinData` or unpin status idempotency receipt. Version 1. */
#[Internal]
final readonly class RevisionPinReceiptCodec implements ReceiptCodec
{
    public const string KIND = 'review.revision-pin';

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
            return ['type' => 'unpin', 'unpinned' => $result];
        }

        if (! $result instanceof RevisionPinData) {
            throw new InvalidArgumentException(sprintf('[Vaulter Review] %s expects RevisionPinData|bool, %s given.', self::KIND, get_debug_type($result)));
        }

        return [
            'type' => 'pin',
            'pin' => [
                'revision_id' => $result->revisionId,
                'document_id' => $result->documentId,
                'pin_reason' => $result->pinReason->value,
                'source_generation' => $result->sourceGeneration,
                'source_position' => $result->sourcePosition,
                'pinned_by_subject' => $result->pinnedBySubject,
                'pinned_at' => $result->pinnedAt->format(ReceiptFields::TIME_FORMAT),
                'expires_at' => $result->expiresAt?->format(ReceiptFields::TIME_FORMAT),
            ],
        ];
    }

    public function decode(array $body, int $version): RevisionPinData|bool
    {
        ReceiptFields::assertVersion($version, self::KIND);

        if (($body['type'] ?? null) === 'unpin') {
            return (bool) ($body['unpinned'] ?? false);
        }

        $p = $body['pin'] ?? null;
        if (! is_array($p)) {
            throw new LogicException('[Vaulter Review] Missing pin payload in receipt.');
        }

        return new RevisionPinData(
            revisionId: ReceiptFields::requireString($p, 'revision_id'),
            documentId: ReceiptFields::requireString($p, 'document_id'),
            pinReason: PinReason::from(ReceiptFields::requireString($p, 'pin_reason')),
            sourceGeneration: ReceiptFields::requireInt($p, 'source_generation'),
            sourcePosition: ReceiptFields::requireInt($p, 'source_position'),
            pinnedBySubject: ReceiptFields::requireString($p, 'pinned_by_subject'),
            pinnedAt: ReceiptFields::requiredTime($p['pinned_at'] ?? null),
            expiresAt: ReceiptFields::nullableTime($p['expires_at'] ?? null),
        );
    }

    public function resource(mixed $result): ResourceRef
    {
        return new ResourceRef('node', $this->nodeId);
    }
}

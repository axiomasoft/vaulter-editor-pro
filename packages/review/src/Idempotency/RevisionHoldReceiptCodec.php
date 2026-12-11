<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Idempotency;

use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use Packman\Attributes\Internal;
use Vaulter\EditorPro\Review\Data\RevisionHoldData;
use Vaulter\EditorPro\Review\Enums\HoldReason;
use Vaulter\Idempotency\ReceiptCodec;
use Vaulter\Idempotency\ResourceRef;

/** Encodes/decodes a `RevisionHoldData` or release boolean idempotency receipt. Version 1. */
#[Internal]
final class RevisionHoldReceiptCodec implements ReceiptCodec
{
    public const string KIND = 'review.revision-hold';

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
                'held_at' => $result->heldAt->format(self::TIME_FORMAT),
                'expires_at' => $result->expiresAt?->format(self::TIME_FORMAT),
                'released_at' => $result->releasedAt?->format(self::TIME_FORMAT),
                'released_by_subject' => $result->releasedBySubject,
            ],
        ];
    }

    public function decode(array $body, int $version): RevisionHoldData|bool
    {
        if ($version !== 1) {
            throw new LogicException(sprintf('[Vaulter Review] Unknown receipt version %d for %s.', $version, self::KIND));
        }

        if (($body['type'] ?? null) === 'release') {
            return (bool) ($body['released'] ?? false);
        }

        $h = $body['hold'] ?? null;
        if (! is_array($h)) {
            throw new LogicException('[Vaulter Review] Missing hold payload in receipt.');
        }

        return new RevisionHoldData(
            id: $this->requireString($h, 'id'),
            documentId: $this->requireString($h, 'document_id'),
            revisionId: $this->requireString($h, 'revision_id'),
            holdReason: HoldReason::from($this->requireString($h, 'hold_reason')),
            ownerType: $this->requireString($h, 'owner_type'),
            ownerRef: $this->requireString($h, 'owner_ref'),
            sourceGeneration: $this->requireInt($h, 'source_generation'),
            sourcePosition: $this->requireInt($h, 'source_position'),
            contentSha256: is_string($h['content_sha256'] ?? null) ? $h['content_sha256'] : null,
            heldBySubject: $this->requireString($h, 'held_by_subject'),
            heldAt: $this->parseTime($this->requireString($h, 'held_at')),
            expiresAt: is_string($h['expires_at'] ?? null) ? $this->parseTime($h['expires_at']) : null,
            releasedAt: is_string($h['released_at'] ?? null) ? $this->parseTime($h['released_at']) : null,
            releasedBySubject: is_string($h['released_by_subject'] ?? null) ? $h['released_by_subject'] : null,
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

<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Idempotency;

use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use Packman\Attributes\Internal;
use Vaulter\EditorPro\Exchange\Data\DocumentReleaseData;
use Vaulter\EditorPro\Exchange\Data\DocumentReleaseSourceData;
use Vaulter\EditorPro\Exchange\Enums\ExchangeFormat;
use Vaulter\Idempotency\ReceiptCodec;
use Vaulter\Idempotency\ResourceRef;

/**
 * Encodes/decodes a `DocumentReleaseData` idempotency receipt (v1).
 */
#[Internal]
final readonly class DocumentReleaseReceiptCodec implements ReceiptCodec
{
    public const string KIND = 'exchange.document-release';

    private const string TIME_FORMAT = 'Y-m-d\TH:i:s.uP';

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
        if (! $result instanceof DocumentReleaseData) {
            throw new InvalidArgumentException(sprintf('[Vaulter Exchange] %s expects DocumentReleaseData, %s given.', self::KIND, get_debug_type($result)));
        }

        return [
            'release' => [
                'id' => $result->id,
                'document_id' => $result->documentId,
                'revision_id' => $result->revisionId,
                'hold_id' => $result->holdId,
                'approval_id' => $result->approvalId,
                'title' => $result->title,
                'recipient_subject' => $result->recipientSubject,
                'converter_version' => $result->converterVersion,
                'template_version' => $result->templateVersion,
                'docx_sha256' => $result->docxSha256,
                'format' => $result->formatName(),
                'profile_id' => $result->profileId,
                'artifact_blob_id' => $result->artifactBlobId,
                'artifact_sha256' => $result->artifactSha256,
                'artifact_bytes' => $result->artifactBytes,
                'source_generation' => $result->sourceGeneration,
                'source_position' => $result->sourcePosition,
                'source_manifest_sha256' => $result->sourceManifestSha256,
                'created_by_subject' => $result->createdBySubject,
                'created_at' => $result->createdAt->format(self::TIME_FORMAT),
                'expires_at' => $result->expiresAt?->format(self::TIME_FORMAT),
                'revoked_at' => $result->revokedAt?->format(self::TIME_FORMAT),
                'revoked_by_subject' => $result->revokedBySubject,
                'revoke_reason' => $result->revokeReason,
                'sources' => array_map(
                    static fn (DocumentReleaseSourceData $s): array => [
                        'id' => $s->id,
                        'release_id' => $s->releaseId,
                        'source_kind' => $s->sourceKind,
                        'source_node_id' => $s->sourceNodeId,
                        'source_revision_id' => $s->sourceRevisionId,
                        'source_selector' => $s->sourceSelector,
                        'display_text' => $s->displayText,
                        'resolved_payload' => $s->resolvedPayload,
                        'value_sha256' => $s->valueSha256,
                        'created_at' => $s->createdAt->format(self::TIME_FORMAT),
                    ],
                    $result->sources,
                ),
            ],
        ];
    }

    public function decode(array $body, int $version): DocumentReleaseData
    {
        if ($version !== 1) {
            throw new LogicException(sprintf('[Vaulter Exchange] Unknown receipt version %d for %s.', $version, self::KIND));
        }

        $r = $body['release'] ?? null;
        if (! is_array($r)) {
            throw new LogicException('[Vaulter Exchange] Missing release payload in receipt.');
        }

        $sources = [];
        $rawSources = $r['sources'] ?? [];
        if (is_array($rawSources)) {
            foreach ($rawSources as $src) {
                if (! is_array($src)) {
                    continue;
                }
                /** @var array<string, mixed> $selector */
                $selector = is_array($src['source_selector'] ?? null) ? $src['source_selector'] : [];
                /** @var array<string, mixed> $resolvedPayload */
                $resolvedPayload = is_array($src['resolved_payload'] ?? null) ? $src['resolved_payload'] : [];
                $sources[] = new DocumentReleaseSourceData(
                    id: $this->requireString($src, 'id'),
                    releaseId: $this->requireString($src, 'release_id'),
                    sourceKind: $this->requireString($src, 'source_kind'),
                    sourceNodeId: $this->requireString($src, 'source_node_id'),
                    sourceRevisionId: is_string($src['source_revision_id'] ?? null) ? $src['source_revision_id'] : null,
                    sourceSelector: $selector,
                    displayText: $this->requireString($src, 'display_text'),
                    resolvedPayload: $resolvedPayload,
                    valueSha256: $this->requireString($src, 'value_sha256'),
                    createdAt: $this->parseTime($this->requireString($src, 'created_at')),
                );
            }
        }

        return new DocumentReleaseData(
            id: $this->requireString($r, 'id'),
            documentId: $this->requireString($r, 'document_id'),
            revisionId: $this->requireString($r, 'revision_id'),
            holdId: is_string($r['hold_id'] ?? null) ? $r['hold_id'] : null,
            approvalId: is_string($r['approval_id'] ?? null) ? $r['approval_id'] : null,
            title: is_string($r['title'] ?? null) ? $r['title'] : null,
            format: ExchangeFormat::tryFrom($rawFormat = $this->requireString($r, 'format')) ?? $rawFormat,
            profileId: $this->requireString($r, 'profile_id'),
            artifactBlobId: $this->requireString($r, 'artifact_blob_id'),
            artifactSha256: $this->requireString($r, 'artifact_sha256'),
            artifactBytes: $this->requireInt($r, 'artifact_bytes'),
            sourceGeneration: $this->requireInt($r, 'source_generation'),
            sourcePosition: $this->requireInt($r, 'source_position'),
            sourceManifestSha256: $this->requireString($r, 'source_manifest_sha256'),
            createdBySubject: $this->requireString($r, 'created_by_subject'),
            createdAt: $this->parseTime($this->requireString($r, 'created_at')),
            expiresAt: is_string($r['expires_at'] ?? null) ? $this->parseTime($r['expires_at']) : null,
            revokedAt: is_string($r['revoked_at'] ?? null) ? $this->parseTime($r['revoked_at']) : null,
            revokedBySubject: is_string($r['revoked_by_subject'] ?? null) ? $r['revoked_by_subject'] : null,
            revokeReason: is_string($r['revoke_reason'] ?? null) ? $r['revoke_reason'] : null,
            sources: $sources,
            recipientSubject: is_string($r['recipient_subject'] ?? null) ? $r['recipient_subject'] : null,
            converterVersion: is_string($r['converter_version'] ?? null) ? $r['converter_version'] : null,
            templateVersion: is_string($r['template_version'] ?? null) ? $r['template_version'] : null,
            docxSha256: is_string($r['docx_sha256'] ?? null) ? $r['docx_sha256'] : null,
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
            throw new LogicException(sprintf('[Vaulter Exchange] Missing string %s in receipt.', $key));
        }

        return $v;
    }

    /** @param array<array-key, mixed> $row */
    private function requireInt(array $row, string $key): int
    {
        $v = $row[$key] ?? null;
        if (! is_int($v)) {
            throw new LogicException(sprintf('[Vaulter Exchange] Missing int %s in receipt.', $key));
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
            throw new LogicException(sprintf('[Vaulter Exchange] Invalid timestamp [%s] in receipt.', $iso));
        }

        return $dt;
    }
}

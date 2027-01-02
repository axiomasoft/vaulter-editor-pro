<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Idempotency;

use InvalidArgumentException;
use LogicException;
use Packman\Attributes\Internal;
use Vaulter\EditorPro\Exchange\Data\DocumentReleaseData;
use Vaulter\EditorPro\Exchange\Data\DocumentReleaseSourceData;
use Vaulter\EditorPro\Exchange\Enums\ExchangeFormat;
use Vaulter\EditorPro\Exchange\Support\Payload;
use Vaulter\EditorPro\Exchange\Support\ReceiptFields;
use Vaulter\Idempotency\ReceiptCodec;
use Vaulter\Idempotency\ResourceRef;

/**
 * Encodes/decodes a `DocumentReleaseData` idempotency receipt (v1).
 */
#[Internal]
final readonly class DocumentReleaseReceiptCodec implements ReceiptCodec
{
    public const string KIND = 'exchange.document-release';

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
                'created_at' => $result->createdAt->format(ReceiptFields::TIME_FORMAT),
                'expires_at' => $result->expiresAt?->format(ReceiptFields::TIME_FORMAT),
                'revoked_at' => $result->revokedAt?->format(ReceiptFields::TIME_FORMAT),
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
                        'created_at' => $s->createdAt->format(ReceiptFields::TIME_FORMAT),
                    ],
                    $result->sources,
                ),
            ],
        ];
    }

    public function decode(array $body, int $version): DocumentReleaseData
    {
        ReceiptFields::assertVersion($version, self::KIND);

        $r = $body['release'] ?? null;
        if (! is_array($r)) {
            throw new LogicException('[Vaulter Exchange] Missing release payload in receipt.');
        }

        $sources = [];
        foreach (Payload::listOfStringMaps($r['sources'] ?? []) as $src) {
            $sources[] = new DocumentReleaseSourceData(
                id: ReceiptFields::requireString($src, 'id', nonEmpty: true),
                releaseId: ReceiptFields::requireString($src, 'release_id', nonEmpty: true),
                sourceKind: ReceiptFields::requireString($src, 'source_kind', nonEmpty: true),
                sourceNodeId: ReceiptFields::requireString($src, 'source_node_id', nonEmpty: true),
                sourceRevisionId: is_string($src['source_revision_id'] ?? null) ? $src['source_revision_id'] : null,
                sourceSelector: is_array($src['source_selector'] ?? null) ? Payload::stringMap($src['source_selector']) : [],
                displayText: ReceiptFields::requireString($src, 'display_text', nonEmpty: true),
                resolvedPayload: is_array($src['resolved_payload'] ?? null) ? Payload::stringMap($src['resolved_payload']) : [],
                valueSha256: ReceiptFields::requireString($src, 'value_sha256', nonEmpty: true),
                createdAt: ReceiptFields::parseTime(ReceiptFields::requireString($src, 'created_at', nonEmpty: true)),
            );
        }

        $rawFormat = ReceiptFields::requireString($r, 'format', nonEmpty: true);

        return new DocumentReleaseData(
            id: ReceiptFields::requireString($r, 'id', nonEmpty: true),
            documentId: ReceiptFields::requireString($r, 'document_id', nonEmpty: true),
            revisionId: ReceiptFields::requireString($r, 'revision_id', nonEmpty: true),
            holdId: is_string($r['hold_id'] ?? null) ? $r['hold_id'] : null,
            approvalId: is_string($r['approval_id'] ?? null) ? $r['approval_id'] : null,
            title: is_string($r['title'] ?? null) ? $r['title'] : null,
            format: ExchangeFormat::tryFrom($rawFormat) ?? $rawFormat,
            profileId: ReceiptFields::requireString($r, 'profile_id', nonEmpty: true),
            artifactBlobId: ReceiptFields::requireString($r, 'artifact_blob_id', nonEmpty: true),
            artifactSha256: ReceiptFields::requireString($r, 'artifact_sha256', nonEmpty: true),
            artifactBytes: ReceiptFields::requireInt($r, 'artifact_bytes'),
            sourceGeneration: ReceiptFields::requireInt($r, 'source_generation'),
            sourcePosition: ReceiptFields::requireInt($r, 'source_position'),
            sourceManifestSha256: ReceiptFields::requireString($r, 'source_manifest_sha256', nonEmpty: true),
            createdBySubject: ReceiptFields::requireString($r, 'created_by_subject', nonEmpty: true),
            createdAt: ReceiptFields::parseTime(ReceiptFields::requireString($r, 'created_at', nonEmpty: true)),
            expiresAt: ReceiptFields::nullableTime($r['expires_at'] ?? null),
            revokedAt: ReceiptFields::nullableTime($r['revoked_at'] ?? null),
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
}

<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Http\Resources;

use DateTimeImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Override;
use Packman\Attributes\Internal;
use Vaulter\EditorPro\Exchange\Data\DocumentReleaseData;
use Vaulter\EditorPro\Exchange\Data\DocumentReleaseSourceData;

/** JSON representation of a `DocumentReleaseData` record with frozen embedded sources. */
#[Internal]
final class DocumentReleaseResource extends JsonResource
{
    public function __construct(DocumentReleaseData $release)
    {
        parent::__construct($release);
    }

    /** @return array<string, mixed> */
    #[Override]
    public function toArray(Request $request): array
    {
        /** @var DocumentReleaseData $r */
        $r = $this->resource;

        return [
            'id' => $r->id,
            'document_id' => $r->documentId,
            'revision_id' => $r->revisionId,
            'hold_id' => $r->holdId,
            'approval_id' => $r->approvalId,
            'title' => $r->title,
            'recipient_subject' => $r->recipientSubject,
            'converter_version' => $r->converterVersion,
            'template_version' => $r->templateVersion,
            'docx_sha256' => $r->docxSha256,
            'format' => $r->format->value,
            'profile_id' => $r->profileId,
            'artifact_blob_id' => $r->artifactBlobId,
            'artifact_sha256' => $r->artifactSha256,
            'artifact_bytes' => $r->artifactBytes,
            'source_generation' => $r->sourceGeneration,
            'source_position' => $r->sourcePosition,
            'source_manifest_sha256' => $r->sourceManifestSha256,
            'created_by_subject' => $r->createdBySubject,
            'created_at' => $r->createdAt->format(DateTimeImmutable::ATOM),
            'expires_at' => $r->expiresAt?->format(DateTimeImmutable::ATOM),
            'revoked_at' => $r->revokedAt?->format(DateTimeImmutable::ATOM),
            'revoked_by_subject' => $r->revokedBySubject,
            'revoke_reason' => $r->revokeReason,
            'sources' => array_map(
                static fn (DocumentReleaseSourceData $s): array => [
                    'id' => $s->id,
                    'source_kind' => $s->sourceKind,
                    'source_node_id' => $s->sourceNodeId,
                    'source_revision_id' => $s->sourceRevisionId,
                    'source_selector' => $s->sourceSelector,
                    'display_text' => $s->displayText,
                    'resolved_payload' => $s->resolvedPayload,
                    'value_sha256' => $s->valueSha256,
                    'created_at' => $s->createdAt->format(DateTimeImmutable::ATOM),
                ],
                $r->sources,
            ),
        ];
    }
}

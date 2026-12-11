<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Override;
use Packman\Attributes\Internal;
use Vaulter\EditorPro\Review\Data\RevisionHoldData;
use Vaulter\EditorPro\Review\Support\ReviewTags;

/** JSON representation of a `v_document_revision_holds` record. */
#[Internal]
final class RevisionHoldResource extends JsonResource
{
    public function __construct(RevisionHoldData $hold)
    {
        parent::__construct($hold);
    }

    /** @return array<string, mixed> */
    #[Override]
    public function toArray(Request $request): array
    {
        /** @var RevisionHoldData $hold */
        $hold = $this->resource;

        return [
            'id' => $hold->id,
            'document_id' => $hold->documentId,
            'revision_id' => $hold->revisionId,
            'hold_reason' => $hold->holdReason->value,
            'owner_type' => $hold->ownerType,
            'owner_ref' => $hold->ownerRef,
            'source_generation' => $hold->sourceGeneration,
            'source_position' => $hold->sourcePosition,
            'content_sha256' => $hold->contentSha256,
            'held_by_subject' => $hold->heldBySubject,
            'held_at' => ReviewTags::iso($hold->heldAt),
            'expires_at' => ReviewTags::iso($hold->expiresAt),
            'released_at' => ReviewTags::iso($hold->releasedAt),
            'released_by_subject' => $hold->releasedBySubject,
        ];
    }
}

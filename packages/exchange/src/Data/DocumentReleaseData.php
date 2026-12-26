<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Data;

use DateTimeImmutable;
use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use Vaulter\EditorPro\Exchange\Enums\ExchangeFormat;

/**
 * Immutable snapshot of a published/released document artifact and its frozen sources.
 */
#[Api(since: '1.0')]
final readonly class DocumentReleaseData
{
    /**
     * @param  list<DocumentReleaseSourceData>  $sources
     */
    public function __construct(
        public string $id,
        public string $documentId,
        public string $revisionId,
        public ?string $holdId,
        public ?string $approvalId,
        public ?string $title,
        public ExchangeFormat|string $format,
        public string $profileId,
        public string $artifactBlobId,
        public string $artifactSha256,
        public int $artifactBytes,
        public int $sourceGeneration,
        public int $sourcePosition,
        public string $sourceManifestSha256,
        public string $createdBySubject,
        public DateTimeImmutable $createdAt,
        public ?DateTimeImmutable $expiresAt = null,
        public ?DateTimeImmutable $revokedAt = null,
        public ?string $revokedBySubject = null,
        public ?string $revokeReason = null,
        public array $sources = [],
        public ?string $recipientSubject = null,
        public ?string $converterVersion = null,
        public ?string $templateVersion = null,
        public ?string $docxSha256 = null,
    ) {}

    public function formatName(): string
    {
        return $this->format instanceof ExchangeFormat
            ? $this->format->value
            : $this->format;
    }

    /** A document editor may withdraw a release after losing access to its sources. */
    #[Internal]
    public function withoutSources(): self
    {
        return new self(
            id: $this->id,
            documentId: $this->documentId,
            revisionId: $this->revisionId,
            holdId: $this->holdId,
            approvalId: $this->approvalId,
            title: $this->title,
            format: $this->format,
            profileId: $this->profileId,
            artifactBlobId: $this->artifactBlobId,
            artifactSha256: $this->artifactSha256,
            artifactBytes: $this->artifactBytes,
            sourceGeneration: $this->sourceGeneration,
            sourcePosition: $this->sourcePosition,
            sourceManifestSha256: $this->sourceManifestSha256,
            createdBySubject: $this->createdBySubject,
            createdAt: $this->createdAt,
            expiresAt: $this->expiresAt,
            revokedAt: $this->revokedAt,
            revokedBySubject: $this->revokedBySubject,
            revokeReason: $this->revokeReason,
            sources: [],
            recipientSubject: $this->recipientSubject,
            converterVersion: $this->converterVersion,
            templateVersion: $this->templateVersion,
            docxSha256: $this->docxSha256,
        );
    }
}

<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Data;

use DateTimeImmutable;
use Packman\Attributes\Api;

/**
 * Frozen embedded source snapshot persisted as part of an immutable document release.
 */
#[Api(since: '1.0')]
final readonly class DocumentReleaseSourceData
{
    /**
     * @param  array<string, mixed>  $sourceSelector
     * @param  array<string, mixed>  $resolvedPayload
     */
    public function __construct(
        public string $id,
        public string $releaseId,
        public string $sourceKind,
        public string $sourceNodeId,
        public ?string $sourceRevisionId,
        public array $sourceSelector,
        public string $displayText,
        public array $resolvedPayload,
        public string $valueSha256,
        public DateTimeImmutable $createdAt,
    ) {}
}

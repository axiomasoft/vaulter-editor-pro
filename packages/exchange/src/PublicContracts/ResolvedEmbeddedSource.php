<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Contracts;

use Packman\Attributes\Api;

/**
 * Frozen embedded source snapshot captured while generating a document release or export.
 */
#[Api(since: '1.0')]
final readonly class ResolvedEmbeddedSource
{
    /**
     * @param  array<string, mixed>  $sourceSelector
     * @param  array<string, mixed>  $resolvedPayload
     */
    public function __construct(
        public string $sourceKey,
        public string $sourceKind,
        public string $sourceNodeId,
        public ?string $sourceRevisionId,
        public array $sourceSelector,
        public string $displayText,
        public array $resolvedPayload,
        public string $valueSha256,
    ) {}
}

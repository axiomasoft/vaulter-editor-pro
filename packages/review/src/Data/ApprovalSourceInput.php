<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Data;

use Packman\Attributes\Api;

/** Frozen companion data source snapshot attached when binding an external approval. */
#[Api(since: '1.0')]
final readonly class ApprovalSourceInput
{
    /**
     * @param  array<string, mixed>  $sourceSelector
     * @param  array<string, mixed>  $resolvedValue
     */
    public function __construct(
        public string $sourceKind,
        public string $sourceNodeId,
        public ?string $sourceRevisionId,
        public array $sourceSelector,
        public array $resolvedValue,
        public string $valueSha256,
    ) {}
}

<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Data;

use DateTimeImmutable;
use Packman\Attributes\Api;

/** Stored companion data source evidence linked to a bound revision approval. */
#[Api(since: '1.0')]
final readonly class ApprovalSourceData
{
    /**
     * @param  array<string, mixed>  $sourceSelector
     * @param  array<string, mixed>  $resolvedValue
     */
    public function __construct(
        public string $id,
        public string $approvalId,
        public string $sourceKind,
        public string $sourceNodeId,
        public ?string $sourceRevisionId,
        public array $sourceSelector,
        public array $resolvedValue,
        public string $valueSha256,
        public DateTimeImmutable $createdAt,
    ) {}
}

<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Data;

use DateTimeImmutable;
use Packman\Attributes\Api;

/** Input payload for binding an external workflow approval assignment to an immutable revision. */
#[Api(since: '1.0')]
final readonly class BindRevisionApprovalInput
{
    /**
     * @param  list<ApprovalSourceInput>  $sources
     */
    public function __construct(
        public string $externalSystem,
        public string $externalAssignmentId,
        public string $assigneeSubject,
        public ?string $anchorBlockId = null,
        public ?string $anchorCommentId = null,
        public ?DateTimeImmutable $dueAt = null,
        public int $sourceVersion = 1,
        public array $sources = [],
        public ?DateTimeImmutable $retainUntil = null,
    ) {}
}

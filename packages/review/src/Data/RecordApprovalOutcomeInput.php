<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Data;

use Packman\Attributes\Api;
use Vaulter\EditorPro\Review\Enums\ApprovalState;

/** Input payload for recording a monotonic workflow outcome or reassignment on a bound approval. */
#[Api(since: '1.0')]
final readonly class RecordApprovalOutcomeInput
{
    public function __construct(
        public ApprovalState $state,
        public int $sourceVersion,
        public string $eventHash,
        public ?string $assigneeSubject = null,
        public ?string $decisionNote = null,
    ) {}
}

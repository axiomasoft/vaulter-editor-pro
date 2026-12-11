<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Data;

use DateTimeImmutable;
use Packman\Attributes\Api;
use Vaulter\EditorPro\Review\Enums\HoldReason;

/** Input payload for acquiring or refreshing a named retention hold on a revision. */
#[Api(since: '1.0')]
final readonly class AcquireHoldInput
{
    public function __construct(
        public HoldReason $reason,
        public string $ownerType,
        public string $ownerRef,
        public ?DateTimeImmutable $expiresAt = null,
        public ?string $contentSha256 = null,
    ) {}
}

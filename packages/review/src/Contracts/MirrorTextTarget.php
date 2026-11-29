<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Contracts;

final readonly class MirrorTextTarget
{
    public function __construct(
        public string $blockId,
        public int $fromUtf16,
        public int $toUtf16,
        public string $before,
        public string $after,
    ) {}
}

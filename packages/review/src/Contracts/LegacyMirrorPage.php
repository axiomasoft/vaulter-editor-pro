<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Contracts;

final readonly class LegacyMirrorPage
{
    /** @param list<LegacyMirrorKey> $items */
    public function __construct(public array $items, public ?string $nextCursor) {}
}

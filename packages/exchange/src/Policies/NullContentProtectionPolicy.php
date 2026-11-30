<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Policies;

use Packman\Attributes\Api;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\EditorPro\Contracts\ContentProtectionPolicy;

/**
 * Default permissive protection policy used until the host registers a stricter implementation.
 */
#[Api(since: '1.0')]
final readonly class NullContentProtectionPolicy implements ContentProtectionPolicy
{
    public function allowsWrite(DriveContext $context, string $nodeId, string $operation): bool
    {
        return true;
    }

    public function allowsExport(DriveContext $context, string $nodeId, string $format): bool
    {
        return true;
    }
}

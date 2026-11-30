<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Support;

use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Internal;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\EditorPro\Contracts\ContentProtectionPolicy;

/**
 * Delegates write-protection checks to the optional `ContentProtectionPolicy` SPI when registered.
 */
#[Internal]
final class ContentProtectionGuard
{
    public static function assertWriteAllowed(
        ?Container $container,
        DriveContext $context,
        string $nodeId,
        string $operation,
    ): void {
        if ($container === null || ! interface_exists(ContentProtectionPolicy::class)) {
            return;
        }
        if (! $container->bound(ContentProtectionPolicy::class)) {
            return;
        }

        $policy = $container->make(ContentProtectionPolicy::class);
        if (! $policy->allowsWrite($context, $nodeId, $operation)) {
            throw PermissionDeniedException::forAction($operation);
        }
    }
}

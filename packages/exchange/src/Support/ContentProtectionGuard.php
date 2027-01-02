<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Support;

use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Internal;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\EditorPro\Contracts\ContentProtectionPolicy;

/** Delegates write/export protection checks to the optional `ContentProtectionPolicy` SPI when bound. */
#[Internal]
final class ContentProtectionGuard
{
    public static function assertWriteAllowed(Container $container, DriveContext $context, string $nodeId, string $operation): void
    {
        $policy = self::policy($container);
        if ($policy !== null && ! $policy->allowsWrite($context, $nodeId, $operation)) {
            throw PermissionDeniedException::forAction($operation);
        }
    }

    public static function assertExportAllowed(Container $container, DriveContext $context, string $nodeId, string $format): void
    {
        $policy = self::policy($container);
        if ($policy !== null && ! $policy->allowsExport($context, $nodeId, $format)) {
            throw PermissionDeniedException::forAction('exchange.export');
        }
    }

    private static function policy(Container $container): ?ContentProtectionPolicy
    {
        return $container->bound(ContentProtectionPolicy::class) ? $container->make(ContentProtectionPolicy::class) : null;
    }
}

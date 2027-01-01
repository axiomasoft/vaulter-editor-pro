<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Vaulter\Drive\Operations\DriveContext;

/**
 * Policy gate evaluated before Editor Pro mutations and document artifact exports.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ContentProtectionPolicy
{
    public function allowsWrite(DriveContext $context, string $nodeId, string $operation): bool;

    public function allowsExport(DriveContext $context, string $nodeId, string $format): bool;
}

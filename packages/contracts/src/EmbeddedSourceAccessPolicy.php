<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Vaulter\Drive\Operations\DriveContext;

/**
 * Live authorization check evaluated for every embedded source referenced by a document release.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface EmbeddedSourceAccessPolicy
{
    /**
     * @param  array<string, mixed>  $sourceSelector
     */
    public function allowsSource(
        DriveContext $context,
        string $sourceKind,
        string $sourceNodeId,
        ?string $sourceRevisionId,
        array $sourceSelector,
    ): bool;
}

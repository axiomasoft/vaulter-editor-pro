<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Vaulter\Drive\Operations\DriveContext;

/**
 * Optional batch extension of {@see EmbeddedSourceAccessPolicy} enabling listing endpoints
 * to authorize all embedded release sources across a page in one pass.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface BatchEmbeddedSourceAccessPolicy extends EmbeddedSourceAccessPolicy
{
    /**
     * Evaluate live authorization for a map of embedded sources keyed by caller-defined opaque keys.
     *
     * @param  array<string, array{sourceKind: string, sourceNodeId: string, sourceRevisionId: ?string, sourceSelector: array<string, mixed>}>  $sources
     * @return array<string, bool>
     */
    public function allowsSources(DriveContext $context, array $sources): array;
}

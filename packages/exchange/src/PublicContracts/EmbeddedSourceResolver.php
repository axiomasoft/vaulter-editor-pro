<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Vaulter\Drive\Operations\DriveContext;

/**
 * Resolves embedded cross-document / workbook references inside TipTap content before
 * building an immutable release artifact.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface EmbeddedSourceResolver
{
    /**
     * @param  array<string, mixed>  $document
     * @return list<ResolvedEmbeddedSource>
     */
    public function resolveForDocument(DriveContext $context, array $document, int|string $nodeId): array;
}

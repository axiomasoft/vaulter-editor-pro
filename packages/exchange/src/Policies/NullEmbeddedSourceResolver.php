<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Policies;

use Packman\Attributes\Api;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\EditorPro\Contracts\EmbeddedSourceResolver;
use Vaulter\EditorPro\Contracts\ResolvedEmbeddedSource;

/**
 * Default no-op embedded source resolver used when no spreadsheet/embed resolver bridge is registered.
 */
#[Api(since: '1.0')]
final readonly class NullEmbeddedSourceResolver implements EmbeddedSourceResolver
{
    /**
     * @param  array<string, mixed>  $document
     * @return list<ResolvedEmbeddedSource>
     */
    public function resolveForDocument(DriveContext $context, array $document, int|string $nodeId): array
    {
        return [];
    }
}

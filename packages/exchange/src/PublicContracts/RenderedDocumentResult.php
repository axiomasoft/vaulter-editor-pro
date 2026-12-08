<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Contracts;

use Packman\Attributes\Api;

/**
 * Immutable output produced by a document template renderer.
 */
#[Api(since: '1.0')]
final readonly class RenderedDocumentResult
{
    /**
     * @param  array<string, mixed>  $diagnostics
     */
    public function __construct(
        public string $bytes,
        public string $mimeType,
        public string $extension,
        public string $sha256,
        public array $diagnostics = [],
    ) {}
}

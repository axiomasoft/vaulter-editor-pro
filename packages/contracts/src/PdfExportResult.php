<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Contracts;

use Packman\Attributes\Api;

/**
 * Immutable PDF output produced by a document PDF exporter.
 */
#[Api(since: '1.0')]
final readonly class PdfExportResult
{
    /**
     * @param  array<string, mixed>  $diagnostics
     */
    public function __construct(
        public string $bytes,
        public string $sha256,
        public int $pageCount = 0,
        public array $diagnostics = [],
    ) {}
}

<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Contracts;

use Packman\Attributes\Api;

/**
 * Immutable request payload passed to a host-supplied document PDF exporter.
 */
#[Api(since: '1.0')]
final readonly class PdfExportRequest
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        public string $sourceBytes,
        public string $sourceFormat,
        public string $sourceSha256,
        public array $options = [],
    ) {}
}

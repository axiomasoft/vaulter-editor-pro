<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Contracts;

use Packman\Attributes\Api;

/**
 * Immutable request payload passed to a host-supplied document template renderer.
 */
#[Api(since: '1.0')]
final readonly class TemplateRenderRequest
{
    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        public string $templateBytes,
        public string $templateFormat,
        public array $data,
        public string $dataSnapshotSha256,
        public string $outputFormat = 'docx',
        public array $options = [],
    ) {}
}

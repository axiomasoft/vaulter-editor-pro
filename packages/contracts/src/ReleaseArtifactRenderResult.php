<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Contracts;

use Packman\Attributes\Api;

/**
 * Immutable rendered artifact returned by a {@see ReleaseArtifactRenderer}.
 */
#[Api(since: '1.0')]
final readonly class ReleaseArtifactRenderResult
{
    /**
     * @param  array<string, mixed>  $diagnostics
     */
    public function __construct(
        public string $bytes,
        public string $sha256,
        public string $mimeType,
        public string $extension,
        public ?string $converterVersion = null,
        public ?string $templateVersion = null,
        public ?string $sourceArtifactSha256 = null,
        public array $diagnostics = [],
    ) {}
}

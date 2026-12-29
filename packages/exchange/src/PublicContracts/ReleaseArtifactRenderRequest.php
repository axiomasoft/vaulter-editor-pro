<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Contracts;

use Packman\Attributes\Api;

/**
 * Immutable input passed to a {@see ReleaseArtifactRenderer} when emitting a governed release artifact.
 */
#[Api(since: '1.0')]
final readonly class ReleaseArtifactRenderRequest
{
    /**
     * @param  array<string, mixed>  $content
     * @param  array<string, mixed>  $sourceMarker
     * @param  list<ResolvedEmbeddedSource>  $resolvedSources
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        public string $documentType,
        public string $format,
        public string $profileId,
        public array $content,
        public array $sourceMarker,
        public array $resolvedSources = [],
        public array $options = [],
        public ?string $title = null,
    ) {}
}

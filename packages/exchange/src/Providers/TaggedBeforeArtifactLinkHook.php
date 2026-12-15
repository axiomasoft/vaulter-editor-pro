<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Providers;

use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Internal;
use Vaulter\EditorPro\Exchange\Contracts\BeforeArtifactLinkHook;
use Vaulter\Media\Data\Snapshots\BlobSnapshot;

/** Default lazy dispatcher for container-tagged {@see BeforeArtifactLinkHook} bindings. */
#[Internal]
final readonly class TaggedBeforeArtifactLinkHook implements BeforeArtifactLinkHook
{
    public function __construct(private Container $container) {}

    public function beforeLinkArtifact(string $jobId, BlobSnapshot $artifact): void
    {
        foreach ($this->container->tagged(BeforeArtifactLinkHook::class) as $hook) {
            if ($hook instanceof BeforeArtifactLinkHook) {
                $hook->beforeLinkArtifact($jobId, $artifact);
            }
        }
    }
}

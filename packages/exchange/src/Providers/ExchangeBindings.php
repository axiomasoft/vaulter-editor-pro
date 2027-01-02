<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Providers;

use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use Packman\Config\Laravel\ConfigSectionRegistration;
use Vaulter\Drive\Contracts\Deletion\NodeDeletionGuard;
use Vaulter\EditorPro\Contracts\ContentProtectionPolicy;
use Vaulter\EditorPro\Contracts\DocumentTemplateRenderer;
use Vaulter\EditorPro\Contracts\EmbeddedSourceAccessPolicy;
use Vaulter\EditorPro\Contracts\EmbeddedSourceResolver;
use Vaulter\EditorPro\Contracts\ReleaseArtifactRenderer;
use Vaulter\EditorPro\Exchange\Configuration\ExchangeOptions;
use Vaulter\EditorPro\Exchange\Contracts\BeforeArtifactLinkHook;
use Vaulter\EditorPro\Exchange\Contracts\DocxExchangeRuntime;
use Vaulter\EditorPro\Exchange\Contracts\ExchangeActorResolver;
use Vaulter\EditorPro\Exchange\ExchangeManager;
use Vaulter\EditorPro\Exchange\Jobs\ReleaseExchangePinsOnPurge;
use Vaulter\EditorPro\Exchange\Operations\ExchangeJobProcessor;
use Vaulter\EditorPro\Exchange\Operations\ExchangeOperations;
use Vaulter\EditorPro\Exchange\Operations\ReleaseOperations;
use Vaulter\EditorPro\Exchange\Policies\DriveEmbeddedSourceAccessPolicy;
use Vaulter\EditorPro\Exchange\Policies\NullContentProtectionPolicy;
use Vaulter\EditorPro\Exchange\Policies\NullEmbeddedSourceResolver;
use Vaulter\EditorPro\Exchange\Policies\PilotDocxSnapshotPolicy;
use Vaulter\EditorPro\Exchange\Repositories\ApprovedLayoutRepository;
use Vaulter\EditorPro\Exchange\Repositories\DocumentReleaseRepository;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeJobRepository;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeJobRevisionProtection;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeLookup;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeReleaseRevisionProtection;
use Vaulter\EditorPro\Exchange\Repositories\JournalImportReservations;
use Vaulter\EditorPro\Exchange\Runtime\ConfigAuthActorResolver;
use Vaulter\EditorPro\Exchange\Runtime\DocxTemplateRenderer;
use Vaulter\EditorPro\Exchange\Runtime\LegacyImportRegistry;
use Vaulter\EditorPro\Exchange\Runtime\NodeDocxExchangeRuntime;
use Vaulter\EditorPro\Exchange\Runtime\ReleaseArtifactRendererRegistry;
use Vaulter\EditorPro\Exchange\Security\DocxZipArchiveGuard;
use Vaulter\EditorPro\Review\Contracts\ApprovedLayoutStore;
use Vaulter\EditorPro\Review\Contracts\PendingSuggestionReservations;
use Vaulter\Kernel;
use Vaulter\Modules\ModuleBindings;

/** Container bindings and configuration validator for `vaulter.exchange`. */
#[Internal]
final class ExchangeBindings implements ModuleBindings
{
    public function register(Application $app): void
    {
        $app->bind(ExchangeOptions::class, static function (Container $container): ExchangeOptions {
            $raw = $container->bound(Repository::class)
                ? $container->make(Repository::class)->get('vaulter-editor-pro-exchange', [])
                : [];

            /** @var array<string, mixed> $config */
            $config = is_array($raw) ? $raw : [];

            return ExchangeOptions::fromArray($config);
        });

        $validate = static function () use ($app): void {
            $app->make(ExchangeOptions::class);
        };
        $app->instance('vaulter.config_validator.exchange', $validate);
        $app->tag('vaulter.config_validator.exchange', 'vaulter.config_validators');
        ConfigSectionRegistration::registerValidator($app, 'vaulter.editor-pro-exchange', $validate);

        $app->scoped(DocxZipArchiveGuard::class);
        $app->scoped(LegacyImportRegistry::class);
        $app->scoped(ReleaseArtifactRendererRegistry::class, static function (Container $container): ReleaseArtifactRendererRegistry {
            $registry = new ReleaseArtifactRendererRegistry;
            if ($container->bound(Kernel::class)) {
                foreach ($container->make(Kernel::class)->extensions()->resolve(ReleaseArtifactRenderer::class) as $renderer) {
                    $registry->register($renderer);
                }
            }
            if ($container instanceof IlluminateContainer) {
                foreach ([ReleaseArtifactRendererRegistry::TAG, ReleaseArtifactRenderer::class] as $tag) {
                    foreach ($container->tagged($tag) as $renderer) {
                        if ($renderer instanceof ReleaseArtifactRenderer) {
                            $registry->register($renderer);
                        }
                    }
                }
            }

            return $registry;
        });
        $app->scoped(ExchangeLookup::class);
        $app->tag(ReleaseExchangePinsOnPurge::class, NodeDeletionGuard::class);
        $app->scoped(ExchangeJobRepository::class);
        $app->scoped(ExchangeJobRevisionProtection::class);
        $app->scoped(DocumentReleaseRepository::class);
        $app->scoped(ApprovedLayoutRepository::class);
        $app->scoped(ExchangeReleaseRevisionProtection::class);
        $app->scopedIf(DocxExchangeRuntime::class, NodeDocxExchangeRuntime::class);
        $app->scopedIf(DocumentTemplateRenderer::class, DocxTemplateRenderer::class);
        $app->scopedIf(ExchangeActorResolver::class, ConfigAuthActorResolver::class);
        $app->scopedIf(ContentProtectionPolicy::class, NullContentProtectionPolicy::class);
        $app->scopedIf(EmbeddedSourceResolver::class, NullEmbeddedSourceResolver::class);
        $app->scopedIf(EmbeddedSourceAccessPolicy::class, DriveEmbeddedSourceAccessPolicy::class);
        $app->scopedIf(BeforeArtifactLinkHook::class, static fn (Container $container): BeforeArtifactLinkHook => new TaggedBeforeArtifactLinkHook($container));
        if (interface_exists(PendingSuggestionReservations::class)) {
            $app->scopedIf(PendingSuggestionReservations::class, JournalImportReservations::class);
        }
        if (interface_exists(ApprovedLayoutStore::class)) {
            $app->scopedIf(ApprovedLayoutStore::class, ApprovedLayoutRepository::class);
        }
        $app->scoped(ExchangeJobProcessor::class);
        $app->scoped(ExchangeManager::class);
        $app->alias(ExchangeManager::class, 'vaulter.exchange');

        $app->bind(PilotDocxSnapshotPolicy::class, static fn (Container $container): PilotDocxSnapshotPolicy => new PilotDocxSnapshotPolicy(
            snapshotOnlyImports: $container->make(ExchangeOptions::class)->pilotSnapshotOnly,
        ));
        $app->bind(ExchangeOperations::class);
        $app->bind(ReleaseOperations::class);
    }

    public function boot(Application $app): void {}
}

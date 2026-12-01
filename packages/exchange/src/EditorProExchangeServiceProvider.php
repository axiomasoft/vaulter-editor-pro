<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange;

use Closure;
use Illuminate\Container\Container as LaravelContainer;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Attributes\Api;
use Vaulter\EditorPro\Contracts\ContentProtectionPolicy;
use Vaulter\EditorPro\Contracts\DocumentPdfExporter;
use Vaulter\EditorPro\Contracts\DocumentTemplateRenderer;
use Vaulter\EditorPro\Exchange\Console\RecoverExchangeJobsCommand;
use Vaulter\EditorPro\Exchange\Contracts\BeforeArtifactLinkHook;
use Vaulter\EditorPro\Exchange\Contracts\DocxExchangeRuntime;
use Vaulter\EditorPro\Exchange\Contracts\ExchangeActorResolver;
use Vaulter\Kernel;
use Vaulter\Laravel\VaulterPluginRegistrar;
use Vaulter\Media\Data\Snapshots\BlobSnapshot;
use Vaulter\Modules\OffersModules;

/**
 * Laravel service provider offering {@see EditorProExchangeModule} to the Vaulter kernel.
 */
#[Api(since: '1.0')]
final class EditorProExchangeServiceProvider extends ServiceProvider
{
    use OffersModules;

    /** @var array<class-string, array<string, mixed>> */
    private array $capturedHostBindings = [];

    private bool $hostBindingsCaptured = false;

    #[Override]
    public function register(): void
    {
        if ($this->moduleProviderRegistered()) {
            return;
        }

        $this->registerDefaultBeforeArtifactLinkHook();
        $this->preserveHostSpiBindings([
            DocxExchangeRuntime::class,
            ExchangeActorResolver::class,
            ContentProtectionPolicy::class,
            DocumentPdfExporter::class,
            DocumentTemplateRenderer::class,
            BeforeArtifactLinkHook::class,
        ]);

        VaulterPluginRegistrar::register($this->app, EditorProExchangeModule::class, dirname(__DIR__).'/composer.json');
    }

    public function boot(): void
    {
        if ($this->moduleProviderBooted()) {
            return;
        }

        $this->restoreHostSpiBindings();
        $this->loadTranslationsFrom(dirname(__DIR__).'/resources/lang', 'vaulter-editor-pro-exchange');

        if ($this->app->runningInConsole()) {
            $this->commands([RecoverExchangeJobsCommand::class]);
        }

        $this->markModuleProviderBooted();
    }

    private function registerDefaultBeforeArtifactLinkHook(): void
    {
        $this->app->scopedIf(BeforeArtifactLinkHook::class, static fn (Application $app): BeforeArtifactLinkHook => new readonly class($app) implements BeforeArtifactLinkHook
        {
            public function __construct(private Application $app) {}

            public function beforeLinkArtifact(string $jobId, BlobSnapshot $artifact): void
            {
                foreach ($this->app->tagged(BeforeArtifactLinkHook::class) as $hook) {
                    if ($hook instanceof BeforeArtifactLinkHook) {
                        $hook->beforeLinkArtifact($jobId, $artifact);
                    }
                }
            }
        });
    }

    /** @param list<class-string> $contracts */
    private function preserveHostSpiBindings(array $contracts): void
    {
        $capture = function () use ($contracts): void {
            if ($this->hostBindingsCaptured) {
                return;
            }

            $this->hostBindingsCaptured = true;
            $bindings = $this->app->getBindings();
            $hasInstance = Closure::bind(
                fn (string $abstract): bool => array_key_exists($abstract, $this->instances),
                $this->app,
                LaravelContainer::class,
            );
            $readInstance = Closure::bind(
                fn (string $abstract): mixed => $this->instances[$abstract] ?? null,
                $this->app,
                LaravelContainer::class,
            );
            $isScoped = Closure::bind(
                fn (string $abstract): bool => in_array($abstract, $this->scopedInstances, true),
                $this->app,
                LaravelContainer::class,
            );

            foreach ($contracts as $contract) {
                if (isset($bindings[$contract])) {
                    $cached = $bindings[$contract]['shared'] && $hasInstance($contract);
                    $this->capturedHostBindings[$contract] = [
                        'kind' => 'binding',
                        'concrete' => $bindings[$contract]['concrete'],
                        'shared' => $bindings[$contract]['shared'],
                        'scoped' => $isScoped($contract),
                        'hasCachedInstance' => $cached,
                        'cachedInstance' => $cached ? $readInstance($contract) : null,
                    ];
                } elseif ($hasInstance($contract)) {
                    $this->capturedHostBindings[$contract] = [
                        'kind' => 'instance',
                        'instance' => $readInstance($contract),
                    ];
                } elseif ($this->app->isAlias($contract)) {
                    $this->capturedHostBindings[$contract] = [
                        'kind' => 'alias',
                        'aliasTarget' => $this->app->getAlias($contract),
                    ];
                }
            }
        };

        $this->app->beforeResolving(Kernel::class, $capture);
        $this->app->booting(function () use ($capture): void {
            $capture();
            $this->restoreHostSpiBindings();
        });
    }

    private function restoreHostSpiBindings(): void
    {
        $writeCachedInstance = Closure::bind(
            function (string $abstract, mixed $value): void {
                $this->instances[$abstract] = $value;
            },
            $this->app,
            LaravelContainer::class,
        );

        foreach ($this->capturedHostBindings as $contract => $entry) {
            $kind = $entry['kind'] ?? null;

            if ($kind === 'binding' && ($entry['concrete'] ?? null) instanceof Closure) {
                if (($entry['scoped'] ?? false) === true) {
                    $this->app->scoped($contract, $entry['concrete']);
                } else {
                    $this->app->bind($contract, $entry['concrete'], ($entry['shared'] ?? false) === true);
                }

                if (($entry['hasCachedInstance'] ?? false) === true) {
                    $writeCachedInstance($contract, $entry['cachedInstance'] ?? null);
                }
            } elseif ($kind === 'instance') {
                $this->app->instance($contract, $entry['instance'] ?? null);
            } elseif ($kind === 'alias' && is_string($entry['aliasTarget'] ?? null)) {
                $this->app->alias($entry['aliasTarget'], $contract);
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange;

use Closure;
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

    /** @var array<class-string, array{instance: ?object, binding: ?array{concrete: Closure, shared: bool}}> */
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
        $this->app->scopedIf(BeforeArtifactLinkHook::class, static function (Application $app): BeforeArtifactLinkHook {
            $hooks = [];

            foreach ($app->tagged(BeforeArtifactLinkHook::class) as $hook) {
                if ($hook instanceof BeforeArtifactLinkHook) {
                    $hooks[] = $hook;
                }
            }

            return new readonly class($hooks) implements BeforeArtifactLinkHook
            {
                /** @param list<BeforeArtifactLinkHook> $hooks */
                public function __construct(private array $hooks) {}

                public function beforeLinkArtifact(string $jobId, BlobSnapshot $artifact): void
                {
                    foreach ($this->hooks as $hook) {
                        $hook->beforeLinkArtifact($jobId, $artifact);
                    }
                }
            };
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

            foreach ($contracts as $contract) {
                if ($this->app->resolved($contract)) {
                    $this->capturedHostBindings[$contract] = ['instance' => $this->app->make($contract), 'binding' => null];
                } elseif (isset($bindings[$contract])) {
                    $this->capturedHostBindings[$contract] = ['instance' => null, 'binding' => $bindings[$contract]];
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
        foreach ($this->capturedHostBindings as $contract => $entry) {
            if ($entry['instance'] !== null) {
                $this->app->instance($contract, $entry['instance']);
            } elseif ($entry['binding'] !== null) {
                $this->app->bind($contract, $entry['binding']['concrete'], $entry['binding']['shared']);
            }
        }
    }
}

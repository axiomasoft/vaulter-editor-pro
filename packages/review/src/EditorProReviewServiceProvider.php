<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review;

use Closure;
use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Attributes\Api;
use Vaulter\EditorPro\Review\Contracts\PendingSuggestionReservations;
use Vaulter\EditorPro\Review\Contracts\ProposalMirrorPort;
use Vaulter\EditorPro\Review\Contracts\ProposalVisibilityPolicy;
use Vaulter\Kernel;
use Vaulter\Laravel\VaulterPluginRegistrar;
use Vaulter\Modules\OffersModules;

/**
 * Laravel service provider offering {@see EditorProReviewModule} to the Vaulter kernel.
 */
#[Api(since: '1.0')]
final class EditorProReviewServiceProvider extends ServiceProvider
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

        $this->preserveHostSpiBindings([
            PendingSuggestionReservations::class,
            ProposalMirrorPort::class,
            ProposalVisibilityPolicy::class,
        ]);

        VaulterPluginRegistrar::register($this->app, EditorProReviewModule::class, dirname(__DIR__).'/composer.json');
    }

    public function boot(): void
    {
        if ($this->moduleProviderBooted()) {
            return;
        }

        $this->restoreHostSpiBindings();
        $this->loadTranslationsFrom(dirname(__DIR__).'/resources/lang', 'vaulter-editor-pro-review');
        $this->markModuleProviderBooted();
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

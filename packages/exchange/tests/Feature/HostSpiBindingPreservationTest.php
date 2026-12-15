<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Tests\Feature;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Support\ServiceProvider;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\EditorPro\Contracts\ContentProtectionPolicy;
use Vaulter\EditorPro\Exchange\Contracts\BeforeArtifactLinkHook;
use Vaulter\EditorPro\Exchange\Contracts\DocxExchangeRuntime;
use Vaulter\EditorPro\Exchange\Contracts\ExchangeActorResolver;
use Vaulter\EditorPro\Exchange\Data\ExchangeRuntimeExportResult;
use Vaulter\EditorPro\Exchange\Data\ExchangeRuntimeImportResult;
use Vaulter\EditorPro\Exchange\Tests\TestCase;
use Vaulter\EditorPro\Review\Contracts\PendingSuggestionReservations;
use Vaulter\Media\Data\Snapshots\BlobSnapshot;

final class HostSpiBindingPreservationTest extends TestCase
{
    public static ?ExchangeActorResolver $preResolvedActorResolver = null;

    public static ?PendingSuggestionReservations $hostReservationsInstance = null;

    /** @return array<int, class-string> */
    protected function getPackageProviders($app): array
    {
        return [
            HostExchangeSpiBeforeProvider::class,
            ...parent::getPackageProviders($app),
            HostExchangeSpiAfterProvider::class,
        ];
    }

    protected function tearDown(): void
    {
        self::$preResolvedActorResolver = null;
        self::$hostReservationsInstance = null;

        parent::tearDown();
    }

    public function test_preserves_host_exchange_spi_bindings_and_lifetimes_across_kernel_boot(): void
    {
        // 1. Transient bind() remains transient and is not overwritten by NodeDocxExchangeRuntime.
        $runtimeA = $this->app->make(DocxExchangeRuntime::class);
        $runtimeB = $this->app->make(DocxExchangeRuntime::class);
        self::assertInstanceOf(HostTransientDocxRuntime::class, $runtimeA);
        self::assertInstanceOf(HostTransientDocxRuntime::class, $runtimeB);
        self::assertNotSame($runtimeA, $runtimeB);

        // 2. Pre-resolved singleton() preserves its cached instance and is not overwritten.
        self::assertNotNull(self::$preResolvedActorResolver);
        self::assertSame(self::$preResolvedActorResolver, $this->app->make(ExchangeActorResolver::class));

        // 3. Scoped binding preserves its scoped lifetime and is not overwritten.
        $policyA = $this->app->make(ContentProtectionPolicy::class);
        $policyB = $this->app->make(ContentProtectionPolicy::class);
        self::assertInstanceOf(HostScopedProtectionPolicy::class, $policyA);
        self::assertSame($policyA, $policyB);
        $this->app->forgetScopedInstances();
        $policyC = $this->app->make(ContentProtectionPolicy::class);
        self::assertInstanceOf(HostScopedProtectionPolicy::class, $policyC);
        self::assertNotSame($policyA, $policyC);

        // 4. Instance binding on PendingSuggestionReservations is not overwritten by JournalImportReservations.
        self::assertNotNull(self::$hostReservationsInstance);
        self::assertSame(self::$hostReservationsInstance, $this->app->make(PendingSuggestionReservations::class));
        self::assertSame(7, $this->app->make(PendingSuggestionReservations::class)->count('doc-1', 1));

        // 5. Alias binding on BeforeArtifactLinkHook is preserved and not replaced by default tagged hook.
        self::assertTrue($this->app->isAlias(BeforeArtifactLinkHook::class));
        self::assertInstanceOf(HostAliasedArtifactHook::class, $this->app->make(BeforeArtifactLinkHook::class));
    }
}

final class HostExchangeSpiBeforeProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(DocxExchangeRuntime::class, static fn (): DocxExchangeRuntime => new HostTransientDocxRuntime);

        $this->app->scoped(ContentProtectionPolicy::class, static fn (): ContentProtectionPolicy => new HostScopedProtectionPolicy);

        $this->app->singleton(HostAliasedArtifactHook::class);
        $this->app->alias(HostAliasedArtifactHook::class, BeforeArtifactLinkHook::class);
    }
}

final class HostExchangeSpiAfterProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ExchangeActorResolver::class, static fn (): ExchangeActorResolver => new HostSingletonActorResolver);
        HostSpiBindingPreservationTest::$preResolvedActorResolver = $this->app->make(ExchangeActorResolver::class);

        $reservations = new class implements PendingSuggestionReservations
        {
            public function count(string $documentId, int $generation): int
            {
                return 7;
            }
        };
        HostSpiBindingPreservationTest::$hostReservationsInstance = $reservations;
        $this->app->instance(PendingSuggestionReservations::class, $reservations);
    }
}

final class HostTransientDocxRuntime implements DocxExchangeRuntime
{
    public function importDocx(string $docxBytes, string $profileId, ?array $sourceMarker = null, array $options = []): ExchangeRuntimeImportResult
    {
        return new ExchangeRuntimeImportResult(blocked: false, sourceSha256: hash('sha256', $docxBytes), document: null, report: []);
    }

    public function exportDocx(
        array $document,
        string $profileId,
        ?array $sourceMarker = null,
        array $discussions = [],
        array $options = [],
        array $sections = [],
        array $revisions = [],
    ): ExchangeRuntimeExportResult {
        return new ExchangeRuntimeExportResult(blocked: false, docxBytes: '', docxSha256: hash('sha256', ''), report: []);
    }
}

final class HostSingletonActorResolver implements ExchangeActorResolver
{
    public function resolve(string $tenantId, string $projectScope, string $effectiveSubject): ?Authorizable
    {
        return null;
    }
}

final class HostScopedProtectionPolicy implements ContentProtectionPolicy
{
    public function allowsWrite(DriveContext $context, string $nodeId, string $operation): bool
    {
        return false;
    }

    public function allowsExport(DriveContext $context, string $nodeId, string $format): bool
    {
        return false;
    }
}

final class HostAliasedArtifactHook implements BeforeArtifactLinkHook
{
    public function beforeLinkArtifact(string $jobId, BlobSnapshot $artifact): void {}
}

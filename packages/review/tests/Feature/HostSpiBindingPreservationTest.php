<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Tests\Feature;

use Illuminate\Support\ServiceProvider;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\EditorPro\Review\Contracts\LegacyAttachResult;
use Vaulter\EditorPro\Review\Contracts\LegacyMirrorKey;
use Vaulter\EditorPro\Review\Contracts\LegacyMirrorPage;
use Vaulter\EditorPro\Review\Contracts\MirrorResult;
use Vaulter\EditorPro\Review\Contracts\OfficeMirrorState;
use Vaulter\EditorPro\Review\Contracts\ProposalMirrorPort;
use Vaulter\EditorPro\Review\Contracts\ProposalVisibilityPolicy;
use Vaulter\EditorPro\Review\Tests\TestCase;

final class HostSpiBindingPreservationTest extends TestCase
{
    public static ?ProposalVisibilityPolicy $hostVisibilityPolicy = null;

    /** @return array<int, class-string> */
    protected function getPackageProviders($app): array
    {
        return [
            HostReviewSpiBeforeProvider::class,
            ...parent::getPackageProviders($app),
            HostReviewSpiAfterProvider::class,
        ];
    }

    protected function tearDown(): void
    {
        self::$hostVisibilityPolicy = null;

        parent::tearDown();
    }

    public function test_preserves_host_review_spi_bindings_and_lifetimes_across_kernel_boot(): void
    {
        // Transient bind() on ProposalMirrorPort remains transient and is not overwritten by ProjectOfficeProposal.
        $mirrorA = $this->app->make(ProposalMirrorPort::class);
        $mirrorB = $this->app->make(ProposalMirrorPort::class);
        self::assertInstanceOf(HostTransientProposalMirror::class, $mirrorA);
        self::assertInstanceOf(HostTransientProposalMirror::class, $mirrorB);
        self::assertNotSame($mirrorA, $mirrorB);

        // Pre-resolved singleton on ProposalVisibilityPolicy is preserved.
        self::assertNotNull(self::$hostVisibilityPolicy);
        self::assertSame(self::$hostVisibilityPolicy, $this->app->make(ProposalVisibilityPolicy::class));
    }
}

final class HostReviewSpiBeforeProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ProposalMirrorPort::class, static fn (): ProposalMirrorPort => new HostTransientProposalMirror);
    }
}

final class HostReviewSpiAfterProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ProposalVisibilityPolicy::class, static fn (): ProposalVisibilityPolicy => new HostSingletonVisibilityPolicy);
        HostSpiBindingPreservationTest::$hostVisibilityPolicy = $this->app->make(ProposalVisibilityPolicy::class);
    }
}

final class HostTransientProposalMirror implements ProposalMirrorPort
{
    public function contractVersion(): int
    {
        return self::CONTRACT_VERSION;
    }

    public function project(OfficeMirrorState $event, ?DriveContext $editContext): MirrorResult
    {
        return MirrorResult::WorkspaceOnly;
    }

    public function scanLegacyProposals(string $tenantId, ?string $cursor, int $limit): LegacyMirrorPage
    {
        return new LegacyMirrorPage([], null);
    }

    public function attachLegacySuggestion(LegacyMirrorKey $key, OfficeMirrorState $authoritative): LegacyAttachResult
    {
        return LegacyAttachResult::NotFound;
    }
}

final class HostSingletonVisibilityPolicy implements ProposalVisibilityPolicy
{
    public function canRead(DriveContext $viewer, string $documentId, string $proposalId, string $blockId): bool
    {
        return false;
    }
}

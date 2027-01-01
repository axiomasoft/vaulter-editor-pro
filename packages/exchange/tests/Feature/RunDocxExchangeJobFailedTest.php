<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Packman\Context\Contracts\ContextResolverInterface;
use Packman\Context\Data\ScopeRef;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Configuration\TenancyOptions;
use Vaulter\Contracts\Tenancy\TenantResolver;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Exceptions\Profiles\ProfileRestrictionException;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Exchange\Configuration\ExchangeOptions;
use Vaulter\EditorPro\Exchange\Contracts\DocxExchangeRuntime;
use Vaulter\EditorPro\Exchange\Contracts\ExchangeActorResolver;
use Vaulter\EditorPro\Exchange\Data\ExchangeRuntimeExportResult;
use Vaulter\EditorPro\Exchange\Data\ExchangeRuntimeImportResult;
use Vaulter\EditorPro\Exchange\Data\RegisterExchangeJobInput;
use Vaulter\EditorPro\Exchange\Enums\ExchangeFormat;
use Vaulter\EditorPro\Exchange\Enums\ExchangeJobKind;
use Vaulter\EditorPro\Exchange\Enums\ExchangeJobState;
use Vaulter\EditorPro\Exchange\Exceptions\ExchangeException;
use Vaulter\EditorPro\Exchange\ExchangeManager;
use Vaulter\EditorPro\Exchange\Jobs\RunDocxExchangeJob;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeJobRepository;
use Vaulter\EditorPro\Exchange\Tests\TestCase;
use Vaulter\Tenancy\PackmanTenantResolver;
use Vaulter\Tenancy\RestoreTenantContext;
use Vaulter\Testing\Tenancy\MutableTenantResolver;

uses(TestCase::class, DatabaseMigrations::class);

/** A converter that is down: every call fails with the transient runtime error. */
final class UnavailableDocxRuntime implements DocxExchangeRuntime
{
    public function importDocx(string $docxBytes, string $profileId, ?array $sourceMarker = null, array $options = []): ExchangeRuntimeImportResult
    {
        throw ExchangeException::runtimeFailed('process_failed', 'converter unavailable');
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
        throw ExchangeException::runtimeFailed('process_failed', 'converter unavailable');
    }
}

/** Registers an export job for a fresh document and returns its ID and the queued worker that would run it. */
function registerExportJob(TestCase $test, string $requestKey): RunDocxExchangeJob
{
    $owner = AccessTestHelpers::user(1);
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);
    $drive = app(Vaulter::class)->drive($storage)->actingAs($owner);
    $docNode = app(DocumentsManager::class)->in($drive)->create('export-target', 'vaulter/rich-text', [
        'type' => 'doc',
        'content' => [['type' => 'paragraph', 'attrs' => ['blockId' => 'blk_p1'], 'content' => [['type' => 'text', 'text' => 'Body']]]],
    ]);

    $test->actingAs($owner)->withHeaders(['Idempotency-Key' => $requestKey])
        ->postJson('api/vaulter/v1/documents/'.$docNode->id.'/exchange-jobs', [
            'request_key' => $requestKey,
            'kind' => 'export',
            'profile_id' => 'standard',
        ]);

    $row = DB::table(app(DatabaseOptions::class)->table('document_exchange_jobs'))->where('request_key', $requestKey)->first();
    expect($row)->not->toBeNull();

    return new RunDocxExchangeJob(
        (string) $row->id,
        $drive->snapshot()->id,
        (string) $row->tenant_id,
        (string) $row->project_scope,
        (string) $row->effective_subject,
    );
}

it('fails the job once the queue gives up on a transient runtime error instead of leaving it queued', function (): void {
    app()->instance(DocxExchangeRuntime::class, new UnavailableDocxRuntime);

    // With the sync driver the queue gives up after the first attempt, which is exactly the "no more retries" case.
    $worker = registerExportJob($this, 'export-runtime-down');
    $job = app(ExchangeJobRepository::class)->findById($worker->jobId);

    expect($job?->state)->toBe(ExchangeJobState::Failed)
        ->and($job?->errorCode)->toBe('exchange_runtime_failed')
        ->and($job?->diagnosticsReport)->toBe(['reason' => 'process_failed']);
});

it('does not store the message of an unexpected worker exception', function (): void {
    config()->set('vaulter-editor-pro-exchange.auto_dispatch', false);
    $worker = registerExportJob($this, 'export-unexpected');

    $worker->failed(new RuntimeException('SQLSTATE[08006] at /srv/app/secret.php'));

    $job = app(ExchangeJobRepository::class)->findById($worker->jobId);
    expect($job?->state)->toBe(ExchangeJobState::Failed)
        ->and($job?->errorCode)->toBe('exchange_runtime_failed')
        ->and($job?->diagnosticsReport)->toBe(['reason' => 'worker_failed']);
});

it('leaves a job alone while a live worker still holds its lease', function (): void {
    config()->set('vaulter-editor-pro-exchange.auto_dispatch', false);
    $worker = registerExportJob($this, 'export-leased');
    $repo = app(ExchangeJobRepository::class);
    expect($repo->claimLease($worker->jobId, 300))->toBeString();

    $worker->failed(new RuntimeException('timed out'));

    expect($repo->findById($worker->jobId)?->state)->toBe(ExchangeJobState::Running);
});

it('redelivers expired and unpublished work to the original queue with its original actor', function (): void {
    Queue::fake();
    config()->set('vaulter-editor-pro-exchange.queue_name', 'docx-test');
    $worker = registerExportJob($this, 'recover-after-timeout');
    $jobs = app(ExchangeJobRepository::class);
    expect($jobs->claimLease($worker->jobId, 60))->toBeString();
    $worker->failed(new RuntimeException('queue attempts exhausted'));
    $manager = app(ExchangeManager::class);
    expect($manager->reclaimExpiredLeases())->toBe([]);
    Queue::assertPushed(RunDocxExchangeJob::class, 1);

    $this->travel(2)->minutes();
    expect($manager->reclaimExpiredLeases())->toBe([$worker->jobId])
        ->and($jobs->findById($worker->jobId)?->state)->toBe(ExchangeJobState::Queued);
    Queue::assertPushed(RunDocxExchangeJob::class, 2);
    foreach (Queue::pushed(RunDocxExchangeJob::class) as $delivery) {
        expect($delivery->driveId)->toBe($worker->driveId)
            ->and($delivery->tenantId)->toBe($worker->tenantId)
            ->and($delivery->projectScope)->toBe($worker->projectScope)
            ->and($delivery->effectiveSubject)->toBe($worker->effectiveSubject)
            ->and($delivery->queue)->toBe('docx-test');
    }

    // Losing the broker message after commit leaves a durable queued intent for the next maintenance run.
    expect($manager->reclaimExpiredLeases())->toBe([]);
    $this->travel(2)->minutes();
    expect($manager->reclaimExpiredLeases())->toBe([$worker->jobId]);
    Queue::assertPushed(RunDocxExchangeJob::class, 3);
});

it('initializes existing jobs once when upgrading the attempts column', function (): void {
    config()->set('vaulter-editor-pro-exchange.auto_dispatch', false);
    $worker = registerExportJob($this, 'upgrade-attempts');
    $table = app(DatabaseOptions::class)->table('document_exchange_jobs');
    DB::connection()->getSchemaBuilder()->dropColumns($table, 'attempts');
    $migration = require __DIR__.'/../../database/migrations/0001_01_01_000814_add_exchange_job_attempts.php';
    $migration->up();
    $row = DB::table($table)->where('id', $worker->jobId);
    expect($row->value('attempts'))->toEqual(0);
    (clone $row)->update(['attempts' => 2]);
    $migration->up();
    expect($row->value('attempts'))->toEqual(2);
});

it('counts only successful claims and stops redelivery after the last timeout', function (): void {
    Queue::fake();
    config()->set('vaulter-editor-pro-exchange.max_attempts', 2);
    $worker = registerExportJob($this, 'bounded-timeouts');
    $jobs = app(ExchangeJobRepository::class);
    $manager = app(ExchangeManager::class);
    $row = DB::table(app(DatabaseOptions::class)->table('document_exchange_jobs'))->where('id', $worker->jobId);
    expect((int) $row->value('attempts'))->toBe(0);

    foreach ([1, 2] as $attempt) {
        expect($jobs->claimLease($worker->jobId, 60))->toBeString();
        $worker->failed(new RuntimeException('timed out'));
        expect((int) $row->value('attempts'))->toBe($attempt)
            ->and($jobs->findById($worker->jobId)?->state)->toBe(ExchangeJobState::Running);
        $this->travel(2)->minutes();
        if ($attempt === 1) {
            expect($manager->reclaimExpiredLeases())->toBe([$worker->jobId])
                ->and($jobs->findById($worker->jobId)?->state)->toBe(ExchangeJobState::Queued);
            Queue::assertPushed(RunDocxExchangeJob::class, 2);
        }
    }

    expect($manager->reclaimExpiredLeases())->toBe([]);
    $job = $jobs->findById($worker->jobId);
    expect($job?->state)->toBe(ExchangeJobState::Failed)
        ->and($job?->errorCode)->toBe('attempts_exhausted')
        ->and($job?->finishedAt)->not->toBeNull()
        ->and($row->value('lease_token'))->toBeNull()
        ->and($row->value('lease_until'))->toBeNull()
        ->and($jobs->claimLease($worker->jobId, 60))->toBeNull();
    Queue::assertPushed(RunDocxExchangeJob::class, 2);
});

it('blocks direct redelivery of an exhausted expired lease before recovery', function (): void {
    config()->set('vaulter-editor-pro-exchange.auto_dispatch', false);
    config()->set('vaulter-editor-pro-exchange.max_attempts', 1);
    $worker = registerExportJob($this, 'direct-redelivery');
    $jobs = app(ExchangeJobRepository::class);
    expect($jobs->claimLease($worker->jobId, 60))->toBeString();
    $this->travel(2)->minutes();
    expect($jobs->claimLease($worker->jobId, 60))->toBeNull()
        ->and($jobs->findById($worker->jobId)?->errorCode)->toBe('attempts_exhausted');
});

it('keeps the processing lease live beyond the dispatched timeout', function (int $lease, int $runtime): void {
    Queue::fake();
    config()->set('vaulter-editor-pro-exchange.lease_seconds', $lease);
    config()->set('vaulter-editor-pro-exchange.runtime_timeout_seconds', $runtime);
    registerExportJob($this, 'lease-buffer');
    $options = app(ExchangeOptions::class);
    $delivery = Queue::pushed(RunDocxExchangeJob::class)->first();
    expect($delivery->timeout)->toBeGreaterThan($runtime)
        ->and($delivery->timeout)->toBeGreaterThanOrEqual($lease)
        ->and($options->leaseSeconds)->toBeGreaterThan($delivery->timeout);
})->with([[60, 30], [5, 90], [120, 30]]);

it('preserves failure diagnostics when failed() records the final processing attempt', function (): void {
    config()->set('vaulter-editor-pro-exchange.auto_dispatch', false);
    config()->set('vaulter-editor-pro-exchange.max_attempts', 1);
    $worker = registerExportJob($this, 'final-attempt-diagnostics');
    $jobs = app(ExchangeJobRepository::class);
    $token = $jobs->claimLease($worker->jobId, 60);
    expect($token)->toBeString();
    $jobs->releaseLeaseToQueued($worker->jobId, $token);

    $worker->failed(ExchangeException::runtimeFailed('process_failed', 'Conversion failed.'));

    $stored = $jobs->findById($worker->jobId);
    expect($stored?->state)->toBe(ExchangeJobState::Failed)
        ->and($stored?->errorCode)->toBe('exchange_runtime_failed');
});

it('keeps a later attempt queued when a fenced worker exhausts its own retries', function (): void {
    config()->set('vaulter-editor-pro-exchange.auto_dispatch', false);
    $worker = registerExportJob($this, 'another-worker-retry');
    $worker->failed(ExchangeException::leaseLost());
    expect(app(ExchangeJobRepository::class)->findById($worker->jobId)?->state)->toBe(ExchangeJobState::Queued);
});

it('ignores stale delivery scopes on execution and terminal failure', function (): void {
    config()->set('vaulter-editor-pro-exchange.auto_dispatch', false);
    $worker = registerExportJob($this, 'stale-delivery');
    $jobs = app(ExchangeJobRepository::class);
    $actors = Mockery::mock(ExchangeActorResolver::class);
    $actors->shouldNotReceive('resolve');
    $verify = static function (RunDocxExchangeJob $delivery) use ($jobs, $actors): void {
        $delivery->handle(app(Vaulter::class), $actors, $jobs);
        $delivery->failed(new RuntimeException('abandoned'));
        expect($jobs->findById($delivery->jobId)?->state)->toBe(ExchangeJobState::Queued);
    };

    foreach (['tenantId', 'driveId', 'projectScope', 'effectiveSubject'] as $field) {
        $verify(new RunDocxExchangeJob(
            $worker->jobId,
            $field === 'driveId' ? 'other' : $worker->driveId,
            $field === 'tenantId' ? 'other' : $worker->tenantId,
            $field === 'projectScope' ? 'other:'.$worker->driveId : $worker->projectScope,
            $field === 'effectiveSubject' ? 'user:other' : $worker->effectiveSubject,
        ));
    }
    Context::scope(fn () => $verify($worker), [RestoreTenantContext::CONTEXT_KEY => 'another-tenant']);

    $resolver = new MutableTenantResolver;
    app()->instance(TenantResolver::class, $resolver);
    app()->instance(TenancyOptions::class, new TenancyOptions(true, $resolver::class));
    foreach ([null, 'elsewhere'] as $active) {
        $resolver->tenant = $active;
        $verify($worker);
        Context::scope(fn () => $verify($worker), [RestoreTenantContext::CONTEXT_KEY => $worker->tenantId]);
    }
    $resolver->tenant = $worker->tenantId;
    $worker->failed(new RuntimeException('exhausted'));
    expect($jobs->findById($worker->jobId)?->state)->toBe(ExchangeJobState::Failed);
});

it('fails closed on missing, central or foreign Packman host scopes without hydrated Context', function (): void {
    config()->set('vaulter-editor-pro-exchange.auto_dispatch', false);
    $worker = registerExportJob($this, 'host-strict-delivery');
    $jobs = app(ExchangeJobRepository::class);
    $actors = Mockery::mock(ExchangeActorResolver::class);
    $actors->shouldNotReceive('resolve');
    $host = new class implements ContextResolverInterface
    {
        public ?ScopeRef $scope = null;

        public function current(): ?ScopeRef
        {
            return $this->scope;
        }
    };
    app()->instance(TenantResolver::class, new PackmanTenantResolver($host));
    app()->instance(TenancyOptions::class, new TenancyOptions(true, PackmanTenantResolver::class));

    foreach ([null, new ScopeRef('global'), new ScopeRef('elsewhere')] as $scope) {
        $host->scope = $scope;
        $worker->handle(app(Vaulter::class), $actors, $jobs);
        $worker->failed(new RuntimeException('abandoned'));
        expect($jobs->findById($worker->jobId)?->state)->toBe(ExchangeJobState::Queued);
    }

    $host->scope = new ScopeRef($worker->tenantId);
    $worker->failed(new RuntimeException('exhausted'));
    expect($jobs->findById($worker->jobId)?->state)->toBe(ExchangeJobState::Failed);
});

it('redacts raw exception messages when access is revoked or the node disappears before processing', function (): void {
    config()->set('vaulter-editor-pro-exchange.auto_dispatch', false);

    $owner = AccessTestHelpers::user(1);
    $reader = AccessTestHelpers::user(2);
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);
    $ownerDrive = app(Vaulter::class)->drive($storage)->actingAs($owner);
    $docNode = app(DocumentsManager::class)->in($ownerDrive)->create('redacted-diagnostics', 'vaulter/rich-text', [
        'type' => 'doc',
        'content' => [['type' => 'paragraph', 'attrs' => ['blockId' => 'blk_p1'], 'content' => [['type' => 'text', 'text' => 'Confidential']]]],
    ]);
    $grant = AccessTestHelpers::grant($docNode, RoleRegistry::READER, subjectId: 2);

    $readerDrive = app(Vaulter::class)->drive($storage)->actingAs($reader);
    $exchange = app(ExchangeManager::class);

    // Job 1: reader loses permission before worker processes -> raw exception message must NOT be stored.
    $job1 = $exchange->forDrive($readerDrive)->register($docNode, new RegisterExchangeJobInput(
        requestKey: 'redact-perm-denied',
        kind: ExchangeJobKind::Export,
        format: ExchangeFormat::Docx,
    ))['job'];
    $ownerDrive->access()->revoke($docNode->id, $grant->id);

    $processed1 = $exchange->forDrive($readerDrive)->process($job1->id);
    expect($processed1?->state)->toBe(ExchangeJobState::Failed)
        ->and($processed1?->errorCode)->toBe('permission_denied')
        ->and($processed1?->diagnosticsReport)->toBe(['reason' => 'permission_denied']);

    // Job 2: owner trashes node before worker processes -> raw node ID / message must NOT be stored.
    $job2 = $exchange->forDrive($ownerDrive)->register($docNode, new RegisterExchangeJobInput(
        requestKey: 'redact-node-trashed',
        kind: ExchangeJobKind::Export,
        format: ExchangeFormat::Docx,
    ))['job'];
    $ownerDrive->nodes()->trash($docNode->id);

    $processed2 = $exchange->forDrive($ownerDrive)->process($job2->id);
    expect($processed2?->state)->toBe(ExchangeJobState::Failed)
        ->and($processed2?->errorCode)->toBe('permission_denied')
        ->and($processed2?->diagnosticsReport)->toBe(['reason' => 'permission_denied']);

    // Job 3: ProfileRestrictionException persists generic 'profile_restricted' without raw message.
    $ownerDrive->trash()->restore($docNode->id);
    $job3 = $exchange->forDrive($ownerDrive)->register($docNode, new RegisterExchangeJobInput(
        requestKey: 'redact-profile-restricted',
        kind: ExchangeJobKind::Export,
        format: ExchangeFormat::Docx,
    ))['job'];
    app()->forgetScopedInstances();
    app()->instance(DocxExchangeRuntime::class, new class implements DocxExchangeRuntime
    {
        public function importDocx(string $docxBytes, string $profileId, ?array $sourceMarker = null, array $options = []): ExchangeRuntimeImportResult
        {
            throw ProfileRestrictionException::forOperation('secret-internal-op-name');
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
            throw ProfileRestrictionException::forOperation('secret-internal-op-name');
        }
    });

    $processed3 = app(ExchangeManager::class)->forDrive($ownerDrive)->process($job3->id);
    expect($processed3?->state)->toBe(ExchangeJobState::Failed)
        ->and($processed3?->errorCode)->toBe('permission_denied')
        ->and($processed3?->diagnosticsReport)->toBe(['reason' => 'profile_restricted']);
});

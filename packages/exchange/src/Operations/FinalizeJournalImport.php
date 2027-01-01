<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Operations;

use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Connection;
use Packman\Attributes\Internal;
use Packman\Context\Exceptions\ScopeUnavailableException;
use Vaulter\Collaboration\Contracts\CommandSettlementReader;
use Vaulter\Collaboration\Persistence\CommandActor;
use Vaulter\Configuration\TenancyOptions;
use Vaulter\Contracts\Tenancy\HostTenantResolver;
use Vaulter\Contracts\Tenancy\TenantResolver;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\Exceptions\CollaborationUnavailableException;
use Vaulter\Documents\State\CollaborativeState;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\EditorPro\Exchange\Data\ExchangeJobData;
use Vaulter\EditorPro\Exchange\Enums\ExchangeJobState;
use Vaulter\EditorPro\Exchange\Exceptions\ExchangeException;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeJobRepository;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeLookup;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeReviewStateStore;
use Vaulter\Tenancy\RestoreTenantContext;
use Vaulter\Tenancy\Tenancy;

/** Materialize settled imports under the same document and job locks for all delivery paths. */
#[Internal]
final readonly class FinalizeJournalImport
{
    public function __construct(
        private VaulterDatabase $database,
        private CollaborativeState $documents,
        private ExchangeJobRepository $jobs,
        private ExchangeLookup $lookup,
        private ExchangeReviewStateStore $reviewState,
        private ImportPreviewReader $previews,
        private RestoreTenantContext $context,
        private Container $container,
    ) {}

    public function recover(int $limit): int
    {
        if ($limit < 1 || ! $this->hasReader()) {
            return 0;
        }

        $tenancy = $this->container->make(TenancyOptions::class);
        $resolver = $tenancy->enabled || $tenancy->resolver !== null || $this->container->resolved(TenantResolver::class)
            ? $this->container->make(TenantResolver::class) : null;
        try {
            $current = $resolver?->current();
        } catch (ScopeUnavailableException) {
            return 0;
        }
        $hydrated = RestoreTenantContext::current();
        if (($resolver instanceof HostTenantResolver && $current === null)
            || ($current !== null && $hydrated !== null && (string) $current !== $hydrated)) {
            return 0;
        }
        $active = $current === null ? $hydrated : (string) $current;
        // Only unscoped scheduler discovery needs cross-tenant visibility under RLS.
        $batch = $tenancy->enabled && $tenancy->rls && $active === null
            ? Tenancy::without(fn (): array => $this->jobs->journalRecoveryBatch($limit))
            : $this->jobs->journalRecoveryBatch($limit, $active);

        $count = 0;
        foreach ($batch as $jobId => $tenant) {
            if (($active !== null && $active !== $tenant) || ($tenant === null && $tenancy->enabled)) {
                continue;
            }
            try {
                $recover = fn (): bool => $this->recoverOne($jobId);
                if ($tenant === null ? $recover() : $this->context->run($tenant, $recover)) {
                    $count++;
                }
            } catch (CollaborationUnavailableException|NodeNotFoundException|PermissionDeniedException) {
                // Missing bindings or revoked access must not prevent recovery of other jobs.
                continue;
            } catch (ExchangeException $error) {
                // Keep a failed materialization pinned for a later retry.
                report($error);
            }
        }

        return $count;
    }

    private function recoverOne(string $jobId): bool
    {
        $record = $this->settlement($jobId);
        if ($record === null) {
            return false;
        }

        $job = $this->database->transaction(fn (Connection $conn): ?ExchangeJobData => $this->jobs->findById($jobId, $conn));

        return $job?->state === ExchangeJobState::PreviewReady
            && $this->finalize($job, $record)->state !== ExchangeJobState::PreviewReady;
    }

    private function hasReader(): bool
    {
        return interface_exists(CommandSettlementReader::class) && $this->container->bound(CommandSettlementReader::class);
    }

    /** @return array<string, mixed>|null */
    public function settlement(string $jobId): ?array
    {
        if (! $this->hasReader()) {
            return null;
        }

        $meta = $this->jobs->findRawMetadata($jobId);
        if ($meta === null || $meta['apply_command_id'] === null || $meta['principal'] === null
            || $meta['state'] !== ExchangeJobState::PreviewReady->value || ! str_starts_with($meta['project_scope'], 'drive:')) {
            return null;
        }
        $document = $this->lookup->documentIdentity($meta['document_id']);
        if ($document === null || $meta['tenant_id'] !== (string) $this->lookup->normalizeTenantId($document['tenant_id'])) {
            return null;
        }

        $actor = new CommandActor(
            principal: $meta['principal'],
            tenant: $document['tenant_id'],
            project: $meta['project_scope'],
            subject: $meta['effective_subject'],
            driveId: substr($meta['project_scope'], 6),
            resourceId: $document['node_id'],
        );

        return $this->container->make(CommandSettlementReader::class)->settlement($actor, $meta['apply_command_id']);
    }

    /**
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>|null  $preview  Already read by an explicit apply.
     */
    public function finalize(ExchangeJobData $job, array $record, ?array $preview = null): ExchangeJobData
    {
        $state = $record['state'] ?? null;
        $receiptId = $record['receipt_id'] ?? null;
        if ($job->applyCommandId === null
            || ($record['command_id'] ?? null) !== $job->applyCommandId
            || ($record['document_id'] ?? $job->documentId) !== $job->documentId
            || ! is_int($record['generation'] ?? null) || $record['generation'] !== $job->sourceGeneration
            || ! in_array($state, ['committed', 'rejected'], true)) {
            return $job;
        }

        // Blob I/O must finish before taking the document lock. Rejections need no artifact.
        if ($state === 'committed') {
            if (! is_string($receiptId) || $receiptId === '') {
                return $job;
            }
            $preview ??= $this->previews->read($job->outputBlobId ?? throw ExchangeException::sourceUnavailable('preview_artifact_missing'));
            if (! is_array($preview['document'] ?? null)) {
                throw ExchangeException::sourceUnavailable('preview_document_corrupt');
            }
        }

        return $this->database->transaction(function (Connection $conn) use ($job, $record, $state, $receiptId, $preview): ExchangeJobData {
            $document = $this->documents->lockByDocumentId($job->documentId);
            if ($document === null) {
                return $job;
            }
            $locked = $this->jobs->lockForApply($conn, $job->id, $document->documentId);
            if ($locked->state === ExchangeJobState::Applied || $locked->state === ExchangeJobState::Failed) {
                return $locked;
            }
            if ($locked->state !== ExchangeJobState::PreviewReady || $locked->applyCommandId === null
                || $locked->applyCommandId !== $job->applyCommandId || $locked->outputBlobId !== $job->outputBlobId) {
                return $locked;
            }

            if ($state === 'rejected') {
                $reason = $record['rejection_code'] ?? null;

                return $this->jobs->rejectJournalApply($conn, $locked, is_string($reason) ? $reason : 'journal_rejected');
            }

            $meta = $this->jobs->findRawMetadata($locked->id);
            if ($meta === null || $meta['principal'] === null || $meta['project_scope'] !== 'drive:'.$document->driveId
                || $meta['tenant_id'] !== (string) $this->lookup->normalizeTenantId($document->tenantId)) {
                throw ExchangeException::runtimeFailed('journal_import_scope_invalid');
            }

            $applied = $this->jobs->markAppliedOnConnection($conn, $locked->id, $locked->applyCommandId, $receiptId);
            $this->reviewState->persistImportedStateOnConnection(
                conn: $conn,
                actorRef: $meta['principal'],
                tenantId: $document->tenantId,
                documentId: $locked->documentId,
                nodeId: $document->nodeId,
                jobId: $locked->id,
                generation: $record['generation'],
                position: is_int($record['to_seq'] ?? null) ? $record['to_seq'] : $document->stateVersion,
                schemaVersion: $document->schemaVersion,
                previewPayload: $preview,
                generationChanged: $document->generation !== $locked->sourceGeneration,
            );

            return $applied;
        });
    }
}

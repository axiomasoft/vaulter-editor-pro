<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Repositories;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use JsonException;
use Packman\Attributes\Internal;
use stdClass;
use Vaulter\Database\VaulterDatabase;
use Vaulter\EditorPro\Exchange\Configuration\ExchangeOptions;
use Vaulter\EditorPro\Exchange\Data\ExchangeJobData;
use Vaulter\EditorPro\Exchange\Enums\ExchangeFormat;
use Vaulter\EditorPro\Exchange\Enums\ExchangeJobKind;
use Vaulter\EditorPro\Exchange\Enums\ExchangeJobState;
use Vaulter\EditorPro\Exchange\Exceptions\ExchangeException;
use Vaulter\Media\Contracts\Cas\BlobPins;
use Vaulter\Support\Identity;
use Vaulter\ValueObjects\Access\ActorRef;
use WeakMap;

/** Persistence repository for `v_document_exchange_jobs` with lease/fencing and pin safety. */
#[Internal]
final readonly class ExchangeJobRepository
{
    public const string SOURCE_PIN_OWNER = 'editor_pro.exchange_source';

    public const string OUTPUT_PIN_OWNER = 'editor_pro.exchange_output';

    private const string TARGETS = '_exchange_export_targets';

    /** @var WeakMap<ExchangeJobData, mixed> Private metadata excluded from reports and receipts. */
    private WeakMap $targets;

    public function __construct(
        private VaulterDatabase $database,
        private ExchangeLookup $lookup,
        private BlobPins $pins,
        private ExchangeOptions $options,
    ) {
        $this->targets = new WeakMap;
    }

    public function exportTargets(ExchangeJobData $job): mixed
    {
        return $this->targets[$job] ?? null;
    }

    /** @param list<array<string,string>> $targets */
    public function backfillExportTargets(ExchangeJobData $job, array $targets): void
    {
        $this->database->transaction(function () use ($job, $targets): void {
            $query = $this->table()->where('id', $job->id)->where('source_blob_id', $job->sourceBlobId);
            $row = $query->lockForUpdate()->first();
            if (! $row instanceof stdClass) {
                return;
            }
            $report = $this->decodeReport($row);
            if (isset($report[self::TARGETS]) || ($report === null && $row->diagnostics_report !== null)) {
                return;
            }
            $report[self::TARGETS] = $targets;
            $query->update(['diagnostics_report' => json_encode($report, JSON_THROW_ON_ERROR)]);
        });
        $this->targets[$job] = $targets;
    }

    /**
     * Find or register an exchange job inside the current transaction.
     *
     * @param  list<array<string,string>>|null  $exportTargets
     * @return array{created: bool, job: ExchangeJobData}
     */
    public function findOrCreate(
        int|string $tenantId,
        string $projectScope,
        string $effectiveSubject,
        ActorRef $actorRef,
        int|string $documentId,
        string $requestKey,
        string $fingerprintHex,
        ExchangeJobKind $kind,
        ExchangeFormat $format,
        string $profileId,
        ?string $sourceBlobId,
        ?string $sourceRevisionId,
        ?int $sourceGeneration,
        ?int $sourcePosition,
        ?array $exportTargets = null,
    ): array {
        $conn = $this->lookup->connection();
        $scope = [
            'tenant_id' => $tenantId,
            'project_scope' => $projectScope,
            'effective_subject' => $effectiveSubject,
            'document_id' => $documentId,
            'request_key' => $requestKey,
        ];

        $existing = $this->table($conn)->where($scope)->lockForUpdate()->first();
        if ($existing instanceof stdClass) {
            return ['created' => false, 'job' => $this->replayExisting($existing, $fingerprintHex)];
        }

        $jobId = (string) Str::uuid7();
        $now = $this->lookup->dbNow($conn);
        $encodedFingerprint = $this->lookup->encodeFingerprintHex($fingerprintHex, $conn);

        try {
            $inserted = $this->database->transaction(function () use (
                $conn,
                $scope,
                $actorRef,
                $jobId,
                $encodedFingerprint,
                $kind,
                $format,
                $profileId,
                $sourceBlobId,
                $sourceRevisionId,
                $sourceGeneration,
                $sourcePosition,
                $exportTargets,
                $now,
            ): bool {
                return $this->table($conn)->insert($scope + [
                    'id' => $jobId,
                    'actor_ref' => self::encodeActor($actorRef),
                    'request_fingerprint' => $encodedFingerprint,
                    'kind' => $kind->value,
                    'format' => $format->value,
                    'profile_id' => $profileId,
                    'source_blob_id' => $sourceBlobId,
                    'source_revision_id' => $sourceRevisionId,
                    'source_generation' => $sourceGeneration,
                    'source_position' => $sourcePosition,
                    'output_blob_id' => null,
                    'apply_command_id' => null,
                    'apply_receipt_id' => null,
                    'state' => ExchangeJobState::Queued->value,
                    'diagnostics_report' => $exportTargets === null ? null
                        : json_encode([self::TARGETS => $exportTargets], JSON_THROW_ON_ERROR),
                    'error_code' => null,
                    'lease_token' => null,
                    'lease_until' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                    'finished_at' => null,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            $inserted = false;
        }

        if (! $inserted) {
            $winner = $this->table($conn)->where($scope)->lockForUpdate()->first();
            if (! $winner instanceof stdClass) {
                throw ExchangeException::runtimeFailed('registration_race_failed');
            }

            return ['created' => false, 'job' => $this->replayExisting($winner, $fingerprintHex)];
        }

        if ($sourceBlobId !== null) {
            $this->pins->pin($sourceBlobId, self::SOURCE_PIN_OWNER, $jobId);
        }

        $row = $this->table($conn)->where('id', $jobId)->first();
        if (! $row instanceof stdClass) {
            throw ExchangeException::runtimeFailed('inserted_job_missing');
        }

        return ['created' => true, 'job' => $this->toData($row)];
    }

    public function findForActor(
        int|string $tenantId,
        string $projectScope,
        string $effectiveSubject,
        int|string $documentId,
        string $jobId,
    ): ExchangeJobData {
        if (! $this->lookup->isUuid($jobId)) {
            throw ExchangeException::jobNotFound($jobId);
        }

        $row = $this->table()
            ->useWritePdo()
            ->where([
                'id' => $jobId,
                'tenant_id' => $tenantId,
                'project_scope' => $projectScope,
                'effective_subject' => $effectiveSubject,
                'document_id' => $documentId,
            ])
            ->first();

        if (! $row instanceof stdClass) {
            throw ExchangeException::jobNotFound($jobId);
        }

        return $this->toData($row);
    }

    public function findById(string $jobId, ?Connection $connection = null): ?ExchangeJobData
    {
        if (! $this->lookup->isUuid($jobId)) {
            return null;
        }

        $row = $this->table($connection)->where('id', $jobId)->first();

        return $row instanceof stdClass ? $this->toData($row) : null;
    }

    private function pendingQuery(Connection $conn): Builder
    {
        return $this->table($conn)
            ->where('kind', ExchangeJobKind::Import->value)
            ->where('state', ExchangeJobState::PreviewReady->value)
            ->whereNotNull('apply_command_id');
    }

    /** @return list<ExchangeJobData> */
    public function pendingJournalImports(
        string $documentId,
        ?string $commandId,
        string $subject,
        ?string $reservationId,
    ): array {
        return $this->database->transaction(function (Connection $conn) use ($documentId, $commandId, $subject, $reservationId): array {
            $query = $this->pendingQuery($conn)->where('document_id', $documentId)->where('effective_subject', $subject);
            if ($commandId !== null) {
                $query->where('apply_command_id', $commandId);
            }
            if ($reservationId !== null) {
                $query->where('reservation_command_id', $reservationId);
            }

            return array_map($this->toData(...), array_values($query->get()->all()));
        });
    }

    /** @return array<string, ?string> Job IDs mapped to the document's nullable tenant key. */
    public function journalRecoveryBatch(int $limit, ?string $tenantId = null): array
    {
        return $this->database->transaction(function (Connection $conn) use ($limit, $tenantId): array {
            // Rotate even unavailable jobs without extending pin retention or holding locks during I/O.
            $query = $this->pendingQuery($conn);
            if ($tenantId !== null) {
                $query->where('tenant_id', $tenantId);
            }
            // A scalar subquery keeps the document out of the job row lock.
            $tenant = $conn->table($this->lookup->table('documents'))->select('tenant_id')
                ->whereColumn('id', $this->lookup->table('document_exchange_jobs').'.document_id');
            $rows = $query->select('id')->selectSub($tenant, 'document_tenant')
                ->orderBy('journal_checks')->orderBy('id')->limit($limit)->lockForUpdate()->get();
            $batch = [];
            foreach ($rows as $row) {
                $batch[Identity::stringify($row->id)] = $row->document_tenant === null ? null : Identity::stringify($row->document_tenant);
            }
            if ($batch !== []) {
                $this->table($conn)->whereIn('id', array_keys($batch))->increment('journal_checks');
            }

            return $batch;
        });
    }

    /**
     * Raw row lookup returning scope metadata needed for queued worker recovery.
     *
     * @return array{id: string, tenant_id: string, project_scope: string, effective_subject: string, document_id: string, state: string, principal: ?ActorRef, apply_command_id: ?string}|null
     */
    public function findRawMetadata(string $jobId): ?array
    {
        if (! $this->lookup->isUuid($jobId)) {
            return null;
        }

        $row = $this->database->transaction(function (Connection $conn) use ($jobId): ?stdClass {
            $job = $this->table($conn)->where('id', $jobId);
            $row = $job->first(['id', 'tenant_id', 'project_scope', 'effective_subject', 'document_id', 'state', 'actor_ref', 'reservation_command_id', 'apply_command_id']);
            if ($row !== null && $row->actor_ref === null && $row->apply_command_id !== null && $row->state === ExchangeJobState::PreviewReady->value) {
                // Before 000804 only the deterministic proposal bound the scoped command to this job.
                // Terminal intents retain the typed principal without the running command's payload.
                $proposal = $row->reservation_command_id === null
                    ? ExchangeLookup::journalProposalId($jobId, Identity::stringify($row->apply_command_id))
                    : null;
                $identity = $this->linkedJournalCommand($conn, $proposal)->select('journal.intent')
                    ->whereIn('journal.state', ['committed', 'rejected']);
                $row->actor_ref = $job->selectSub($identity, 'identity')->value('identity');
            }

            return $row;
        });

        if (! $row instanceof stdClass) {
            return null;
        }

        return [
            'id' => Identity::stringify($row->id),
            'tenant_id' => Identity::stringify($row->tenant_id),
            'project_scope' => Identity::stringify($row->project_scope),
            'effective_subject' => Identity::stringify($row->effective_subject),
            'principal' => self::decodeActor($row->actor_ref, Identity::stringify($row->effective_subject)),
            'apply_command_id' => $row->apply_command_id === null ? null : Identity::stringify($row->apply_command_id),
            'document_id' => Identity::stringify($row->document_id),
            'state' => Identity::stringify($row->state),
        ];
    }

    private static function encodeActor(ActorRef $actor): ?string
    {
        return $actor->id === null ? null : json_encode(['principal_type' => $actor->type, 'principal_id' => $actor->id], JSON_THROW_ON_ERROR);
    }

    private static function decodeActor(mixed $raw, string $subject): ?ActorRef
    {
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($data)) {
            return null;
        }
        $type = $data['principal_type'] ?? null;
        $id = Identity::key($data['principal_id'] ?? null);
        if (! is_string($type) || $type === '' || $type === ActorRef::SYSTEM_TYPE || $id === null || $id === '') {
            return null;
        }
        $actor = new ActorRef($type, $id);

        return ExchangeLookup::subjectFor($actor) === $subject ? $actor : null;
    }

    /**
     * Atomically acquire or reclaim a lease on a queued or expired-running job.
     * Uses random UUIDv4 for `lease_token` (never timestamp-leaking UUIDv7).
     */
    public function claimLease(string $jobId, int $leaseSeconds, bool $countAttempt = true): ?string
    {
        if (! $this->lookup->isUuid($jobId)) {
            return null;
        }

        $token = (string) Str::uuid();

        return $this->database->transaction(function () use ($jobId, $token, $leaseSeconds, $countAttempt): ?string {
            $conn = $this->lookup->connection();
            $row = $this->table($conn)->where('id', $jobId)->lockForUpdate()->first();
            if (! $row instanceof stdClass) {
                return null;
            }

            $state = Identity::stringify($row->state);
            if ($state !== ExchangeJobState::Queued->value && $state !== ExchangeJobState::Running->value) {
                return null;
            }

            $leaseUntil = is_string($row->lease_until ?? null) ? $row->lease_until : null;
            if ($state === ExchangeJobState::Running->value && $this->lookup->isFuture($leaseUntil, $conn)) {
                return null;
            }

            $now = $this->lookup->dbNow($conn);
            // A broker redelivery can beat scheduled recovery to an expired lease.
            if ($countAttempt && $this->failIfExhausted($conn, $row, $now)) {
                return null;
            }

            $until = $this->lookup->dbFutureTimestamp($leaseSeconds, $conn);
            $attributes = [
                'state' => ExchangeJobState::Running->value,
                'lease_token' => $token,
                'lease_until' => $until,
                'updated_at' => $now,
            ];

            $query = $this->table($conn)
                ->where('id', $jobId)
                ->where('state', $state);

            $updated = $countAttempt
                ? $query->increment('attempts', 1, $attributes)
                : $query->update($attributes);

            return $updated === 1 ? $token : null;
        });
    }

    /**
     * Fenced transition to `preview_ready` (import) or `completed` (export), pinning output artifact under lock.
     *
     * @param  array<string, mixed>  $diagnosticsReport
     */
    public function finalizeOutput(
        string $jobId,
        string $leaseToken,
        ExchangeJobState $targetState,
        string $outputBlobId,
        array $diagnosticsReport,
    ): ExchangeJobData {
        if ($targetState !== ExchangeJobState::PreviewReady && $targetState !== ExchangeJobState::Completed) {
            throw ExchangeException::invalidCommand('Invalid finalize target state.');
        }

        return $this->database->transaction(function () use (
            $jobId,
            $leaseToken,
            $targetState,
            $outputBlobId,
            $diagnosticsReport,
        ): ExchangeJobData {
            $conn = $this->lookup->connection();
            $row = $this->table($conn)->where('id', $jobId)->lockForUpdate()->first();
            $this->assertActiveLease($conn, $row, $leaseToken);

            // Lock order per BlobPins contract: owner row lock FIRST, then Media pin.
            $this->pins->pin($outputBlobId, self::OUTPUT_PIN_OWNER, $jobId);

            $now = $this->lookup->dbNow($conn);
            $encodedReport = $this->encodeReport($row, $diagnosticsReport);
            $finishedAt = $targetState === ExchangeJobState::Completed ? $now : null;

            $affected = $this->table($conn)
                ->where('id', $jobId)
                ->where('state', ExchangeJobState::Running->value)
                ->where('lease_token', $leaseToken)
                ->update([
                    'state' => $targetState->value,
                    'output_blob_id' => $outputBlobId,
                    'diagnostics_report' => $encodedReport,
                    'error_code' => null,
                    'lease_token' => null,
                    'lease_until' => null,
                    'updated_at' => $now,
                    'finished_at' => $finishedAt,
                ]);

            if ($affected !== 1) {
                throw ExchangeException::leaseLost();
            }

            $fresh = $this->table($conn)->where('id', $jobId)->first();
            if (! $fresh instanceof stdClass) {
                throw ExchangeException::jobNotFound($jobId);
            }

            return $this->toData($fresh);
        });
    }

    /**
     * Fenced transition to terminal `failed` state with optional diagnostics report.
     *
     * @param  array<string, mixed>|null  $diagnosticsReport
     */
    public function markFailed(
        string $jobId,
        string $leaseToken,
        string $errorCode,
        ?array $diagnosticsReport = null,
    ): ExchangeJobData {
        return $this->database->transaction(function () use (
            $jobId,
            $leaseToken,
            $errorCode,
            $diagnosticsReport,
        ): ExchangeJobData {
            $conn = $this->lookup->connection();
            $row = $this->table($conn)->where('id', $jobId)->lockForUpdate()->first();
            $this->assertActiveLease($conn, $row, $leaseToken);

            $now = $this->lookup->dbNow($conn);
            $encodedReport = $this->encodeReport($row, $diagnosticsReport);

            $affected = $this->table($conn)
                ->where('id', $jobId)
                ->where('state', ExchangeJobState::Running->value)
                ->where('lease_token', $leaseToken)
                ->update([
                    'state' => ExchangeJobState::Failed->value,
                    'error_code' => substr($errorCode, 0, 64),
                    'diagnostics_report' => $encodedReport,
                    'lease_token' => null,
                    'lease_until' => null,
                    'updated_at' => $now,
                    'finished_at' => $now,
                ]);

            if ($affected !== 1) {
                throw ExchangeException::leaseLost();
            }

            $fresh = $this->table($conn)->where('id', $jobId)->first();
            if (! $fresh instanceof stdClass) {
                throw ExchangeException::jobNotFound($jobId);
            }

            return $this->toData($fresh);
        });
    }

    public function cancel(string $jobId): bool
    {
        $now = $this->lookup->dbNow($this->lookup->connection());
        $cancelled = $this->table()->where('id', $jobId)
            ->whereIn('state', [ExchangeJobState::Queued->value, ExchangeJobState::Running->value])
            ->update([
                'state' => ExchangeJobState::Failed->value,
                'error_code' => 'exchange_cancelled',
                'lease_token' => null,
                'lease_until' => null,
                'updated_at' => $now,
                'finished_at' => $now,
            ]);

        return $cancelled === 1 || $this->table()->useWritePdo()->where('id', $jobId)
            ->where('error_code', 'exchange_cancelled')->exists();
    }

    public function releaseLeaseToQueued(string $jobId, string $leaseToken): void
    {
        $this->database->transaction(function () use ($jobId, $leaseToken): void {
            $conn = $this->lookup->connection();
            $now = $this->lookup->dbNow($conn);

            $this->table($conn)
                ->where('id', $jobId)
                ->where('state', ExchangeJobState::Running->value)
                ->where('lease_token', $leaseToken)
                ->update([
                    'state' => ExchangeJobState::Queued->value,
                    'lease_token' => null,
                    'lease_until' => null,
                    'updated_at' => $now,
                ]);
        });
    }

    /**
     * Lock one job row on an existing transaction connection (e.g., `LockedDocumentMutation::connection()`).
     */
    public function lockForApply(Connection $conn, string $jobId, int|string $documentId): ExchangeJobData
    {
        $row = $this->table($conn)
            ->where('id', $jobId)
            ->where('document_id', $documentId)
            ->lockForUpdate()
            ->first();

        if (! $row instanceof stdClass) {
            throw ExchangeException::jobNotFound($jobId);
        }

        return $this->toData($row);
    }

    public function recordPendingJournalApply(
        Connection $conn,
        ExchangeJobData $locked,
        string $applyCommandId,
        ?string $commandRowId,
        int $slots,
        ActorRef $actor,
    ): ExchangeJobData {
        if ($locked->applyCommandId === $applyCommandId) {
            return $locked;
        }

        $this->table($conn)
            ->where('id', $locked->id)
            ->update([
                'apply_command_id' => $applyCommandId,
                'actor_ref' => self::encodeActor($actor),
                'reservation_command_id' => $commandRowId,
                'reserved_suggestions' => $slots,
                'updated_at' => $this->lookup->dbNow($conn),
            ]);

        return $this->findById($locked->id, $conn) ?? throw ExchangeException::jobNotFound($locked->id);
    }

    public function rejectJournalApply(Connection $conn, ExchangeJobData $locked, string $rejectionCode): ExchangeJobData
    {
        $now = $this->lookup->dbNow($conn);
        $report = $locked->diagnosticsReport ?? [];
        $report['rejection_code'] = $rejectionCode;
        $affected = $this->table($conn)
            ->where('id', $locked->id)
            ->where('kind', ExchangeJobKind::Import->value)
            ->where('state', ExchangeJobState::PreviewReady->value)
            ->where('apply_command_id', $locked->applyCommandId)
            ->update([
                'state' => ExchangeJobState::Failed->value,
                'error_code' => 'apply_rejected',
                'diagnostics_report' => $this->encodeReport(null, $report),
                'reserved_suggestions' => 0,
                'reservation_command_id' => null,
                'updated_at' => $now,
                'finished_at' => $now,
            ]);
        if ($affected !== 1) {
            throw ExchangeException::jobNotReady('apply_race');
        }

        return $this->findById($locked->id, $conn) ?? throw ExchangeException::jobNotFound($locked->id);
    }

    public function markAppliedOnConnection(
        Connection $conn,
        string $jobId,
        string $applyCommandId,
        string $applyReceiptId,
    ): ExchangeJobData {
        $now = $this->lookup->dbNow($conn);
        $affected = $this->table($conn)
            ->where('id', $jobId)
            ->where('kind', ExchangeJobKind::Import->value)
            ->where('state', ExchangeJobState::PreviewReady->value)
            ->update([
                'state' => ExchangeJobState::Applied->value,
                'apply_command_id' => $applyCommandId,
                'apply_receipt_id' => $applyReceiptId,
                'reserved_suggestions' => 0,
                'reservation_command_id' => null,
                'updated_at' => $now,
                'finished_at' => $now,
            ]);

        if ($affected !== 1) {
            throw ExchangeException::jobNotReady('apply_race');
        }

        $fresh = $this->table($conn)->where('id', $jobId)->first();
        if (! $fresh instanceof stdClass) {
            throw ExchangeException::jobNotFound($jobId);
        }

        return $this->toData($fresh);
    }

    /**
     * Reclaim expired workers and, with automatic dispatch, retry an old queued intent whose publication was lost.
     *
     * @param  (Closure(string, string, string, string): void)|null  $dispatch
     * @return list<string>
     */
    public function reclaimExpiredLeases(int $limit, int $retryAfterSeconds, ?Closure $dispatch): array
    {
        return $this->database->transaction(function () use ($limit, $retryAfterSeconds, $dispatch): array {
            $connection = $this->lookup->connection();
            $now = $this->lookup->dbNow($connection);
            $query = $this->table($connection)->where(static fn (Builder $running): Builder => $running
                ->where('state', ExchangeJobState::Running->value)
                ->where('lease_until', '<=', $now));
            if ($dispatch !== null) {
                $cutoff = $this->lookup->dbPastTimestamp($retryAfterSeconds, $connection);
                $query->orWhere(static fn (Builder $queued): Builder => $queued
                    ->where('state', ExchangeJobState::Queued->value)
                    ->where('updated_at', '<=', $cutoff));
            }

            $rows = $query->orderBy('updated_at')->orderBy('id')->limit($limit)->lockForUpdate()
                ->get(['id', 'tenant_id', 'project_scope', 'effective_subject', 'attempts']);
            $ids = [];
            foreach ($rows as $row) {
                $jobId = Identity::stringify($row->id);
                if ($this->failIfExhausted($connection, $row, $now)) {
                    continue;
                }
                $ids[] = $jobId;
                if ($dispatch !== null) {
                    $tenant = Identity::stringify($row->tenant_id);
                    $scope = Identity::stringify($row->project_scope);
                    $subject = Identity::stringify($row->effective_subject);
                    $this->database->afterCommit(static fn () => $dispatch($jobId, $tenant, $scope, $subject));
                }
            }
            if ($ids !== []) {
                $this->table($connection)->whereIn('id', $ids)->update([
                    'state' => ExchangeJobState::Queued->value,
                    'lease_token' => null,
                    'lease_until' => null,
                    'updated_at' => $now,
                ]);
            }

            return $ids;
        });
    }

    /** The caller holds the row lock and has ruled out a live lease. */
    private function failIfExhausted(Connection $connection, stdClass $row, string $now): bool
    {
        if ((int) Identity::stringify($row->attempts) < $this->options->maxAttempts) {
            return false;
        }

        $this->table($connection)->where('id', $row->id)->update([
            'state' => ExchangeJobState::Failed->value,
            'error_code' => 'attempts_exhausted',
            'lease_token' => null,
            'lease_until' => null,
            'updated_at' => $now,
            'finished_at' => $now,
        ]);

        return true;
    }

    /**
     * Purge expired terminal/stale exchange jobs and unpin their retained Media blobs inside one transaction.
     */
    public function purgeExpired(int $retentionSeconds, int $limit = 100): int
    {
        return $this->database->transaction(function () use ($retentionSeconds, $limit): int {
            $conn = $this->lookup->connection();
            $cutoff = $this->lookup->dbPastTimestamp($retentionSeconds, $conn);

            $candidates = $this->table($conn)
                ->whereIn('state', [
                    ExchangeJobState::Completed->value,
                    ExchangeJobState::Applied->value,
                    ExchangeJobState::Failed->value,
                    ExchangeJobState::PreviewReady->value,
                ])
                ->where('updated_at', '<=', $cutoff);
            $commands = $this->lookup->table('collaboration_commands');
            $candidates->where(function (Builder $eligible) use ($conn, $commands): void {
                $eligible->where('state', '!=', ExchangeJobState::PreviewReady->value)
                    ->orWhereNull('apply_command_id');
                // A missing user cannot read settlements. Only a positive match on the reserved
                // rejected row can release a linked preview without materializing it first.
                if ($conn->getSchemaBuilder()->hasTable($commands)) {
                    $eligible->orWhereExists($this->linkedJournalCommand($conn)->select('journal.id')->where('journal.state', 'rejected'));
                }
            });
            $rows = $candidates->orderBy('updated_at')
                ->limit($limit)
                ->lockForUpdate()
                ->get(['id', 'source_blob_id', 'output_blob_id']);

            if ($rows->isEmpty()) {
                return 0;
            }

            $deleteIds = [];
            foreach ($rows as $row) {
                $jobId = Identity::stringify($row->id);
                $sourceBlobId = $row->source_blob_id !== null ? Identity::stringify($row->source_blob_id) : null;
                $outputBlobId = $row->output_blob_id !== null ? Identity::stringify($row->output_blob_id) : null;

                if ($sourceBlobId !== null && $sourceBlobId !== '') {
                    $this->pins->unpin($sourceBlobId, self::SOURCE_PIN_OWNER, $jobId);
                }
                if ($outputBlobId !== null && $outputBlobId !== '') {
                    $this->pins->unpin($outputBlobId, self::OUTPUT_PIN_OWNER, $jobId);
                }
                $deleteIds[] = $jobId;
            }

            if ($deleteIds === []) {
                return 0;
            }

            return $this->table($conn)->whereIn('id', $deleteIds)->delete();
        });
    }

    /** Correlated to the outer exchange job. Untenanted jobs store a typed nil key. */
    private function linkedJournalCommand(Connection $conn, ?string $legacyProposal = null): Builder
    {
        $jobs = $this->lookup->table('document_exchange_jobs');
        $nil = $this->lookup->normalizeTenantId(null);

        $query = $conn->table($this->lookup->table('collaboration_commands'), 'journal');
        if ($legacyProposal === null) {
            $query->whereColumn('journal.id', $jobs.'.reservation_command_id');
        } else {
            $query->whereNull($jobs.'.reservation_command_id')->where('journal.proposal_id', $legacyProposal);
        }

        return $query->join($this->lookup->table('documents').' as doc', 'doc.id', '=', 'journal.document_id')
            ->whereColumn('journal.resource_id', 'doc.node_id')
            ->where(static fn (Builder $tenant) => $tenant->whereColumn('journal.tenant_id', 'doc.tenant_id')
                ->orWhere(static fn (Builder $central) => $central->whereNull('journal.tenant_id')->whereNull('doc.tenant_id')))
            ->whereColumn('journal.document_id', $jobs.'.document_id')
            ->whereColumn('journal.generation', $jobs.'.source_generation')
            ->whereColumn('journal.project_scope', $jobs.'.project_scope')
            ->whereColumn('journal.effective_subject', $jobs.'.effective_subject')
            ->whereColumn('journal.command_id', $jobs.'.apply_command_id')
            ->where(static fn (Builder $tenant) => $tenant->whereColumn('journal.tenant_id', $jobs.'.tenant_id')
                ->orWhere(static fn (Builder $central) => $central->whereNull('journal.tenant_id')->where($jobs.'.tenant_id', $nil)));
    }

    /**
     * Reconcile only this module's pins against the surviving owners in the purge transaction.
     * A worker's output pin and its owner row become visible together, so no pre-purge snapshot is needed.
     */
    public function releasePinsForDeletedJobs(Connection $conn): void
    {
        $references = $this->lookup->table('blob_references');
        $jobs = $this->lookup->table('document_exchange_jobs');

        foreach ([self::SOURCE_PIN_OWNER, self::OUTPUT_PIN_OWNER] as $owner) {
            $this->pins->releaseOwner($owner, static fn (): iterable => $conn
                ->table($references, 'exchange_pin')
                ->where('exchange_pin.owner_type', $owner)
                ->whereNotExists(static function (Builder $query) use ($jobs, $conn): void {
                    // reference_key is resolved from the outer pin query. Exchange keys are job UUIDs.
                    $query->from($jobs, 'exchange_job')
                        ->whereRaw(match ($conn->getDriverName()) {
                            'pgsql' => 'id = CAST(reference_key AS uuid)',
                            'mysql', 'mariadb' => 'id = CAST(reference_key AS CHAR(36))',
                            default => 'id = reference_key',
                        });
                })
                ->distinct()
                ->select('exchange_pin.reference_key')
                ->lazyById(column: 'exchange_pin.reference_key', alias: 'reference_key')
                ->map(static fn (stdClass $row): string => Identity::stringify($row->reference_key)));
        }
    }

    private function assertActiveLease(Connection $conn, mixed $row, string $leaseToken): void
    {
        if (! $row instanceof stdClass) {
            throw ExchangeException::leaseLost();
        }
        if (Identity::stringify($row->state) !== ExchangeJobState::Running->value
            || Identity::stringify($row->lease_token) !== $leaseToken) {
            throw ExchangeException::leaseLost();
        }
        $leaseUntil = is_string($row->lease_until ?? null) ? $row->lease_until : null;
        if (! $this->lookup->isFuture($leaseUntil, $conn)) {
            throw ExchangeException::leaseLost();
        }
    }

    private function replayExisting(stdClass $existing, string $fingerprintHex): ExchangeJobData
    {
        $storedHex = $this->lookup->decodeFingerprintHex($existing->request_fingerprint ?? null);
        if (! hash_equals($storedHex, strtolower($fingerprintHex))) {
            throw ExchangeException::idempotencyConflict();
        }

        return $this->toData($existing);
    }

    private function table(?Connection $connection = null): Builder
    {
        return ($connection ?? $this->lookup->connection())
            ->table($this->lookup->table('document_exchange_jobs'));
    }

    /** @param array<string, mixed>|null $report */
    private function encodeReport(mixed $row, ?array $report): ?string
    {
        // Only the registered snapshot can supply authorization metadata.
        unset($report[self::TARGETS]);
        if ($row instanceof stdClass && $row->kind === ExchangeJobKind::Export->value) {
            $targets = $this->decodeReport($row)[self::TARGETS] ?? null;
            if ($targets !== null) {
                $report[self::TARGETS] = $targets;
            }
        }

        return $report === null ? null
            : json_encode((object) $report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** @return array<string,mixed>|null */
    private function decodeReport(stdClass $row): ?array
    {
        $report = null;
        if (is_string($row->diagnostics_report ?? null) && $row->diagnostics_report !== '') {
            try {
                $decoded = json_decode($row->diagnostics_report, true, 512, JSON_THROW_ON_ERROR);
                if (is_array($decoded)) {
                    $out = [];
                    foreach ($decoded as $k => $v) {
                        $out[(string) $k] = $v;
                    }
                    $report = $out;
                }
            } catch (JsonException) {
                $report = null;
            }
        }

        return $report;
    }

    private function toData(stdClass $row): ExchangeJobData
    {
        $report = $this->decodeReport($row);
        $targets = $report[self::TARGETS] ?? null;
        unset($report[self::TARGETS]);

        $job = new ExchangeJobData(
            id: Identity::stringify($row->id),
            documentId: Identity::stringify($row->document_id),
            requestKey: Identity::stringify($row->request_key),
            kind: ExchangeJobKind::from(Identity::stringify($row->kind)),
            format: ExchangeFormat::from(Identity::stringify($row->format)),
            profileId: Identity::stringify($row->profile_id),
            state: ExchangeJobState::from(Identity::stringify($row->state)),
            sourceBlobId: $row->source_blob_id !== null ? Identity::stringify($row->source_blob_id) : null,
            sourceRevisionId: $row->source_revision_id !== null ? Identity::stringify($row->source_revision_id) : null,
            sourceGeneration: is_numeric($row->source_generation ?? null) ? (int) $row->source_generation : null,
            sourcePosition: is_numeric($row->source_position ?? null) ? (int) $row->source_position : null,
            outputBlobId: $row->output_blob_id !== null ? Identity::stringify($row->output_blob_id) : null,
            applyCommandId: $row->apply_command_id !== null ? Identity::stringify($row->apply_command_id) : null,
            applyReceiptId: $row->apply_receipt_id !== null ? Identity::stringify($row->apply_receipt_id) : null,
            diagnosticsReport: $targets !== null && $report === [] ? null : $report,
            errorCode: $row->error_code !== null ? Identity::stringify($row->error_code) : null,
            createdAt: CarbonImmutable::parse(Identity::stringify($row->created_at), 'UTC'),
            updatedAt: CarbonImmutable::parse(Identity::stringify($row->updated_at), 'UTC'),
            finishedAt: $row->finished_at !== null ? CarbonImmutable::parse(Identity::stringify($row->finished_at), 'UTC') : null,
        );

        if ($targets !== null) {
            $this->targets[$job] = $targets;
        }

        return $job;
    }
}

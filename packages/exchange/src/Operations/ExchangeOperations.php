<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Operations;

use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use Throwable;
use Vaulter\Collaboration\Configuration\CollaborationOptions;
use Vaulter\Collaboration\Contracts\CommandSettlementReader;
use Vaulter\Collaboration\Persistence\CommandActor;
use Vaulter\Collaboration\Persistence\CommandJournal;
use Vaulter\Collaboration\Persistence\RoomWriteConflict;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\Content\TipTap\BlockIdentity;
use Vaulter\Documents\Content\TipTap\TipTapContent;
use Vaulter\Documents\Content\TipTap\TipTapSchema;
use Vaulter\Documents\Contracts\AtomicDocumentMutation;
use Vaulter\Documents\Contracts\LockedDocumentMutation;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Documents\Exceptions\CollaborationUnavailableException;
use Vaulter\Documents\Exceptions\InvalidDocumentContentException;
use Vaulter\Documents\State\CollaborativeState;
use Vaulter\Drive\Contracts\DriveExtension;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\Drive\Data\Snapshots\NodeSnapshot;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Enums\DriveStatus;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Exceptions\DriveArchivedException;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Exceptions\Profiles\ProfileRestrictionException;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Contracts\ContentProtectionPolicy;
use Vaulter\EditorPro\Exchange\Configuration\ExchangeOptions;
use Vaulter\EditorPro\Exchange\Data\ApplyExchangeImportInput;
use Vaulter\EditorPro\Exchange\Data\ApplyExchangeReceiptData;
use Vaulter\EditorPro\Exchange\Data\ExchangeDownloadData;
use Vaulter\EditorPro\Exchange\Data\ExchangeJobData;
use Vaulter\EditorPro\Exchange\Data\ExchangePreviewData;
use Vaulter\EditorPro\Exchange\Data\RegisterExchangeJobInput;
use Vaulter\EditorPro\Exchange\Enums\ExchangeFormat;
use Vaulter\EditorPro\Exchange\Enums\ExchangeJobKind;
use Vaulter\EditorPro\Exchange\Enums\ExchangeJobState;
use Vaulter\EditorPro\Exchange\Exceptions\ExchangeException;
use Vaulter\EditorPro\Exchange\Http\Support\ExchangeDriveHandle;
use Vaulter\EditorPro\Exchange\Idempotency\ExchangeJobReceiptCodec;
use Vaulter\EditorPro\Exchange\Idempotency\ExchangeJobReplayAuthorizer;
use Vaulter\EditorPro\Exchange\Jobs\RunDocxExchangeJob;
use Vaulter\EditorPro\Exchange\Policies\ExportJobOptions;
use Vaulter\EditorPro\Exchange\Policies\PilotDocxSnapshotPolicy;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeJobRepository;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeLookup;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeReviewStateStore;
use Vaulter\EditorPro\Exchange\Runtime\CanonicalJson;
use Vaulter\EditorPro\Exchange\Runtime\PdfRenderer;
use Vaulter\Idempotency\IdempotentWrite;
use Vaulter\Media\Contracts\Cas\BlobStore;
use Vaulter\Media\Exceptions\Cas\BlobUnavailableException;
use Vaulter\Media\ValueObjects\Cas\BlobScope;
use Vaulter\Modules\ModuleId;
use Vaulter\Operations\OperationRunner;
use Vaulter\Operations\OperationSpec;
use Vaulter\Support\Identity;

/**
 * Public DOCX exchange operations scoped to one drive context:
 * job registration (import/export), status/preview retrieval, ACL-checked artifact download,
 * worker processing, and atomic CAS import application across snapshot (`AtomicDocumentMutation`)
 * and strict journal (`CommandJournal`) write modes.
 */
#[Api(since: '1.0')]
final readonly class ExchangeOperations implements DriveExtension
{
    private const string DOCX_MIME = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    #[Internal]
    public function __construct(
        private DriveContext $context,
        private Vaulter $vaulter,
        private DocumentsManager $documents,
        private AtomicDocumentMutation $mutations,
        private VaulterDatabase $database,
        private OperationRunner $runner,
        private BlobStore $blobs,
        private ExchangeJobRepository $jobs,
        private ExchangeJobProcessor $processor,
        private ImportPreviewReader $previews,
        private FinalizeJournalImport $journalImports,
        private ExchangeLookup $lookup,
        private ExchangeReviewStateStore $reviewState,
        private ExchangeOptions $options,
        private PilotDocxSnapshotPolicy $snapshotPolicy,
        private Container $container,
    ) {}

    /** @return array{created: bool, job: ExchangeJobData} */
    public function register(NodeSnapshot|string|int $document, RegisterExchangeJobInput $input): array
    {
        $requestKey = trim($input->requestKey);
        if ($requestKey === '' || strlen($requestKey) > 255) {
            throw ExchangeException::invalidCommand('request_key must contain 1..255 bytes.');
        }

        if (! in_array($input->format->value, $this->options->formats, true)) {
            throw ExchangeException::formatDisabled($input->format->value);
        }
        if ($input->format === ExchangeFormat::Pdf
            && ($input->kind !== ExchangeJobKind::Export || PdfRenderer::resolve($this->container, $this->options) === null)) {
            throw ExchangeException::formatDisabled($input->format->value);
        }

        $profileId = $input->profileId !== null && trim($input->profileId) !== ''
            ? trim($input->profileId)
            : $this->options->defaultProfile;
        if (! in_array($profileId, $this->options->profiles, true)) {
            throw ExchangeException::invalidCommand('Unsupported DOCX profile "'.$profileId.'".', 'invalid_profile');
        }

        $drive = $this->activeDrive();
        $nodeSnap = $drive->nodes()->find($document);
        $abilities = $drive->nodes()->abilities($nodeSnap)->flags;
        if ($input->kind === ExchangeJobKind::Import) {
            $this->assertWriteAllowed($nodeSnap->id, 'exchange.import');
        } else {
            $this->assertExportAllowed($nodeSnap->id, $input->format->value);
        }
        $docMeta = $this->lookup->documentForNode($nodeSnap->id);
        $docs = $this->documents->in($drive);
        $exportTargets = null;

        if ($input->kind === ExchangeJobKind::Import) {
            if (($abilities[Ability::Edit->value] ?? false) !== true) {
                throw PermissionDeniedException::forAbility(Ability::Edit->value);
            }
            $this->snapshotPolicy->assertImportWriteMode($docMeta['write_mode']);
            $head = $docs->content($nodeSnap);
            if (! $head->editable || $head->type !== 'vaulter/rich-text') {
                throw ExchangeException::unsupportedDocument('document_not_editable_richtext');
            }
            if ($input->sourceGeneration !== null && $input->sourceGeneration !== $head->epoch) {
                throw ExchangeException::stalePreview('generation_mismatch');
            }
            if ($input->sourcePosition !== null && $input->sourcePosition !== $head->stateVersion) {
                throw ExchangeException::stalePreview('position_mismatch');
            }

            $sourceBlobId = $this->resolveImportSourceBlobId($drive, $input);
            $sourceRevisionId = null;
            $sourceGeneration = $head->epoch;
            $sourcePosition = $head->stateVersion;
            $fingerprintInput = [
                'kind' => 'import',
                'format' => $input->format->value,
                'profile_id' => $profileId,
                'source_blob_id' => $sourceBlobId,
                ...($input->rawBytes === null && $input->sourceNodeId !== null ? [
                    'source_node_id' => $input->sourceNodeId,
                    'source_revision_id' => $input->sourceRevisionId,
                ] : []),
                'options' => $input->options,
            ];
            $requiredAbility = Ability::Edit;
        } else {
            if (($abilities[Ability::Download->value] ?? false) !== true) {
                throw PermissionDeniedException::forAbility(Ability::Download->value);
            }

            ExportJobOptions::assertAllowed($input->options);

            if ($input->sourceRevisionId !== null) {
                $targetSnap = $docs->content($nodeSnap, $input->sourceRevisionId);
                $revision = $targetSnap->revision;
                if ($revision !== null) {
                    $sourceRevisionId = $revision->id;
                    $sourceGeneration = $revision->epoch;
                    $sourcePosition = $revision->stateVersion;
                } else {
                    $sourceRevisionId = $input->sourceRevisionId;
                    $sourceGeneration = $targetSnap->epoch;
                    $sourcePosition = $targetSnap->stateVersion;
                }
            } else {
                $targetSnap = $docs->content($nodeSnap);
                $sourceRevisionId = null;
                $sourceGeneration = $input->sourceGeneration ?? $targetSnap->epoch;
                $sourcePosition = $input->sourcePosition ?? $targetSnap->stateVersion;

                if ($sourceGeneration !== $targetSnap->epoch || $sourcePosition !== $targetSnap->stateVersion) {
                    throw ExchangeException::stalePreview('export_head_mismatch');
                }
            }

            if ($targetSnap->type !== 'vaulter/rich-text') {
                throw ExchangeException::unsupportedDocument('unsupported_document_type');
            }

            $sections = $this->reviewState->loadSections($docMeta['id'], $sourceGeneration);
            $discussions = $this->reviewState->loadDiscussions($drive, $nodeSnap->id, $docMeta['id'], $sourceGeneration);
            $revisions = $sourceRevisionId === null
                ? $this->reviewState->loadOpenSuggestions($docMeta['id'], $sourceGeneration, viewer: $this->context)
                : [];

            $exportTargets = $this->reviewState->exportTargets($revisions);
            $snapshotEnvelope = CanonicalJson::encode([
                'document' => $targetSnap->content->toArray(),
                'source_marker' => [
                    'nodeId' => $nodeSnap->id,
                    'documentId' => $targetSnap->documentId,
                    'revisionId' => $sourceRevisionId,
                    'generation' => $sourceGeneration,
                    'position' => $sourcePosition,
                    'schemaVersion' => $targetSnap->schemaVersion,
                    'contentHash' => $targetSnap->content->contentHash(),
                    'projection' => is_string($input->options['projection'] ?? null) ? $input->options['projection'] : 'original',
                ],
                'sections' => $sections,
                'discussions' => $discussions,
                'revisions' => $revisions,
                'options' => $input->options,
            ]);
            $sourceBlobId = $this->commitBlobBytes($snapshotEnvelope);
            $fingerprintInput = [
                'kind' => 'export',
                'format' => $input->format->value,
                'profile_id' => $profileId,
                'source_revision_id' => $sourceRevisionId,
                'source_generation' => $sourceGeneration,
                'source_position' => $sourcePosition,
                'content_hash' => $targetSnap->content->contentHash(),
                ...($sections !== [] ? ['sections_hash' => CanonicalJson::sha256Hex($sections)] : []),
                ...($discussions !== [] ? ['discussions_hash' => CanonicalJson::sha256Hex($discussions)] : []),
                ...($revisions !== [] ? ['revisions_hash' => CanonicalJson::sha256Hex($revisions)] : []),
                'options' => $input->options,
            ];
            $requiredAbility = Ability::Download;
        }

        $fingerprintHex = $this->resolveFingerprintHex($input->requestFingerprintHex, $fingerprintInput);
        $tenantId = $docMeta['tenant_id'];
        $projectScope = ExchangeLookup::projectScope($this->context);
        $effectiveSubject = ExchangeLookup::effectiveSubject($this->context);
        $documentId = $docMeta['id'];

        $idempotency = new IdempotentWrite(
            codec: new ExchangeJobReceiptCodec($nodeSnap->id),
            authorizer: new ExchangeJobReplayAuthorizer($this->context, $this->vaulter, $nodeSnap->id, $requiredAbility),
            fingerprint: [
                'node' => $nodeSnap->id,
                'request_key' => $requestKey,
                'fingerprint' => $fingerprintHex,
            ],
        );

        /** @var array{created: bool, job: ExchangeJobData} $outcome */
        $outcome = $this->runner->write(
            new OperationSpec('exchange.jobs.register', new ModuleId('exchange')),
            $this->context->operation,
            function () use (
                $tenantId,
                $projectScope,
                $effectiveSubject,
                $documentId,
                $requestKey,
                $fingerprintHex,
                $input,
                $profileId,
                $sourceBlobId,
                $sourceRevisionId,
                $sourceGeneration,
                $sourcePosition,
                $exportTargets,
            ): array {
                try {
                    $res = $this->jobs->findOrCreate(
                        tenantId: $tenantId,
                        projectScope: $projectScope,
                        effectiveSubject: $effectiveSubject,
                        actorRef: $this->context->actor->ref(),
                        documentId: $documentId,
                        requestKey: $requestKey,
                        fingerprintHex: $fingerprintHex,
                        kind: $input->kind,
                        format: $input->format,
                        profileId: $profileId,
                        sourceBlobId: $sourceBlobId,
                        sourceRevisionId: $sourceRevisionId,
                        sourceGeneration: $sourceGeneration,
                        sourcePosition: $sourcePosition,
                        exportTargets: $exportTargets,
                    );
                } catch (ModelNotFoundException|BlobUnavailableException $e) {
                    throw ExchangeException::sourceUnavailable('blob_unavailable', $e);
                }

                if ($res['created'] && $this->options->autoDispatch) {
                    $jobId = $res['job']->id;
                    $this->database->afterCommit(fn () => RunDocxExchangeJob::enqueue(
                        $jobId, Identity::stringify($tenantId), $projectScope, $effectiveSubject, $this->options,
                    ));
                }

                return $res;
            },
            $idempotency,
        );

        if ($outcome['created'] && $this->options->autoDispatch) {
            $refreshed = $this->jobs->findById($outcome['job']->id);
            if ($refreshed !== null) {
                $outcome['job'] = $refreshed;
            }
        }

        $outcome['job'] = $this->processor->visibleJob($outcome['job'], $this->context);

        return $outcome;
    }

    /** Execute a single queued or lease-expired exchange job directly on behalf of the current drive handle. */
    public function process(string $jobId): ?ExchangeJobData
    {
        return $this->processor->process($jobId, $this->activeDrive(), $this->context);
    }

    /** True when cancellation won the race with publication, including a retry of the cancellation. */
    public function cancel(NodeSnapshot|string|int $document, string $jobId): bool
    {
        $drive = $this->activeDrive();
        $node = $drive->nodes()->find($document);
        if (($drive->nodes()->abilities($node)->flags[Ability::View->value] ?? false) !== true) {
            throw PermissionDeniedException::forAbility(Ability::View->value);
        }
        $meta = $this->lookup->documentForNode($node->id);
        $job = $this->jobs->findForActor(
            $meta['tenant_id'],
            ExchangeLookup::projectScope($this->context),
            ExchangeLookup::effectiveSubject($this->context),
            $meta['id'],
            $jobId,
        );

        return $this->jobs->cancel($job->id);
    }

    public function status(NodeSnapshot|string|int $document, string $jobId, bool $includePreview = true): ExchangePreviewData
    {
        $drive = $this->activeDrive();
        $nodeSnap = $drive->nodes()->find($document);
        $abilities = $drive->nodes()->abilities($nodeSnap)->flags;
        if (($abilities[Ability::View->value] ?? false) !== true) {
            throw PermissionDeniedException::forAbility(Ability::View->value);
        }
        $docMeta = $this->lookup->documentForNode($nodeSnap->id);

        $job = $this->jobs->findForActor(
            tenantId: $docMeta['tenant_id'],
            projectScope: ExchangeLookup::projectScope($this->context),
            effectiveSubject: ExchangeLookup::effectiveSubject($this->context),
            documentId: $docMeta['id'],
            jobId: $jobId,
        );

        if ($job->kind === ExchangeJobKind::Import
            && $job->state === ExchangeJobState::PreviewReady
            && $job->applyCommandId !== null) {
            $job = $this->syncPendingJournalState($nodeSnap->id, $job) ?? $job;
        }

        $job = $this->processor->visibleJob($job, $this->context);
        $previewDoc = null;
        $semantic = is_array($job->diagnosticsReport['semantic'] ?? null) ? self::stringMap($job->diagnosticsReport['semantic']) : null;
        if ($includePreview
            && $job->kind === ExchangeJobKind::Import
            && ($job->state === ExchangeJobState::PreviewReady || $job->state === ExchangeJobState::Applied)
            && $job->outputBlobId !== null) {
            $previewPayload = $this->previews->read($job->outputBlobId);
            $previewDoc = is_array($previewPayload['document'] ?? null) ? self::stringMap($previewPayload['document']) : null;
        }

        $applied = $job->state === ExchangeJobState::Applied;
        $appliedGeneration = null;
        $appliedPosition = null;
        if ($applied) {
            [$appliedGeneration, $appliedPosition] = $this->appliedCoordinates($nodeSnap->id, $job, $docMeta);
        }

        return new ExchangePreviewData(
            job: $job,
            previewDocument: $previewDoc,
            semantic: $semantic,
            writeMode: $applied ? $docMeta['write_mode'] : null,
            appliedGeneration: $appliedGeneration,
            appliedPosition: $appliedPosition,
        );
    }

    public function download(NodeSnapshot|string|int $document, string $jobId): ExchangeDownloadData
    {
        $nodeId = $document instanceof NodeSnapshot ? $document->id : $document;
        [$job, $blobId] = $this->authorizeDownload($nodeId, $jobId);
        $stream = $this->blobs->read($blobId);
        if (! is_resource($stream)) {
            throw ExchangeException::sourceUnavailable('output_blob_missing');
        }
        try {
            [$current, $currentBlob, $name] = $this->authorizeDownload($nodeId, $jobId);
            if ($currentBlob !== $blobId || $current->sourceBlobId !== $job->sourceBlobId) {
                throw ExchangeException::sourceUnavailable('job_changed');
            }
            if (! $this->processor->canReadExportSnapshot($current, $this->context)) {
                throw PermissionDeniedException::forAbility(Ability::Download->value);
            }
        } catch (Throwable $error) {
            fclose($stream);

            throw $error;
        }

        $baseName = pathinfo($name, PATHINFO_FILENAME);
        $cleaned = preg_replace('/[^A-Za-z0-9._-]+/', '-', $baseName);
        $safeBase = is_string($cleaned) && $cleaned !== '' ? $cleaned : 'document';
        $sha = is_string($job->diagnosticsReport['output_sha256'] ?? null) ? $job->diagnosticsReport['output_sha256'] : null;

        $mimeType = $job->format === ExchangeFormat::Pdf ? 'application/pdf' : self::DOCX_MIME;

        return new ExchangeDownloadData(
            stream: $stream,
            filename: $safeBase.'.'.$job->format->value,
            mimeType: $mimeType,
            sha256: $sha,
        );
    }

    /** @return array{ExchangeJobData, string, string} */
    private function authorizeDownload(string|int $document, string $jobId): array
    {
        $drive = $this->activeDrive();
        $nodeSnap = $drive->nodes()->find($document);
        $abilities = $drive->nodes()->abilities($nodeSnap)->flags;
        if ($nodeSnap->trashedAt !== null || ($abilities[Ability::View->value] ?? false) !== true
            || ($abilities[Ability::Download->value] ?? false) !== true) {
            throw PermissionDeniedException::forAbility(Ability::Download->value);
        }

        $docMeta = $this->lookup->documentForNode($nodeSnap->id);

        $job = $this->jobs->findForActor(
            tenantId: $docMeta['tenant_id'],
            projectScope: ExchangeLookup::projectScope($this->context),
            effectiveSubject: ExchangeLookup::effectiveSubject($this->context),
            documentId: $docMeta['id'],
            jobId: $jobId,
        );

        if ($job->kind !== ExchangeJobKind::Export) {
            throw ExchangeException::invalidCommand('Only export exchange jobs produce downloadable files.');
        }
        if ($job->state === ExchangeJobState::Queued || $job->state === ExchangeJobState::Running) {
            throw ExchangeException::jobNotReady($job->state->value);
        }
        if ($job->state !== ExchangeJobState::Completed || $job->outputBlobId === null) {
            throw ExchangeException::jobNotReady($job->state->value);
        }
        if (! in_array($job->format->value, $this->options->formats, true)) {
            throw ExchangeException::formatDisabled($job->format->value);
        }
        $this->assertExportAllowed($nodeSnap->id, $job->format->value);

        return [$job, $job->outputBlobId, $nodeSnap->name];
    }

    /**
     * Explicitly apply an import preview job once ACL and head generation/position match.
     * Supports both `snapshot` (`AtomicDocumentMutation`) and strict `journal` (`CommandJournal`) write modes.
     */
    public function apply(NodeSnapshot|string|int $document, string $jobId, ApplyExchangeImportInput $input): ApplyExchangeReceiptData
    {
        $applyCommandId = trim($input->applyCommandId);
        if ($applyCommandId === '' || strlen($applyCommandId) > 255) {
            throw ExchangeException::invalidCommand('apply_command_id must contain 1..255 bytes.');
        }

        $drive = $this->activeDrive();
        $nodeSnap = $drive->nodes()->find($document);
        $abilities = $drive->nodes()->abilities($nodeSnap)->flags;
        if (($abilities[Ability::Edit->value] ?? false) !== true) {
            throw PermissionDeniedException::forAbility(Ability::Edit->value);
        }
        $this->assertWriteAllowed($nodeSnap->id, 'exchange.apply');

        $docMeta = $this->lookup->documentForNode($nodeSnap->id);
        $tenantId = $docMeta['tenant_id'];
        $projectScope = ExchangeLookup::projectScope($this->context);
        $effectiveSubject = ExchangeLookup::effectiveSubject($this->context);

        $job = $this->jobs->findForActor($tenantId, $projectScope, $effectiveSubject, $docMeta['id'], $jobId);
        if ($job->kind !== ExchangeJobKind::Import) {
            throw ExchangeException::invalidCommand('Only import exchange jobs can be applied.');
        }
        if ($job->state === ExchangeJobState::Queued || $job->state === ExchangeJobState::Running) {
            throw ExchangeException::jobNotReady($job->state->value);
        }
        if ($job->state === ExchangeJobState::Failed) {
            if ($job->errorCode === 'apply_rejected') {
                throw self::rejectedPreview($job);
            }

            throw ExchangeException::unsafeArchive($job->errorCode ?? 'import_failed');
        }

        if ($job->state === ExchangeJobState::Applied) {
            if ($job->applyCommandId !== $applyCommandId) {
                throw ExchangeException::alreadyApplied();
            }

            $record = null;
            if ($docMeta['write_mode'] === 'journal') {
                try {
                    $record = $this->resolveCommandJournal()?->status($this->buildCommandActor($nodeSnap->id, $tenantId), $applyCommandId);
                } catch (RoomWriteConflict $conflict) {
                    if ($conflict->reason !== 'key_expired') {
                        throw $conflict;
                    }
                }
            }

            return $this->replayApplied($job, $applyCommandId, $docMeta, $record);
        }

        $this->snapshotPolicy->assertImportWriteMode($docMeta['write_mode']);

        if ((bool) ($job->diagnosticsReport['blocked'] ?? false) === true) {
            throw ExchangeException::profileBlocked();
        }
        if ($job->outputBlobId === null) {
            throw ExchangeException::sourceUnavailable('preview_artifact_missing');
        }

        $preview = $this->previews->read($job->outputBlobId);
        $rawDoc = $preview['document'] ?? null;
        if (! is_array($rawDoc)) {
            throw ExchangeException::sourceUnavailable('preview_document_corrupt');
        }
        $normalizedDoc = $this->normalizeTipTapArray(self::stringMap($rawDoc));

        if ($docMeta['write_mode'] === 'journal' || $job->applyCommandId !== null) {
            return $this->applyViaJournal($nodeSnap->id, $docMeta, $job, $applyCommandId, $normalizedDoc, $preview, $input);
        }

        return $this->applyViaSnapshotMutation($nodeSnap->id, $job, $applyCommandId, $normalizedDoc, $preview, $input);
    }

    /**
     * @param  array<string, mixed>  $normalizedDoc
     * @param  array<string, mixed>  $preview
     */
    private function applyViaSnapshotMutation(
        string $nodeId,
        ExchangeJobData $initialJob,
        string $applyCommandId,
        array $normalizedDoc,
        array $preview,
        ApplyExchangeImportInput $input,
    ): ApplyExchangeReceiptData {
        /** @var ApplyExchangeReceiptData $receipt */
        $receipt = $this->mutations->run($this->context, $nodeId, function (LockedDocumentMutation $locked) use (
            $initialJob,
            $applyCommandId,
            $normalizedDoc,
            $preview,
            $input,
            $nodeId,
        ): ApplyExchangeReceiptData {
            $state = $locked->snapshot();
            $lockedJob = $this->jobs->lockForApply($locked->connection(), $initialJob->id, $state->documentId);

            if ($lockedJob->state === ExchangeJobState::Applied) {
                if ($lockedJob->applyCommandId !== $applyCommandId) {
                    throw ExchangeException::alreadyApplied();
                }

                return new ApplyExchangeReceiptData(
                    job: $lockedJob,
                    applyCommandId: $applyCommandId,
                    applyReceiptId: $lockedJob->applyReceiptId,
                    writeMode: $state->writeMode,
                    generation: $state->generation,
                    position: $state->position,
                    replayed: true,
                );
            }

            if ($lockedJob->state !== ExchangeJobState::PreviewReady) {
                throw ExchangeException::jobNotReady($lockedJob->state->value);
            }
            if ($state->writeMode !== 'snapshot') {
                $this->snapshotPolicy->assertImportWriteMode($state->writeMode);

                throw ExchangeException::stalePreview('write_mode_changed');
            }
            if ($state->pending) {
                throw ExchangeException::stalePreview('document_state_pending');
            }

            $this->assertPreviewHead($lockedJob, $input, $state->generation, $state->position);

            $content = TipTapContent::fromArray($normalizedDoc, TipTapSchema::richText());
            $next = $locked->replace($content, $state->position);
            $receiptId = (string) Str::uuid7();

            $updatedJob = $this->jobs->markAppliedOnConnection(
                $locked->connection(),
                $lockedJob->id,
                $applyCommandId,
                $receiptId,
            );

            $this->reviewState->admitImportedSuggestions($locked->connection(), $lockedJob->documentId, $next->generation, $preview);
            $this->reviewState->persistImportedStateOnConnection(
                conn: $locked->connection(),
                actorRef: $this->context->actor->ref(),
                tenantId: $this->context->operation->tenant->id,
                documentId: $state->documentId,
                nodeId: $nodeId,
                jobId: $lockedJob->id,
                generation: $next->generation,
                position: $next->position,
                schemaVersion: $next->schemaVersion,
                previewPayload: $preview,
            );

            return new ApplyExchangeReceiptData(
                job: $updatedJob,
                applyCommandId: $applyCommandId,
                applyReceiptId: $receiptId,
                writeMode: $next->writeMode,
                generation: $next->generation,
                position: $next->position,
                replayed: false,
            );
        });

        return $receipt;
    }

    private function assertPreviewHead(ExchangeJobData $job, ApplyExchangeImportInput $input, int $generation, int $position): void
    {
        if ($job->sourceGeneration !== $generation || ($input->expectedGeneration !== null && $input->expectedGeneration !== $generation)) {
            throw ExchangeException::stalePreview('generation_changed');
        }
        if ($job->sourcePosition !== $position || ($input->expectedPosition !== null && $input->expectedPosition !== $position)) {
            throw ExchangeException::stalePreview('position_changed');
        }
    }

    /**
     * @param  array{collab_epoch: int, state_version: int, write_mode: string, ...}  $meta
     * @param  array<string, mixed>|null  $record
     */
    private function replayApplied(ExchangeJobData $job, string $applyCommandId, array $meta, ?array $record): ApplyExchangeReceiptData
    {
        $settled = $job->applyReceiptId !== null && ($record['receipt_id'] ?? null) === $job->applyReceiptId;

        return new ApplyExchangeReceiptData(
            job: $job,
            applyCommandId: $applyCommandId,
            applyReceiptId: $job->applyReceiptId,
            writeMode: $meta['write_mode'],
            generation: $settled && is_int($record['generation'] ?? null) ? $record['generation'] : $meta['collab_epoch'],
            position: $settled && is_int($record['to_seq'] ?? null) ? $record['to_seq'] : $meta['state_version'],
            replayed: true,
        );
    }

    /**
     * @param  array{id: int|string, node_id: int|string, tenant_id: int|string, type: string, collab_epoch: int, state_version: int, schema_version: int, write_mode: string}  $docMeta
     * @param  array<string, mixed>  $normalizedDoc
     * @param  array<string, mixed>  $preview
     */
    private function applyViaJournal(
        string $nodeId,
        array $docMeta,
        ExchangeJobData $job,
        string $applyCommandId,
        array $normalizedDoc,
        array $preview,
        ApplyExchangeImportInput $input,
    ): ApplyExchangeReceiptData {
        $journal = $this->resolveCommandJournal();
        if ($journal === null) {
            throw ExchangeException::unsupportedDocument('collaboration_journal_unavailable');
        }
        $actor = $this->buildCommandActor($nodeId, $docMeta['tenant_id']);

        try {
            $receipt = $this->database->transaction(function (Connection $conn) use (
                $journal, $actor, $nodeId, $job, $input, $applyCommandId, $normalizedDoc, $preview,
            ): ApplyExchangeReceiptData {
                // Status locks document authority first, matching journal and snapshot lock order.
                $record = $this->journalRecord($journal, $actor, $job, $applyCommandId);
                $lockedJob = $this->jobs->lockForApply($conn, $job->id, $job->documentId);
                if ($lockedJob->state === ExchangeJobState::Failed && $lockedJob->errorCode === 'apply_rejected') {
                    throw self::rejectedPreview($lockedJob);
                }
                $meta = $this->lookup->documentForNode($nodeId);

                if ($lockedJob->applyCommandId !== null && $lockedJob->applyCommandId !== $applyCommandId) {
                    throw $lockedJob->state === ExchangeJobState::Applied
                        ? ExchangeException::alreadyApplied()
                        : ExchangeException::idempotencyConflict('apply_command_id_mismatch');
                }

                if ($lockedJob->state === ExchangeJobState::Applied) {
                    return $this->replayApplied($lockedJob, $applyCommandId, $meta, $record);
                }

                if ($lockedJob->state !== ExchangeJobState::PreviewReady) {
                    throw ExchangeException::jobNotReady($lockedJob->state->value);
                }

                $this->snapshotPolicy->assertImportWriteMode($meta['write_mode']);

                $generation = $lockedJob->sourceGeneration;
                $position = $lockedJob->sourcePosition;
                if ($generation === null || $position === null) {
                    throw ExchangeException::stalePreview('preview_head_missing');
                }

                $replayed = $record !== null;
                $slots = 0;
                $readPosition = $position;
                $intent = [
                    'operation' => 'exchange.apply_import',
                    'exchange_job_id' => $lockedJob->id,
                    'format' => $lockedJob->format->value,
                    'profile_id' => $lockedJob->profileId,
                ];
                if ($record === null) {
                    $this->assertPreviewHead($lockedJob, $input, $meta['collab_epoch'], $meta['state_version']);
                    if ($meta['write_mode'] !== 'journal') {
                        throw ExchangeException::stalePreview('write_mode_changed');
                    }

                    $slots = $this->reviewState->admitImportedSuggestions($conn, $lockedJob->documentId, $generation, $preview);
                    $projected = $journal->projected($actor, $generation, $position);
                    if ($projected === null) {
                        throw ExchangeException::unsupportedDocument('collaboration_journal_unavailable');
                    }
                    $readPosition = $projected['position'];
                    $basePosition = $readPosition;
                    // The strict room seeds from JSON before it runs commands, unless it already has a checkpoint.
                    if ($readPosition === 0 && $this->container->make(CollaborativeState::class)->lock($nodeId)->collabState === null) {
                        $basePosition = 1;
                    }
                    $intent += [
                        'base_generation' => $generation,
                        'base_position' => $basePosition,
                        'atomic_effects' => [
                            ['effect' => 'exchange.apply_import', 'replacement' => $normalizedDoc],
                        ],
                    ];
                } else {
                    // Preserve the fingerprint of commands registered before the job link existed.
                    $intent['document'] = $normalizedDoc;
                }

                if ($record === null || $lockedJob->applyCommandId === null) {
                    $record = $journal->register(
                        scope: $actor,
                        key: $applyCommandId,
                        proposal: ExchangeLookup::journalProposalId($lockedJob->id, $applyCommandId),
                        digest: CanonicalJson::sha256Hex([
                            'exchange_job_id' => $lockedJob->id,
                            'document_id' => $lockedJob->documentId,
                            'apply_command_id' => $applyCommandId,
                            'generation' => $generation,
                            'position' => $position,
                            'document' => $normalizedDoc,
                        ]),
                        generation: $generation,
                        schema: is_int($record['schema_version'] ?? null) ? $record['schema_version'] : $meta['schema_version'],
                        readPosition: $readPosition,
                        intent: $intent,
                    );
                }

                $commandRowId = $record['id'] ?? null;
                if ($slots > 0 && ! is_string($commandRowId)) {
                    throw ExchangeException::runtimeFailed('journal_command_id_missing');
                }
                $pending = $this->jobs->recordPendingJournalApply(
                    $conn, $lockedJob, $applyCommandId, is_string($commandRowId) ? $commandRowId : null, $slots, $actor->principal,
                );
                $updatedJob = $this->journalImports->finalize($pending, $record, $preview);

                return new ApplyExchangeReceiptData(
                    job: $updatedJob,
                    applyCommandId: $applyCommandId,
                    applyReceiptId: $updatedJob->applyReceiptId,
                    writeMode: 'journal',
                    generation: is_int($record['generation'] ?? null) ? $record['generation'] : $generation,
                    position: is_int($record['to_seq'] ?? null) ? $record['to_seq'] : $position,
                    replayed: $replayed,
                    pendingCommit: $updatedJob->state === ExchangeJobState::PreviewReady,
                );
            });
            // Throw only after the terminal job and released reservations have committed.
            if ($receipt->job->state === ExchangeJobState::Failed) {
                throw self::rejectedPreview($receipt->job);
            }

            return $receipt;
        } catch (RoomWriteConflict $conflict) {
            throw match ($conflict->reason) {
                'key_conflict' => ExchangeException::idempotencyConflict('journal_key_conflict'),
                default => ExchangeException::stalePreview($conflict->reason),
            };
        }
    }

    /**
     * @param  array{collab_epoch: int, state_version: int, tenant_id: int|string, ...}  $docMeta
     * @return array{0: int, 1: int}
     */
    private function appliedCoordinates(string $nodeId, ExchangeJobData $job, array $docMeta): array
    {
        if ($job->applyReceiptId !== null && ! $this->context->actor->isSystem()) {
            // A settled journal receipt retains its marker across replay expiry and mode changes.
            try {
                $marker = $this->resolveCommandJournal()?->receiptMarker(
                    $this->buildCommandActor($nodeId, $docMeta['tenant_id']),
                    $job->applyReceiptId,
                );
                if ($marker !== null) {
                    return [$marker['generation'], $marker['position']];
                }
            } catch (NodeNotFoundException) {
                // A snapshot job can be read without a collaboration identity.
            }
        }

        return [$docMeta['collab_epoch'], $docMeta['state_version']];
    }

    private static function rejectedPreview(ExchangeJobData $job): ExchangeException
    {
        $reason = $job->diagnosticsReport['rejection_code'] ?? null;

        return ExchangeException::stalePreview(is_string($reason) ? $reason : 'journal_rejected');
    }

    /** @return array<string, mixed>|null */
    private function journalRecord(CommandJournal $journal, CommandActor $actor, ExchangeJobData $job, string $key): ?array
    {
        try {
            return $journal->status($actor, $key);
        } catch (RoomWriteConflict $conflict) {
            if ($conflict->reason !== 'key_expired' || $job->applyCommandId !== $key) {
                throw $conflict;
            }

            if (! interface_exists(CommandSettlementReader::class) || ! $this->container->bound(CommandSettlementReader::class)) {
                return ['state' => 'running'];
            }
            $settled = $this->container->make(CommandSettlementReader::class)->settlement($actor, $key);
            if ($settled !== null) {
                return $settled;
            }

            // A null settlement means running or unknown. Only an absent scoped row rules out
            // a live command. A second key_expired still proves the row exists.
            try {
                return $journal->status($actor, $key) ?? [
                    'state' => 'rejected', 'rejection_code' => 'key_expired',
                    'command_id' => $key, 'generation' => $job->sourceGeneration,
                ];
            } catch (RoomWriteConflict $current) {
                if ($current->reason !== 'key_expired') {
                    throw $current;
                }

                return ['state' => 'running'];
            }
        }
    }

    private function syncPendingJournalState(string $nodeId, ExchangeJobData $job): ?ExchangeJobData
    {
        $journal = $this->resolveCommandJournal();
        if ($job->applyCommandId === null || $journal === null) {
            return null;
        }

        $docMeta = $this->lookup->documentForNode($nodeId);
        $actor = $this->buildCommandActor($nodeId, $docMeta['tenant_id']);
        try {
            $record = $this->journalRecord($journal, $actor, $job, $job->applyCommandId);
        } catch (CollaborationUnavailableException|RoomWriteConflict) {
            return null;
        }

        return $record === null ? null : $this->journalImports->finalize($job, $record);
    }

    private function resolveImportSourceBlobId(DriveHandle $drive, RegisterExchangeJobInput $input): string
    {
        if ($input->rawBytes !== null) {
            if (strlen($input->rawBytes) > $this->options->maxImportBytes) {
                throw ExchangeException::zipLimitExceeded('import_size_limit');
            }

            return $this->commitBlobBytes($input->rawBytes);
        }

        if ($input->sourceNodeId !== null && $input->sourceNodeId !== '') {
            try {
                $fileStream = $drive->files()->read($input->sourceNodeId, $input->sourceRevisionId);
            } catch (NodeNotFoundException) {
                throw ExchangeException::sourceUnavailable('source_node_not_found');
            } catch (PermissionDeniedException|ProfileRestrictionException) {
                throw PermissionDeniedException::forAbility(Ability::Download->value);
            }

            $bytes = '';
            try {
                while (! feof($fileStream->stream)) {
                    $chunk = fread($fileStream->stream, 65_536);
                    if ($chunk === false) {
                        throw ExchangeException::sourceUnavailable('source_stream_failed');
                    }
                    if ($chunk === '') {
                        continue;
                    }
                    $bytes .= $chunk;
                    if (strlen($bytes) > $this->options->maxImportBytes) {
                        throw ExchangeException::zipLimitExceeded('import_size_limit');
                    }
                }
            } finally {
                fclose($fileStream->stream);
            }

            return $this->commitBlobBytes($bytes);
        }

        if ($input->sourceBlobId !== null && trim($input->sourceBlobId) !== '') {
            throw PermissionDeniedException::forAbility(Ability::Download->value);
        }

        throw ExchangeException::invalidCommand('Import requires an uploaded file or an authorized source.node_id.');
    }

    /**
     * @param  array<string, mixed>  $fingerprintInput
     */
    private function resolveFingerprintHex(?string $clientHex, array $fingerprintInput): string
    {
        if ($clientHex !== null && $clientHex !== '') {
            $norm = strtolower(trim($clientHex));
            if (preg_match('/\A[0-9a-f]{64}\z/', $norm) !== 1) {
                throw ExchangeException::invalidCommand('request_fingerprint must be a 64-character hex SHA-256 digest.');
            }
        }

        return CanonicalJson::sha256Hex($fingerprintInput);
    }

    private function commitBlobBytes(string $bytes): string
    {
        $blob = ExchangeBlobWriter::commitBytes(
            $this->blobs,
            BlobScope::forUpload(
                'tenant',
                $this->context->operation->tenant->id,
                $this->context->operation->scope->id,
            ),
            $bytes,
            'exchange.operations.commit_blob',
        );

        return $blob->id;
    }

    /**
     * @param  array<string, mixed>  $doc
     * @return array<string, mixed>
     */
    private function normalizeTipTapArray(array $doc): array
    {
        $schema = TipTapSchema::richText();
        [$decayed, $lossless] = TipTapContent::decayReporting($doc, $schema);
        if (! $lossless) {
            throw ExchangeException::profileBlocked('host_schema_loss');
        }
        $withBlockIds = BlockIdentity::assignMissing($decayed->withSanitizedUrls()->toArray());
        try {
            return TipTapContent::fromArray($withBlockIds, $schema)->toArray();
        } catch (InvalidDocumentContentException $e) {
            throw ExchangeException::unsupportedDocument($e->getMessage());
        }
    }

    private function resolveCommandJournal(): ?CommandJournal
    {
        if (! class_exists(CommandJournal::class) || ! class_exists(CollaborationOptions::class)) {
            return null;
        }
        if (! $this->container->bound(CommandJournal::class) && ! $this->container->bound(CollaborationOptions::class)) {
            return null;
        }

        try {
            return $this->container->make(CommandJournal::class);
        } catch (Throwable) {
            return null;
        }
    }

    private function buildCommandActor(string $nodeId, int|string $tenantId): CommandActor
    {
        $ref = $this->context->actor->ref();
        $driveTenant = $this->context->operation->tenant->id;
        $fallbackTenant = trim((string) $tenantId);
        // ExchangeLookup::normalizeTenantId(null) encodes SQL NULL as a typed nil sentinel; CommandActor expects null for untenanted drives.
        $commandTenant = match (true) {
            is_string($driveTenant) && trim($driveTenant) !== '' => trim($driveTenant),
            ! in_array($fallbackTenant, ['', '0', '00000000-0000-0000-0000-000000000000', '00000000000000000000000000'], true) => $fallbackTenant,
            default => null,
        };

        return new CommandActor(
            principal: $ref,
            tenant: $commandTenant,
            project: ExchangeLookup::projectScope($this->context),
            subject: ExchangeLookup::effectiveSubject($this->context),
            driveId: $this->context->operation->scope->id,
            resourceId: $nodeId,
        );
    }

    private function assertWriteAllowed(string $nodeId, string $operation): void
    {
        $policy = $this->protectionPolicy();
        if ($policy !== null && ! $policy->allowsWrite($this->context, $nodeId, $operation)) {
            throw PermissionDeniedException::forAction($operation);
        }
    }

    private function assertExportAllowed(string $nodeId, string $format): void
    {
        $policy = $this->protectionPolicy();
        if ($policy !== null && ! $policy->allowsExport($this->context, $nodeId, $format)) {
            throw PermissionDeniedException::forAction('exchange.export');
        }
    }

    private function protectionPolicy(): ?ContentProtectionPolicy
    {
        if (! interface_exists(ContentProtectionPolicy::class) || ! $this->container->bound(ContentProtectionPolicy::class)) {
            return null;
        }

        return $this->container->make(ContentProtectionPolicy::class);
    }

    private function activeDrive(): DriveHandle
    {
        $drive = ExchangeDriveHandle::fromContext($this->vaulter, $this->context);
        if ($drive->snapshot()->status !== DriveStatus::Active) {
            throw DriveArchivedException::forDrive($drive->snapshot()->id);
        }

        return $drive;
    }

    /**
     * @param  array<array-key, mixed>  $raw
     * @return array<string, mixed>
     */
    private static function stringMap(array $raw): array
    {
        $out = [];
        foreach ($raw as $k => $v) {
            $out[(string) $k] = $v;
        }

        return $out;
    }
}

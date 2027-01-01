<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Operations;

use Illuminate\Contracts\Container\Container;
use JsonException;
use Packman\Attributes\Internal;
use Throwable;
use Vaulter\Documents\Content\TipTap\BlockIdentity;
use Vaulter\Documents\Content\TipTap\TipTapContent;
use Vaulter\Documents\Content\TipTap\TipTapSchema;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Exceptions\Profiles\ProfileRestrictionException;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\EditorPro\Exchange\Configuration\ExchangeOptions;
use Vaulter\EditorPro\Exchange\Contracts\BeforeArtifactLinkHook;
use Vaulter\EditorPro\Exchange\Contracts\DocxExchangeRuntime;
use Vaulter\EditorPro\Exchange\Data\ExchangeJobData;
use Vaulter\EditorPro\Exchange\Enums\ExchangeFormat;
use Vaulter\EditorPro\Exchange\Enums\ExchangeJobKind;
use Vaulter\EditorPro\Exchange\Enums\ExchangeJobState;
use Vaulter\EditorPro\Exchange\Exceptions\ExchangeException;
use Vaulter\EditorPro\Exchange\Policies\ExportJobOptions;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeJobRepository;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeLookup;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeReviewStateStore;
use Vaulter\EditorPro\Exchange\Runtime\CanonicalJson;
use Vaulter\EditorPro\Exchange\Runtime\LegacyImportRegistry;
use Vaulter\EditorPro\Exchange\Runtime\PdfRenderer;
use Vaulter\EditorPro\Exchange\Security\DocxZipArchiveGuard;
use Vaulter\Media\Contracts\Cas\BlobStore;
use Vaulter\Media\Data\Snapshots\BlobSnapshot;
use Vaulter\Media\Exceptions\Cas\BlobUnavailableException;
use Vaulter\Media\ValueObjects\Cas\BlobScope;

/**
 * Worker processor executing queued/expired DOCX import and export jobs with lease fencing,
 * pre-parse archive security inspection, TipTap normalization, and crash-safe Media artifact pinning.
 */
#[Internal]
final readonly class ExchangeJobProcessor
{
    public function __construct(
        private DocumentsManager $documents,
        private BlobStore $blobs,
        private DocxZipArchiveGuard $zipGuard,
        private DocxExchangeRuntime $runtime,
        private ExchangeJobRepository $jobs,
        private ExchangeLookup $lookup,
        private ExchangeReviewStateStore $reviewState,
        private ExchangeOptions $options,
        private Container $container,
        private ?LegacyImportRegistry $legacyRegistry = null,
    ) {}

    public function process(string $jobId, DriveHandle $drive, DriveContext $viewer): ?ExchangeJobData
    {
        $meta = $this->jobs->findRawMetadata($jobId);
        $driveSnap = $drive->snapshot();
        if ($meta === null || $meta['tenant_id'] !== (string) $this->lookup->normalizeTenantId($driveSnap->tenantId)
            || $meta['project_scope'] !== ExchangeLookup::projectScope($viewer)
            || $meta['effective_subject'] !== ExchangeLookup::effectiveSubject($viewer)) {
            return null;
        }

        $nodeId = $this->lookup->nodeIdForDocument($meta['document_id']);
        $token = $this->jobs->claimLease($jobId, $this->options->leaseSeconds);
        $job = $this->jobs->findById($jobId);
        if ($job === null) {
            return null;
        }

        if ($token === null) {
            if ($nodeId === null) {
                return null;
            }
            try {
                $node = $drive->nodes()->find($nodeId);
            } catch (NodeNotFoundException) {
                return null;
            }
            if (($drive->nodes()->abilities($node)->flags[Ability::View->value] ?? false) !== true) {
                throw PermissionDeniedException::forAbility(Ability::View->value);
            }

            return $this->visibleJob($job, $viewer);
        }

        try {
            if ($nodeId === null) {
                throw ExchangeException::jobNotFound($jobId);
            }

            $blobScope = BlobScope::forUpload('tenant', $driveSnap->tenantId, $driveSnap->id);
            $docs = $this->documents->in($drive);

            $nodeSnap = $drive->nodes()->find($nodeId);
            $abilities = $drive->nodes()->abilities($nodeSnap)->flags;

            if ($job->kind === ExchangeJobKind::Import) {
                if (($abilities[Ability::Edit->value] ?? false) !== true) {
                    throw PermissionDeniedException::forAbility(Ability::Edit->value);
                }
                $head = $docs->content($nodeSnap);
                if (! $head->editable || $head->type !== 'vaulter/rich-text') {
                    throw ExchangeException::unsupportedDocument('uneditable_or_unsupported_type');
                }

                return $this->processImport($job, $token, $blobScope, $nodeSnap->id, $head->epoch, $head->stateVersion);
            }

            if (($abilities[Ability::Download->value] ?? false) !== true) {
                throw PermissionDeniedException::forAbility(Ability::Download->value);
            }

            return $this->processExport($job, $token, $blobScope, $drive, $nodeSnap->id, $viewer);
        } catch (ExchangeException $error) {
            if ($error->httpStatus() >= 500) {
                $this->jobs->releaseLeaseToQueued($jobId, $token);
                throw $error;
            }
            if ($error->problemCode() === 'exchange_lease_lost') {
                throw $error;
            }

            return $this->jobs->markFailed($jobId, $token, $error->problemCode(), $error->problemDetails());
        } catch (NodeNotFoundException|PermissionDeniedException|ProfileRestrictionException $denied) {
            $reason = $denied instanceof ProfileRestrictionException ? 'profile_restricted' : 'permission_denied';

            return $this->jobs->markFailed($jobId, $token, 'permission_denied', ['reason' => $reason]);
        } catch (Throwable $unexpected) {
            $this->jobs->releaseLeaseToQueued($jobId, $token);
            throw $unexpected;
        }
    }

    public function visibleJob(ExchangeJobData $job, ?DriveContext $viewer): ExchangeJobData
    {
        $report = $job->diagnosticsReport;
        if ($job->kind !== ExchangeJobKind::Export || $report === null
            || array_intersect_key($report, array_flip(['semantic', 'diff_summary', 'revisions', 'insertions', 'deletions'])) === []
            || $this->canReadExportSnapshot($job, $viewer)) {
            return $job;
        }

        // Cached summaries include revision text in both change entries and rendered paragraphs.
        unset($report['semantic'], $report['diff_summary'], $report['revisions'], $report['insertions'], $report['deletions']);

        return $job->withDiagnosticsReport($report);
    }

    public function canReadExportSnapshot(ExchangeJobData $job, ?DriveContext $viewer): bool
    {
        if ($viewer === null || $job->sourceBlobId === null || $job->sourceBlobId === '') {
            return false;
        }

        try {
            $targets = $this->jobs->exportTargets($job);
            if ($targets === null) {
                $raw = $this->readBlobBounded($job->sourceBlobId, $this->options->maxExportBytes);
                $snapshot = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
                $targets = $this->reviewState->exportTargets(is_array($snapshot) ? ($snapshot['revisions'] ?? null) : null);
                if ($targets === null) {
                    return false;
                }
                $this->jobs->backfillExportTargets($job, $targets);
            }

            return $this->reviewState->canExportSuggestions($viewer, $job->documentId, $targets);
        } catch (JsonException|ExchangeException|BlobUnavailableException|PermissionDeniedException|NodeNotFoundException|ProfileRestrictionException) {
            return false;
        }
    }

    private function processImport(
        ExchangeJobData $job,
        string $token,
        BlobScope $blobScope,
        string $nodeId,
        int $headGeneration,
        int $headPosition,
    ): ExchangeJobData {
        $sourceBlobId = $job->sourceBlobId;
        if ($sourceBlobId === null || $sourceBlobId === '') {
            throw ExchangeException::sourceUnavailable('missing_source_blob_id');
        }

        $bytes = $this->readBlobBounded($sourceBlobId, $this->options->maxImportBytes);

        // Strict pre-parse ZIP/XML/external-rel inspection BEFORE invoking Node parser.
        $this->zipGuard->assertSafe($bytes);

        $marker = [
            'nodeId' => $nodeId,
            'documentId' => $job->documentId,
            'generation' => $job->sourceGeneration ?? $headGeneration,
            'position' => $job->sourcePosition ?? $headPosition,
        ];

        $started = hrtime(true);
        $result = $this->runtime->importDocx($bytes, $job->profileId, $marker);

        $report = $result->report;
        if ($this->legacyRegistry !== null && is_array($report['legacy_diagnostics'] ?? null)) {
            $report = $this->legacyRegistry->mergeDiagnostics(
                self::listOfStringMaps($report['legacy_diagnostics']),
                $report,
            );
        }
        $report['timings'] = self::timings($job, 'import_ms', $started);
        $report['blocked'] = $result->blocked || ($report['blocked'] ?? false) === true;
        $losses = [];
        $hasBlockingLoss = false;
        foreach (is_array($report['diagnostics'] ?? null) ? $report['diagnostics'] : [] as $diagnostic) {
            if (! is_array($diagnostic)) {
                continue;
            }
            $isBlocking = ($diagnostic['severity'] ?? null) === 'error'
                || ($diagnostic['action'] ?? null) === 'blocked'
                || ($diagnostic['approval_impact'] ?? null) === 'blocked';
            if ($isBlocking) {
                $report['blocked'] = true;
                $hasBlockingLoss = true;
            }
            $losses[] = [
                'code' => is_string($diagnostic['code'] ?? null) ? $diagnostic['code'] : 'DOCX_DIAGNOSTIC',
                'severity' => $isBlocking ? 'blocking' : (is_string($diagnostic['severity'] ?? null) ? $diagnostic['severity'] : 'warning'),
                'location' => is_string($diagnostic['location'] ?? null) ? $diagnostic['location'] : 'document',
                'action' => is_string($diagnostic['action'] ?? null) ? $diagnostic['action'] : ($isBlocking ? 'blocked' : 'degraded'),
            ];
        }
        if ($report['blocked'] && ! $hasBlockingLoss) {
            $losses[] = [
                'code' => 'DOCX_BLOCKED',
                'severity' => 'blocking',
                'location' => 'document',
                'action' => 'blocked',
            ];
        }
        $report['losses'] = $losses;
        $normalizedDoc = $this->normalizeTipTapForStore($result->document, $report);
        $sections = $result->sections;
        $discussions = $result->discussions;
        $revisions = $result->revisions;
        $this->reviewState->resolvePreviewBlockBindings($normalizedDoc, $discussions, $revisions);
        $report['source_head'] = [
            'generation' => $job->sourceGeneration ?? $headGeneration,
            'position' => $job->sourcePosition ?? $headPosition,
        ];
        if ($result->semantic !== null) {
            $report['semantic'] = $result->semantic;
        }

        $previewEnvelope = CanonicalJson::encode([
            'schema' => 'vaulter.docx.preview/v1',
            'job_id' => $job->id,
            'document_id' => $job->documentId,
            'profile' => $job->profileId,
            'source_generation' => $job->sourceGeneration ?? $headGeneration,
            'source_position' => $job->sourcePosition ?? $headPosition,
            'document' => $normalizedDoc,
            'sections' => $sections,
            'discussions' => $discussions,
            'revisions' => $revisions,
            'report' => $report,
        ]);

        if (strlen($previewEnvelope) > $this->options->maxPreviewBytes) {
            return $this->jobs->markFailed($job->id, $token, 'zip_limit_exceeded', ['reason' => 'preview_size_limit']);
        }

        // Commit output preview artifact to Media BEFORE acquiring finalize lock and pinning.
        // If worker dies before finalize transaction commits, Media GC cleans the unpinned orphan.
        $outputBlob = $this->commitBlobBytes($blobScope, $previewEnvelope);
        $this->invokeBeforeLinkHook($job->id, $outputBlob);

        return $this->jobs->finalizeOutput(
            $job->id,
            $token,
            ExchangeJobState::PreviewReady,
            $outputBlob->id,
            $report,
        );
    }

    private function processExport(
        ExchangeJobData $job,
        string $token,
        BlobScope $blobScope,
        DriveHandle $drive,
        string $nodeId,
        ?DriveContext $viewer,
    ): ExchangeJobData {
        $snapshotPayload = null;
        if ($job->sourceBlobId !== null && $job->sourceBlobId !== '') {
            $rawJson = $this->readBlobBounded($job->sourceBlobId, $this->options->maxExportBytes);
            try {
                $decoded = json_decode($rawJson, true, 512, JSON_THROW_ON_ERROR);
                if (is_array($decoded)) {
                    $snapshotPayload = $decoded;
                }
            } catch (JsonException $e) {
                throw ExchangeException::sourceUnavailable('corrupt_export_snapshot', $e);
            }
        }

        if ($snapshotPayload === null) {
            $snap = $this->documents->in($drive)->content($nodeId, $job->sourceRevisionId);
            $gen = $snap->revision !== null ? $snap->revision->epoch : $snap->epoch;
            $snapshotPayload = [
                'document' => $snap->content->toArray(),
                'source_marker' => [
                    'nodeId' => $nodeId,
                    'documentId' => $snap->documentId,
                    'revisionId' => $snap->revision?->id,
                    'generation' => $gen,
                    'position' => $snap->revision !== null ? $snap->revision->stateVersion : $snap->stateVersion,
                ],
                'sections' => $this->reviewState->loadSections($snap->documentId, $gen),
                'discussions' => $this->reviewState->loadDiscussions($drive, $nodeId, $snap->documentId, $gen),
                'revisions' => $job->sourceRevisionId === null
                    ? $this->reviewState->loadOpenSuggestions($snap->documentId, $gen)
                    : [],
                'options' => [],
            ];
        }

        $rawDoc = $snapshotPayload['document'] ?? null;
        if (! is_array($rawDoc)) {
            throw ExchangeException::sourceUnavailable('missing_document_payload');
        }

        $docMap = self::stringMap($rawDoc);
        $rawMarker = is_array($snapshotPayload['source_marker'] ?? null) ? self::stringMap($snapshotPayload['source_marker']) : null;
        $sections = self::listOfStringMaps($snapshotPayload['sections'] ?? null);
        $discussions = self::listOfStringMaps($snapshotPayload['discussions'] ?? null);
        $revisions = array_values(array_filter(
            self::listOfStringMaps($snapshotPayload['revisions'] ?? null),
            fn (array $revision): bool => $this->reviewState->canExportSuggestion($viewer, $job->documentId, $revision),
        ));
        $rawOptions = is_array($snapshotPayload['options'] ?? null) ? self::stringMap($snapshotPayload['options']) : [];
        // Older queued snapshots may contain client overrides copied into the review data.
        ExportJobOptions::assertAllowed($rawOptions);

        $started = hrtime(true);
        $result = $this->runtime->exportDocx(
            document: $docMap,
            profileId: $job->profileId,
            sourceMarker: $rawMarker,
            discussions: $discussions,
            options: $rawOptions,
            sections: $sections,
            revisions: $revisions,
        );

        $report = $result->report;
        $report['timings'] = self::timings($job, 'render_ms', $started);
        if ($sections === [] && $discussions === [] && $revisions === []) {
            $this->recordLoss(
                $report,
                'body_only_export',
                'document',
                'Only the stored document body is available for export. Section layout, headers, footers, and document discussions are omitted.',
                action: 'projected',
            );
        }
        if ($result->semantic !== null) {
            $report['semantic'] = $result->semantic;
        }
        if ($result->blocked || $result->docxBytes === null) {
            return $this->jobs->markFailed($job->id, $token, ExchangeException::profileBlocked()->problemCode(), $report);
        }

        $artifactBytes = $result->docxBytes;
        $artifactSha256 = $result->docxSha256 ?? hash('sha256', $result->docxBytes);
        if ($job->format === ExchangeFormat::Pdf) {
            $renderer = PdfRenderer::resolve($this->container, $this->options)
                ?? throw ExchangeException::formatDisabled(ExchangeFormat::Pdf->value);
            $pdfStarted = hrtime(true);
            $pdf = $renderer->convert($artifactBytes, $artifactSha256, $rawOptions);
            $timings = is_array($report['timings'] ?? null) ? $report['timings'] : [];
            $timings['pdf_ms'] = (hrtime(true) - $pdfStarted) / 1e6;
            $report['timings'] = $timings;
            $report['pdf'] = [
                'converter_version' => $renderer->converterVersion,
                'template_version' => $renderer->templateVersion,
                'docx_sha256' => $artifactSha256,
            ] + $pdf->diagnostics;
            $currentRenderer = PdfRenderer::resolve($this->container, $this->options);
            if ($currentRenderer === null
                || $currentRenderer->converterVersion !== $renderer->converterVersion
                || $currentRenderer->templateVersion !== $renderer->templateVersion) {
                throw ExchangeException::profileBlocked('renderer_qualification_changed');
            }
            $artifactBytes = $pdf->bytes;
            $artifactSha256 = $pdf->sha256;
        }

        // Commit immutable output artifact to Media BEFORE pinning & updating v_document_exchange_jobs.
        // Worker death here leaves an unpinned orphan cleaned by Media GC.
        $outputBlob = $this->commitBlobBytes($blobScope, $artifactBytes);
        $this->invokeBeforeLinkHook($job->id, $outputBlob);

        $report['output_sha256'] = $artifactSha256;
        $report['output_bytes'] = strlen($artifactBytes);

        return $this->jobs->finalizeOutput(
            $job->id,
            $token,
            ExchangeJobState::Completed,
            $outputBlob->id,
            $report,
        );
    }

    /**
     * Normalize imported TipTap JSON against active host `TipTapSchema::richText()`,
     * scrub unsafe link/image URLs, assign unique `blockId` values, and verify strict validity.
     *
     * @param  array<string, mixed>  $rawDoc
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    private function normalizeTipTapForStore(array $rawDoc, array &$report): array
    {
        $schema = TipTapSchema::richText();
        [$decayed, $lossless] = TipTapContent::decayReporting($rawDoc, $schema);
        if (! $lossless) {
            $droppedPaths = self::collectDroppedPaths($rawDoc, $decayed->toArray());
            $location = $droppedPaths === [] ? 'document' : implode(', ', array_slice($droppedPaths, 0, 10));
            $this->recordLoss(
                $report,
                'host_schema_loss',
                'document',
                'The document schema discarded unsupported nodes, marks, or attributes at: '.$location.'.',
                action: 'dropped',
                location: $location,
            );
        }
        $sanitized = $decayed->withSanitizedUrls()->toArray();
        $withBlockIds = BlockIdentity::assignMissing($sanitized);
        $validated = TipTapContent::fromArray($withBlockIds, $schema);

        return $validated->toArray();
    }

    /**
     * Collect compact JSON paths of nodes, marks, or attributes dropped during schema decay.
     *
     * @return list<string>
     */
    private static function collectDroppedPaths(mixed $before, mixed $after, string $path = '$', int $limit = 10): array
    {
        if ($before === $after) {
            return [];
        }
        if (! is_array($before) || ! is_array($after)) {
            return [$path];
        }

        $dropped = [];
        foreach ($before as $key => $value) {
            $childPath = is_int($key) ? $path.'['.$key.']' : $path.'.'.$key;
            if (! array_key_exists($key, $after)) {
                $dropped[] = $childPath;
                if (count($dropped) >= $limit) {
                    return $dropped;
                }

                continue;
            }
            $nested = self::collectDroppedPaths($value, $after[$key], $childPath, $limit - count($dropped));
            foreach ($nested as $entry) {
                $dropped[] = $entry;
                if (count($dropped) >= $limit) {
                    return $dropped;
                }
            }
        }

        return $dropped;
    }

    /** @param array<string, mixed> $report */
    private function recordLoss(array &$report, string $code, string $feature, string $message, string $action, string $location = 'document'): void
    {
        $severity = $action === 'blocked' ? 'error' : 'warning';
        $diagnostics = is_array($report['diagnostics'] ?? null) ? $report['diagnostics'] : [];
        $diagnostics[] = [
            'code' => $code,
            'severity' => $severity,
            'feature' => $feature,
            'location' => $location,
            'action' => $action,
            'category' => $code === 'body_only_export' ? 'layout' : 'unsupported',
            'approval_impact' => $severity === 'error' ? 'blocked' : 'review',
            'example' => $code === 'body_only_export' ? 'w:sectPr' : 'TipTap rich-text schema',
            'message' => $message,
        ];
        $report['diagnostics'] = $diagnostics;
        $summary = is_array($report['summary'] ?? null) ? $report['summary'] : [];
        $summary[$severity] = (is_int($summary[$severity] ?? null) ? $summary[$severity] : 0) + 1;
        $report['summary'] = $summary;
        if ($action === 'blocked') {
            $report['blocked'] = true;
            $reasons = is_array($report['blocking_reasons'] ?? null) ? $report['blocking_reasons'] : [];
            $reasons[] = $code.' (document): '.$message;
            $report['blocking_reasons'] = $reasons;
        }
    }

    /** @return array<string, float> */
    private static function timings(ExchangeJobData $job, string $phase, int|float $started): array
    {
        // The claim updates updated_at. On retry the age also includes prior attempts.
        $age = (float) $job->updatedAt->format('U.u') - (float) $job->createdAt->format('U.u');

        return [
            'age_at_claim_ms' => max(0.0, $age * 1000),
            $phase => (hrtime(true) - $started) / 1e6,
        ];
    }

    private function readBlobBounded(string $blobId, int $maxBytes): string
    {
        $stream = $this->blobs->read($blobId);
        if (! is_resource($stream)) {
            throw ExchangeException::sourceUnavailable('blob_not_readable');
        }

        try {
            $buf = '';
            while (! feof($stream)) {
                $chunk = fread($stream, 65_536);
                if ($chunk === false) {
                    throw ExchangeException::sourceUnavailable('blob_read_failed');
                }
                if ($chunk === '') {
                    continue;
                }
                $buf .= $chunk;
                if (strlen($buf) > $maxBytes) {
                    throw ExchangeException::zipLimitExceeded('blob_size_limit');
                }
            }

            return $buf;
        } finally {
            fclose($stream);
        }
    }

    private function commitBlobBytes(BlobScope $scope, string $bytes): BlobSnapshot
    {
        return ExchangeBlobWriter::commitBytes($this->blobs, $scope, $bytes, 'exchange.processor.commit_blob');
    }

    private function invokeBeforeLinkHook(string $jobId, BlobSnapshot $blob): void
    {
        if ($this->container->bound(BeforeArtifactLinkHook::class)) {
            $this->container->make(BeforeArtifactLinkHook::class)->beforeLinkArtifact($jobId, $blob);
        }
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

    /** @return list<array<string, mixed>> */
    private static function listOfStringMaps(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $item) {
            if (is_array($item)) {
                $out[] = self::stringMap($item);
            }
        }

        return $out;
    }
}

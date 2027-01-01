<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Operations;

use Closure;
use DateTimeImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Carbon;
use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use RuntimeException;
use Throwable;
use Vaulter\Data\Page;
use Vaulter\Documents\Data\Snapshots\DocumentRevisionSnapshot;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\Contracts\DriveExtension;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\Drive\Data\Snapshots\NodeSnapshot;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Enums\DriveStatus;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Exceptions\DriveArchivedException;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Contracts\BatchEmbeddedSourceAccessPolicy;
use Vaulter\EditorPro\Contracts\ContentProtectionPolicy;
use Vaulter\EditorPro\Contracts\EmbeddedSourceAccessPolicy;
use Vaulter\EditorPro\Contracts\EmbeddedSourceResolver;
use Vaulter\EditorPro\Contracts\ReleaseArtifactRenderer;
use Vaulter\EditorPro\Contracts\ReleaseArtifactRenderRequest;
use Vaulter\EditorPro\Contracts\ResolvedEmbeddedSource;
use Vaulter\EditorPro\Exchange\Configuration\ExchangeOptions;
use Vaulter\EditorPro\Exchange\Contracts\DocxExchangeRuntime;
use Vaulter\EditorPro\Exchange\Data\CreateReleaseInput;
use Vaulter\EditorPro\Exchange\Data\DocumentReleaseData;
use Vaulter\EditorPro\Exchange\Data\ExchangeDownloadData;
use Vaulter\EditorPro\Exchange\Events\ReleaseSourceDenied;
use Vaulter\EditorPro\Exchange\Exceptions\ExchangeException;
use Vaulter\EditorPro\Exchange\Http\Support\ExchangeDriveHandle;
use Vaulter\EditorPro\Exchange\Idempotency\DocumentReleaseReceiptCodec;
use Vaulter\EditorPro\Exchange\Idempotency\ExchangeJobReplayAuthorizer;
use Vaulter\EditorPro\Exchange\Policies\ApprovedRelease;
use Vaulter\EditorPro\Exchange\Repositories\ApprovedLayoutRepository;
use Vaulter\EditorPro\Exchange\Repositories\DocumentReleaseRepository;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeLookup;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeReleaseRevisionProtection;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeReviewStateStore;
use Vaulter\EditorPro\Exchange\Runtime\CanonicalJson;
use Vaulter\EditorPro\Exchange\Runtime\NodeDocxExchangeRuntime;
use Vaulter\EditorPro\Exchange\Runtime\PdfRenderer;
use Vaulter\EditorPro\Exchange\Runtime\ReleaseArtifactRendererRegistry;
use Vaulter\Idempotency\IdempotentWrite;
use Vaulter\Media\Contracts\Cas\BlobStore;
use Vaulter\Media\ValueObjects\Cas\BlobScope;
use Vaulter\Modules\ModuleId;
use Vaulter\Operations\OperationContext;
use Vaulter\Operations\OperationRunner;
use Vaulter\Operations\OperationSpec;
use Vaulter\Support\Identity;

/**
 * Verifiable immutable release artifacts (`v_document_releases`) with frozen embedded sources,
 * independent Media pinning, and multi-user live ACL enforcement on every source dependency.
 */
#[Api(since: '1.0')]
final readonly class ReleaseOperations implements DriveExtension
{
    #[Internal]
    public function __construct(
        private DriveContext $context,
        private Vaulter $vaulter,
        private DocumentsManager $documents,
        private OperationRunner $runner,
        private BlobStore $blobs,
        private DocxExchangeRuntime $runtime,
        private DocumentReleaseRepository $releases,
        private ExchangeLookup $lookup,
        private ExchangeReviewStateStore $reviewState,
        private ExchangeOptions $options,
        private EmbeddedSourceResolver $sourceResolver,
        private EmbeddedSourceAccessPolicy $sourceAccess,
        private Container $container,
        private ?ReleaseArtifactRendererRegistry $artifactRenderers = null,
    ) {}

    /** @return list<string> Formats the host can currently produce. Delivery still checks each release. */
    public function availableFormats(?string $documentType = null): array
    {
        $formats = [];
        if ($documentType === null || $documentType === 'vaulter/rich-text') {
            foreach ($this->options->formats as $format) {
                if ($format === 'docx' || ($format === 'pdf' && PdfRenderer::resolve($this->container, $this->options) !== null)) {
                    $formats[] = $format;
                }
            }
        }
        foreach ($this->artifactRenderers()->formats($documentType) as $format) {
            if (! in_array($format, $formats, true)) {
                $formats[] = $format;
            }
        }

        return $formats;
    }

    /** @return list<DocumentReleaseData> */
    public function list(
        NodeSnapshot|string|int $document,
        bool $includeRevoked = true,
        bool $includeExpired = true,
    ): array {
        $documentId = $this->viewableDocumentId($document);

        return $this->visibleReleases($this->releases->listForDocument($documentId, $includeRevoked, $includeExpired));
    }

    /** @return Page<DocumentReleaseData> */
    public function page(
        NodeSnapshot|string|int $document,
        ListOptions $options,
        bool $includeRevoked = true,
        bool $includeExpired = true,
    ): Page {
        $documentId = $this->viewableDocumentId($document);
        $items = [];
        // Only a visible release may supply a public cursor, even when a whole batch is hidden.
        while (true) {
            $batch = $this->releases->pageCandidates($documentId, $options, $includeRevoked, $includeExpired);
            foreach ($this->visibleReleases($batch) as $release) {
                if (count($items) === $options->perPage) {
                    return new Page($items, array_last($items)?->id);
                }
                $items[] = $release;
            }
            if (count($batch) <= $options->perPage) {
                return new Page($items, null);
            }
            $options = $options->cursor($batch[$options->perPage]->id);
        }
    }

    private function viewableDocumentId(NodeSnapshot|string|int $document): int|string
    {
        $drive = $this->drive();
        $nodeSnap = $drive->nodes()->find($document);
        $abilities = $drive->nodes()->abilities($nodeSnap)->flags;
        if (($abilities[Ability::View->value] ?? false) !== true) {
            throw PermissionDeniedException::forAbility(Ability::View->value);
        }

        return $this->lookup->documentForNode($nodeSnap->id)['id'];
    }

    /**
     * @param  list<DocumentReleaseData>  $releases
     * @return list<DocumentReleaseData>
     */
    private function visibleReleases(array $releases): array
    {
        $matching = array_values(array_filter($releases, $this->matchesRecipient(...)));

        return $this->filterReadableReleases($matching);
    }

    public function find(NodeSnapshot|string|int $document, string $releaseId): DocumentReleaseData
    {
        $release = $this->releases->findForDocument($this->viewableDocumentId($document), $releaseId)
            ?? throw ExchangeException::releaseNotFound($releaseId);
        if (! $this->matchesRecipient($release)) {
            throw ExchangeException::releaseNotFound($releaseId);
        }
        $this->assertSources($release, 'metadata');

        return $release;
    }

    public function create(
        NodeSnapshot|string|int $document,
        DocumentRevisionSnapshot|string|int|null $revision = null,
        CreateReleaseInput $input = new CreateReleaseInput,
    ): DocumentReleaseData {
        if ($input->recipientSubject !== null && ($input->expiresAt === null || strlen($input->recipientSubject) > 255
            || preg_match('/^[^:\x00-\x20]+:[^\x00-\x1f]+$/uD', $input->recipientSubject) !== 1)) {
            throw ExchangeException::invalidCommand('A named delivery requires the full actor subject and expiry.', 'invalid_recipient');
        }

        $profileId = $input->profileId !== null && trim($input->profileId) !== ''
            ? trim($input->profileId)
            : $this->options->defaultProfile;
        if (! in_array($profileId, $this->options->profiles, true)) {
            throw ExchangeException::invalidCommand('Unsupported DOCX profile "'.$profileId.'".', 'invalid_profile');
        }

        $formatName = $input->formatName();
        if (preg_match('/^[a-z0-9][a-z0-9._-]{0,31}$/D', $formatName) !== 1) {
            throw ExchangeException::invalidCommand('Unsupported release format "'.$formatName.'".', 'invalid_format');
        }

        $nodeId = self::nodeIdOf($document);
        $revisionArg = self::revisionIdOf($revision);
        if (array_key_exists('resolved_sources', $input->options) || array_key_exists('resolvedSources', $input->options)) {
            throw ExchangeException::invalidCommand('Only the server can resolve source values.', 'reserved_source_options');
        }
        if (($input->approvalId !== null || $input->recipientSubject !== null) && ($revisionArg === null || $input->options !== [])) {
            throw ExchangeException::invalidCommand('An approved or named release requires an explicit revision and its original projection.', 'approval_projection');
        }

        $idempotency = new IdempotentWrite(
            codec: new DocumentReleaseReceiptCodec($nodeId),
            authorizer: new ExchangeJobReplayAuthorizer($this->context, $this->vaulter, $nodeId, Ability::Download),
            fingerprint: [
                'node' => $nodeId,
                'revision' => $revisionArg,
                'format' => $formatName,
                'profile_id' => $profileId,
                'title' => $input->title,
                'approval_id' => $input->approvalId,
                ...($input->recipientSubject === null ? [] : ['recipient_subject' => $input->recipientSubject]),
                'expires_at' => $input->expiresAt?->format(DateTimeImmutable::ATOM),
                'options' => $input->options,
            ],
        );

        $spec = new OperationSpec('exchange.releases.create', new ModuleId('exchange'));
        $context = $this->context->operation;
        if ($context->idempotencyKey !== null) {
            $replay = $this->replayRelease($spec, $idempotency);
            if ($replay !== null) {
                $this->assertSources($replay, 'create');

                return $replay;
            }
            // Only publication may complete the caller's receipt.
            $context = OperationContext::for($context->actor, $context->scope, $context->tenant, $context->correlationId, $context->causationId);
        }

        // Freeze all inputs, including review metadata that can change with the draft.
        $fixedProjection = $input->approvalId !== null || $input->recipientSubject !== null;
        $pdfRenderer = $formatName === 'pdf' ? PdfRenderer::resolve($this->container, $this->options) : null;
        $prepared = $this->runner->write(
            $spec,
            $context,
            function () use ($document, $revisionArg, $input, $formatName, $fixedProjection, $pdfRenderer): array {
                $renderers = $this->artifactRenderers();
                $builtinRichTextEnabled = in_array($formatName, $this->options->formats, true)
                    && ($formatName === 'docx' || ($formatName === 'pdf' && $pdfRenderer !== null));
                if (! $builtinRichTextEnabled && ! $renderers->hasFormat($formatName)) {
                    throw ExchangeException::formatDisabled($formatName);
                }
                [$drive, $nodeSnap] = $this->authorizeCreation($document, $revisionArg === null, $input);
                $docMeta = $this->lookup->documentForNode($nodeSnap->id);
                if ($renderers->resolve($docMeta['type'], $formatName) === null) {
                    if ($docMeta['type'] !== 'vaulter/rich-text') {
                        throw ExchangeException::unsupportedDocument('unsupported_document_type');
                    }
                    if (! $builtinRichTextEnabled) {
                        throw ExchangeException::formatDisabled($formatName);
                    }
                }

                $docs = $this->documents->in($drive);

                $targetSnap = $docs->content($nodeSnap, $revisionArg);
                // Working content also carries the last checkpoint, which may lag behind the draft.
                $revisionMeta = $revisionArg === null ? null : $targetSnap->revision;
                if ($revisionArg !== null && $revisionMeta === null) {
                    throw ExchangeException::sourceUnavailable('revision_not_found');
                }
                $customRenderer = $renderers->resolve($targetSnap->type, $formatName);
                if ($customRenderer === null) {
                    if ($targetSnap->type !== 'vaulter/rich-text') {
                        throw ExchangeException::unsupportedDocument('unsupported_document_type');
                    }
                    if (! $builtinRichTextEnabled) {
                        throw ExchangeException::formatDisabled($formatName);
                    }
                }

                $docArray = $targetSnap->content->toArray();
                try {
                    $resolvedSources = $this->sourceResolver->resolveForDocument($this->context, $docArray, $nodeSnap->id);
                } catch (ExchangeException $failure) {
                    if ($failure->problemCode() === 'exchange_source_access_denied') {
                        $this->container->make(Dispatcher::class)->dispatch(new ReleaseSourceDenied(null, 'create'));
                    }

                    throw $failure;
                }
                $approval = new ApprovedRelease($this->container);
                $layoutSnapshot = null;
                if ($input->approvalId !== null && $revisionMeta !== null) {
                    $approval->hold($input->approvalId, $revisionMeta, $resolvedSources, lock: false);
                    if ($this->container->bound(ApprovedLayoutRepository::class)) {
                        $layoutRepo = $this->container->make(ApprovedLayoutRepository::class);
                        $layoutSnapshot = $layoutRepo->find($docMeta['tenant_id'], $docMeta['id'], $revisionMeta->id, $input->approvalId);
                    }
                }
                $this->assertCreationSources($resolvedSources);
                $epoch = $revisionMeta->epoch ?? $targetSnap->epoch;
                $sections = $customRenderer !== null || $fixedProjection ? [] : (isset($input->options['sections'])
                    ? self::listOfStringMaps($input->options['sections'])
                    : $this->reviewState->loadSections($docMeta['id'], $epoch));
                $discussions = $customRenderer !== null || $fixedProjection ? [] : (isset($input->options['discussions'])
                    ? self::listOfStringMaps($input->options['discussions'])
                    : $this->reviewState->loadDiscussions($drive, $nodeSnap->id, $docMeta['id'], $epoch));

                $driveSnap = $drive->snapshot();

                return [
                    'scope' => BlobScope::forUpload('tenant', $driveSnap->tenantId, $driveSnap->id),
                    'node' => $nodeSnap,
                    'document' => $docMeta,
                    'target' => $targetSnap,
                    'revision' => $revisionMeta,
                    'content' => $docArray,
                    'sources' => $resolvedSources,
                    'layout' => $layoutSnapshot,
                    'renderer' => $customRenderer,
                    'sections' => $sections,
                    'discussions' => $discussions,
                ];
            },
        );

        // External effects must never run inside a retryable transaction.
        if ($this->lookup->connection()->transactionLevel() !== 0) {
            throw ExchangeException::runtimeFailed('release_transaction_active');
        }

        $nodeSnap = $prepared['node'];
        $docMeta = $prepared['document'];
        $targetSnap = $prepared['target'];
        $revisionMeta = $prepared['revision'];
        $resolvedSources = $prepared['sources'];
        $layoutSnapshot = $prepared['layout'];
        $sourceReplacements = [];
        foreach ($resolvedSources as $src) {
            if ($src->sourceKey === '' || isset($sourceReplacements[$src->sourceKey])) {
                throw ExchangeException::sourceUnavailable('ambiguous_source_reference');
            }
            $sourceReplacements[$src->sourceKey] = [
                'displayText' => $src->displayText,
                'sourceNodeId' => $src->sourceNodeId,
                'sourceRevisionId' => $src->sourceRevisionId,
                'valueSha256' => $src->valueSha256,
            ];
        }

        $sourceMarker = [
            'nodeId' => $nodeSnap->id,
            'documentId' => $targetSnap->documentId,
            'revisionId' => $revisionMeta?->id,
            'generation' => $revisionMeta->epoch ?? $targetSnap->epoch,
            'position' => $revisionMeta->stateVersion ?? $targetSnap->stateVersion,
            'schemaVersion' => $targetSnap->schemaVersion,
            'contentHash' => $targetSnap->content->contentHash(),
            'projection' => is_string($input->options['projection'] ?? null) ? $input->options['projection'] : 'original',
        ];

        // Current discussions and section metadata can belong to a newer draft.
        $runtimeOptions = $input->options;
        if ($fixedProjection) {
            $runtimeOptions['projection'] = 'original';
        }
        if ($sourceReplacements !== []) {
            $runtimeOptions['resolved_sources'] = $sourceReplacements;
        }
        if ($input->title !== null && ! isset($runtimeOptions['title'])) {
            $runtimeOptions['title'] = $input->title;
        }

        $request = new ReleaseArtifactRenderRequest(
            documentType: $targetSnap->type,
            format: $formatName,
            profileId: $profileId,
            content: $prepared['content'],
            sourceMarker: $sourceMarker,
            resolvedSources: $resolvedSources,
            options: $runtimeOptions,
            title: $input->title,
        );
        $usedBuiltinPdfRenderer = $prepared['renderer'] === null && $pdfRenderer !== null;
        [$artifactBytes, $artifactSha256, $converterVersion, $templateVersion, $docxSha256] = $this->renderArtifact(
            $request, $prepared['renderer'], $pdfRenderer, $prepared['sections'], $prepared['discussions'],
        );

        $manifestPayload = [
            'approval_id' => $input->approvalId,
            'recipient_subject' => $input->recipientSubject,
            'converter_version' => $converterVersion,
            'template_version' => $templateVersion,
            'docx_sha256' => $docxSha256,
            'document_id' => $targetSnap->documentId,
            'content_hash' => $targetSnap->content->contentHash(),
            'format' => $formatName,
            'profile_id' => $profileId,
            ...($targetSnap->type === 'vaulter/rich-text' ? [] : ['document_type' => $targetSnap->type]),
            'sources' => array_map(
                static fn (ResolvedEmbeddedSource $s): array => [
                    'kind' => $s->sourceKind,
                    'node' => $s->sourceNodeId,
                    'revision' => $s->sourceRevisionId,
                    'sha256' => $s->valueSha256,
                    'source_key' => $s->sourceKey,
                    'selector' => $s->sourceSelector,
                    'resolved' => $s->resolvedPayload,
                    'display' => $s->displayText,
                ],
                $resolvedSources,
            ),
        ];
        if ($layoutSnapshot !== null) {
            $manifestPayload['layout_manifest_version'] = 2;
            $manifestPayload['layout_digest'] = $layoutSnapshot['layout_digest'];
        }

        // A failed publication or a competing receipt leaves no pin. Media GC can
        // reclaim unowned bytes safely, including when CAS deduplicates the upload.
        $artifactBlob = ExchangeBlobWriter::commitBytes(
            $this->blobs,
            $prepared['scope'],
            $artifactBytes,
            'exchange.release.commit_blob',
        );

        $artifactSize = strlen($artifactBytes);
        $release = $this->writeRelease(
            $spec,
            $idempotency,
            function () use (
                $nodeSnap, $input, $docMeta, $targetSnap, $revisionMeta, $resolvedSources,
                $usedBuiltinPdfRenderer, $converterVersion, $templateVersion, $profileId, $artifactBlob,
                $artifactSha256, $artifactSize, $manifestPayload, $docxSha256,
            ): DocumentReleaseData {
                [$drive] = $this->authorizeCreation($nodeSnap->id, $revisionMeta === null, $input);
                if ($usedBuiltinPdfRenderer) {
                    $currentRenderer = PdfRenderer::resolve($this->container, $this->options);
                    if ($currentRenderer === null
                        || $currentRenderer->converterVersion !== $converterVersion
                        || $currentRenderer->templateVersion !== $templateVersion) {
                        throw ExchangeException::profileBlocked('renderer_qualification_changed');
                    }
                }
                $docs = $this->documents->in($drive);
                $docs->lockForRelatedWrite($nodeSnap->id);
                if ($revisionMeta !== null) {
                    $this->lockRevision($docMeta['id'], $revisionMeta->id, $targetSnap->type);
                }
                $current = $docs->content($nodeSnap->id, $revisionMeta?->id);
                if ($revisionMeta === null) {
                    if ($current->documentId !== $targetSnap->documentId || $current->type !== $targetSnap->type
                        || $current->epoch !== $targetSnap->epoch || $current->stateVersion !== $targetSnap->stateVersion
                        || $current->contentHash !== $targetSnap->contentHash
                        || $current->content->contentHash() !== $targetSnap->content->contentHash()) {
                        throw ExchangeException::stalePreview('release_head_changed');
                    }
                } elseif ($current->documentId !== $targetSnap->documentId || $current->type !== $targetSnap->type
                    || $current->revision?->id !== $revisionMeta->id || $current->revision->epoch !== $revisionMeta->epoch
                    || $current->revision->stateVersion !== $revisionMeta->stateVersion
                    || $current->revision->contentHash !== $revisionMeta->contentHash) {
                    throw ExchangeException::sourceUnavailable('revision_not_found');
                }
                $this->lockAndCheckSources($drive, $resolvedSources);
                $holdId = $input->approvalId === null || $revisionMeta === null ? null
                    : (new ApprovedRelease($this->container))->hold($input->approvalId, $revisionMeta, $resolvedSources, lock: true);

                // Only the winning publication may create a revision and prune history.
                $revisionMeta ??= $docs->snapshot($nodeSnap->id, $input->title ?? 'Release snapshot', keepForever: false);
                $manifestPayload['revision_id'] = $revisionMeta->id;

                return $this->releases->create(
                    tenantId: $docMeta['tenant_id'],
                    documentId: $docMeta['id'],
                    revisionId: $revisionMeta->id,
                    holdId: $holdId,
                    approvalId: $input->approvalId,
                    title: $input->title,
                    format: $input->format,
                    profileId: $profileId,
                    artifactBlobId: $artifactBlob->id,
                    artifactSha256: $artifactSha256,
                    artifactBytes: $artifactSize,
                    sourceGeneration: $revisionMeta->epoch,
                    sourcePosition: $revisionMeta->stateVersion,
                    sourceManifestSha256: CanonicalJson::sha256Hex($manifestPayload),
                    createdBySubject: ExchangeLookup::effectiveSubject($this->context),
                    expiresAt: $input->expiresAt,
                    sources: $resolvedSources,
                    recipientSubject: $input->recipientSubject,
                    converterVersion: $converterVersion,
                    templateVersion: $templateVersion,
                    docxSha256: $docxSha256,
                );
            },
        );

        // A receipt can contain frozen values. The stored document grant alone is insufficient on replay.
        $this->assertSources($release, 'create');

        return $release;
    }

    /**
     * @param  list<array<string, mixed>>  $sections
     * @param  list<array<string, mixed>>  $discussions
     * @return array{string, string, ?string, ?string, ?string}
     */
    private function renderArtifact(
        ReleaseArtifactRenderRequest $request,
        ?ReleaseArtifactRenderer $customRenderer,
        ?PdfRenderer $pdfRenderer,
        array $sections,
        array $discussions,
    ): array {
        if ($customRenderer !== null) {
            $rendered = $customRenderer->render($request);
            if (strlen($rendered->bytes) > $this->options->maxExportBytes) {
                throw ExchangeException::zipLimitExceeded('export_size_limit');
            }
            $artifactBytes = $rendered->bytes;
            $artifactSha256 = hash('sha256', $artifactBytes);
            if (! hash_equals($artifactSha256, $rendered->sha256)) {
                throw ExchangeException::sourceUnavailable('artifact_digest_mismatch');
            }
            $converterVersion = $rendered->converterVersion;
            $templateVersion = $rendered->templateVersion;
            $docxSha256 = $rendered->sourceArtifactSha256;
        } else {
            $exportResult = $this->runtime->exportDocx(
                document: $request->content,
                profileId: $request->profileId,
                sourceMarker: $request->sourceMarker,
                discussions: $discussions,
                options: $request->options,
                sections: $sections,
            );

            if ($exportResult->blocked || $exportResult->docxBytes === null) {
                throw ExchangeException::profileBlocked('release_export_blocked');
            }

            $this->assertRenderedWorkbooks($request->resolvedSources, $exportResult->report);
            $artifactBytes = $exportResult->docxBytes;
            $artifactSha256 = hash('sha256', $artifactBytes);
            if ($exportResult->docxSha256 !== null && ! hash_equals($artifactSha256, $exportResult->docxSha256)) {
                throw ExchangeException::sourceUnavailable('artifact_digest_mismatch');
            }
            $docxSha256 = $artifactSha256;
            $converterVersion = $pdfRenderer?->converterVersion;
            $templateVersion = $pdfRenderer?->templateVersion;
            if ($pdfRenderer !== null) {
                $pdf = $pdfRenderer->convert($artifactBytes, $artifactSha256, $request->options);
                $artifactBytes = $pdf->bytes;
                $artifactSha256 = $pdf->sha256;
            } elseif ($this->runtime instanceof NodeDocxExchangeRuntime && is_file($this->options->cliPath)) {
                $digest = hash_file('sha256', $this->options->cliPath);
                if ($digest !== false) {
                    $converterVersion = 'docx-cli:'.$digest;
                    $templateVersion = 'builtin:'.$request->profileId;
                }
            }
        }

        return [$artifactBytes, $artifactSha256, $converterVersion, $templateVersion, $docxSha256];
    }

    /** @param Closure(): DocumentReleaseData $publish */
    private function writeRelease(OperationSpec $spec, IdempotentWrite $idempotency, Closure $publish): DocumentReleaseData
    {
        return $this->runner->write($spec, $this->context->operation, $publish, $idempotency);
    }

    private function replayRelease(OperationSpec $spec, IdempotentWrite $idempotency): ?DocumentReleaseData
    {
        // The runner has no read-only replay API. Roll back a fresh claim before
        // rendering, preserving its normal fingerprint and ACL checks.
        $miss = new RuntimeException;
        try {
            return $this->writeRelease($spec, $idempotency, static fn (): never => throw $miss);
        } catch (RuntimeException $error) {
            if ($error !== $miss) {
                throw $error;
            }

            return null;
        }
    }

    /** @return array{DriveHandle, NodeSnapshot} */
    private function authorizeCreation(NodeSnapshot|string|int $document, bool $snapshot, CreateReleaseInput $input): array
    {
        if ($input->expiresAt !== null && $input->expiresAt->getTimestamp() <= Carbon::now()->getTimestamp()) {
            throw ExchangeException::invalidCommand('expires_at must be in the future.', 'invalid_expires_at');
        }
        $drive = $this->activeDrive();
        $nodeSnap = $drive->nodes()->find($document);
        if ($nodeSnap->trashedAt !== null) {
            throw ExchangeException::sourceUnavailable('document_trashed');
        }

        $abilities = $drive->nodes()->abilities($nodeSnap)->flags;
        if (($abilities[Ability::Download->value] ?? false) !== true) {
            throw PermissionDeniedException::forAbility(Ability::Download->value);
        }
        if (($snapshot || $input->recipientSubject !== null) && ($abilities[Ability::Edit->value] ?? false) !== true) {
            throw PermissionDeniedException::forAbility(Ability::Edit->value);
        }
        $this->assertExportAllowed($nodeSnap->id, $input->formatName());

        return [$drive, $nodeSnap];
    }

    /** @param list<ResolvedEmbeddedSource> $sources */
    private function assertCreationSources(array $sources): void
    {
        foreach ($sources as $src) {
            if (! $this->sourceAccess->allowsSource(
                $this->context,
                $src->sourceKind,
                $src->sourceNodeId,
                $src->sourceRevisionId,
                $src->sourceSelector,
            )) {
                $this->container->make(Dispatcher::class)->dispatch(new ReleaseSourceDenied(null, 'create'));
                throw ExchangeException::sourceAccessDenied($src->sourceNodeId, 'embedded_source_access_denied');
            }
        }
    }

    public function download(NodeSnapshot|string|int $document, string $releaseId): ExchangeDownloadData
    {
        $nodeId = self::nodeIdOf($document);
        [$release, $documentName, $documentType] = $this->authorizeDownload($nodeId, $releaseId);
        $stream = $this->blobs->read($release->artifactBlobId);
        if (! is_resource($stream)) {
            throw ExchangeException::sourceUnavailable('release_blob_missing');
        }

        // A remote store may take long enough for a grant, the release or its deadline to change.
        try {
            [$current] = $this->authorizeDownload($nodeId, $releaseId);
            if ($current->artifactBlobId !== $release->artifactBlobId || $current->artifactSha256 !== $release->artifactSha256) {
                throw ExchangeException::sourceUnavailable('release_changed');
            }
        } catch (Throwable $error) {
            fclose($stream);

            throw $error;
        }

        $baseName = pathinfo($release->title ?? $documentName, PATHINFO_FILENAME);
        $cleaned = preg_replace('/[^A-Za-z0-9._-]+/', '-', $baseName);
        $safeBase = is_string($cleaned) && $cleaned !== '' ? $cleaned : 'release';
        $formatName = $release->formatName();
        $renderers = $this->artifactRenderers();
        $mimeType = $renderers->mimeTypeForFormat($formatName, $documentType);
        $extension = $renderers->extensionForFormat($formatName, $documentType);

        return new ExchangeDownloadData(
            stream: $stream,
            filename: $safeBase.'.'.$extension,
            mimeType: $mimeType,
            sha256: $release->artifactSha256,
        );
    }

    /** @return array{DocumentReleaseData, string, string} */
    private function authorizeDownload(string $document, string $releaseId): array
    {
        $drive = $this->drive();
        $nodeSnap = $drive->nodes()->find($document);
        if ($nodeSnap->trashedAt !== null) {
            throw ExchangeException::sourceUnavailable('document_trashed');
        }
        $abilities = $drive->nodes()->abilities($nodeSnap)->flags;
        if (($abilities[Ability::View->value] ?? false) !== true || ($abilities[Ability::Download->value] ?? false) !== true) {
            throw PermissionDeniedException::forAbility(Ability::Download->value);
        }

        $docMeta = $this->lookup->documentForNode($nodeSnap->id);
        $release = $this->releases->findForDocument($docMeta['id'], $releaseId)
            ?? throw ExchangeException::releaseNotFound($releaseId);

        if (! $this->matchesRecipient($release)) {
            throw ExchangeException::releaseNotFound($releaseId);
        }
        if ($release->revokedAt !== null) {
            throw ExchangeException::releaseRevoked($releaseId);
        }
        if ($release->expiresAt !== null && $release->expiresAt <= Carbon::now()->toImmutable()) {
            throw ExchangeException::releaseNotFound($releaseId);
        }

        $formatName = $release->formatName();
        if (! in_array($formatName, $this->options->formats, true)
            && ! $this->artifactRenderers()->has($docMeta['type'], $formatName)) {
            throw ExchangeException::formatDisabled($formatName);
        }
        $this->assertExportAllowed($nodeSnap->id, $formatName);

        $this->assertSources($release, 'download');

        return [$release, $nodeSnap->name, $docMeta['type']];
    }

    public function revoke(
        NodeSnapshot|string|int $document,
        string $releaseId,
        ?string $reason = null,
    ): DocumentReleaseData {
        $nodeId = self::nodeIdOf($document);
        $idempotency = new IdempotentWrite(
            codec: new DocumentReleaseReceiptCodec($nodeId),
            authorizer: new ExchangeJobReplayAuthorizer($this->context, $this->vaulter, $nodeId, Ability::Edit),
            fingerprint: [
                'node' => $nodeId,
                'release_id' => $releaseId,
                'reason' => $reason,
            ],
        );

        /** @var DocumentReleaseData $revoked */
        $revoked = $this->runner->write(
            new OperationSpec('exchange.releases.revoke', new ModuleId('exchange')),
            $this->context->operation,
            function () use ($document, $releaseId, $reason): DocumentReleaseData {
                $drive = $this->activeDrive();
                $nodeSnap = $drive->nodes()->find($document);
                $abilities = $drive->nodes()->abilities($nodeSnap)->flags;
                if (($abilities[Ability::Edit->value] ?? false) !== true) {
                    throw PermissionDeniedException::forAbility(Ability::Edit->value);
                }
                $this->assertWriteAllowed($nodeSnap->id, 'exchange.releases.revoke');
                $docMeta = $this->lookup->documentForNode($nodeSnap->id);

                return $this->releases->revoke(
                    documentId: $docMeta['id'],
                    releaseId: $releaseId,
                    revokedBySubject: ExchangeLookup::effectiveSubject($this->context),
                    reason: $reason,
                );
            },
            $idempotency,
        );

        return $this->matchesRecipient($revoked) && $this->canReadSources($revoked) ? $revoked : $revoked->withoutSources();
    }

    private function matchesRecipient(DocumentReleaseData $release): bool
    {
        if ($release->recipientSubject === null) {
            return true;
        }
        $actor = $this->context->actor->ref();

        return $actor->id !== null && $actor->type !== null && ! str_contains($actor->type, ':')
            && hash_equals($release->recipientSubject, $actor->type.':'.$actor->id)
            && $release->expiresAt !== null && $release->expiresAt > Carbon::now()->toImmutable();
    }

    /**
     * Batch-evaluate source readability across a listing page, avoiding per-release N+1 ACL lookups.
     *
     * @param  list<DocumentReleaseData>  $releases
     * @return list<DocumentReleaseData>
     */
    private function filterReadableReleases(array $releases): array
    {
        if ($releases === []) {
            return [];
        }

        /** @var array<string, array{sourceKind: string, sourceNodeId: string, sourceRevisionId: ?string, sourceSelector: array<string, mixed>}> $uniqueSources */
        $uniqueSources = [];
        /** @var array<string, list<string>> $releaseSourceKeys */
        $releaseSourceKeys = [];
        foreach ($releases as $release) {
            $keys = [];
            foreach ($release->sources as $source) {
                $key = CanonicalJson::sha256Hex([
                    $source->sourceKind,
                    $source->sourceNodeId,
                    $source->sourceRevisionId,
                    $source->sourceSelector,
                ]);
                $keys[] = $key;
                if (! isset($uniqueSources[$key])) {
                    $uniqueSources[$key] = [
                        'sourceKind' => $source->sourceKind,
                        'sourceNodeId' => $source->sourceNodeId,
                        'sourceRevisionId' => $source->sourceRevisionId,
                        'sourceSelector' => $source->sourceSelector,
                    ];
                }
            }
            $releaseSourceKeys[$release->id] = $keys;
        }

        if ($uniqueSources === []) {
            return $releases;
        }

        if ($this->sourceAccess instanceof BatchEmbeddedSourceAccessPolicy) {
            $allowedByKey = $this->sourceAccess->allowsSources($this->context, $uniqueSources);
        } else {
            $allowedByKey = [];
            foreach ($uniqueSources as $key => $source) {
                $allowedByKey[$key] = $this->sourceAccess->allowsSource(
                    $this->context,
                    $source['sourceKind'],
                    $source['sourceNodeId'],
                    $source['sourceRevisionId'],
                    $source['sourceSelector'],
                );
            }
        }

        $visible = [];
        foreach ($releases as $release) {
            $readable = true;
            foreach ($releaseSourceKeys[$release->id] as $key) {
                if (($allowedByKey[$key] ?? false) !== true) {
                    $readable = false;
                    break;
                }
            }
            if ($readable) {
                $visible[] = $release;
            }
        }

        return $visible;
    }

    private function canReadSources(DocumentReleaseData $release): bool
    {
        if ($release->sources === []) {
            return true;
        }

        return $this->filterReadableReleases([$release]) !== [];
    }

    private function assertSources(DocumentReleaseData $release, string $operation): void
    {
        if (! $this->canReadSources($release)) {
            $this->container->make(Dispatcher::class)->dispatch(new ReleaseSourceDenied($release->id, $operation));
            throw ExchangeException::sourceAccessDenied(reason: 'release_source_access_denied');
        }
    }

    /**
     * @param  list<ResolvedEmbeddedSource>  $sources
     * @param  array<string, mixed>  $report
     */
    private function assertRenderedWorkbooks(array $sources, array $report): void
    {
        $remaining = [];
        foreach ($sources as $source) {
            if ($source->sourceKind === ExchangeReleaseRevisionProtection::WORKBOOK) {
                $remaining[$source->sourceKey] = $source;
            }
        }
        if ($remaining === []) {
            return;
        }
        foreach (is_array($report['diagnostics'] ?? null) ? $report['diagnostics'] : [] as $diagnostic) {
            if (! is_array($diagnostic) || ($diagnostic['code'] ?? null) !== 'WORKBOOK_REF_FROZEN_SNAPSHOT') {
                continue;
            }
            $details = $diagnostic['details'] ?? null;
            $key = is_array($details) ? ($details['key'] ?? null) : null;
            if (is_string($key) && isset($remaining[$key])
                && ($details['value_sha256'] ?? null) === $remaining[$key]->valueSha256
                && ($details['display_text'] ?? null) === $remaining[$key]->displayText) {
                unset($remaining[$key]);
            }
        }
        if ($remaining !== []) {
            throw ExchangeException::sourceUnavailable('workbook_not_rendered');
        }
    }

    /** @param list<ResolvedEmbeddedSource> $sources */
    private function lockAndCheckSources(DriveHandle $drive, array $sources): void
    {
        $workbooks = [];
        foreach ($sources as $source) {
            if ($source->sourceKind !== ExchangeReleaseRevisionProtection::WORKBOOK) {
                $this->assertCreationSources([$source]);

                continue;
            }
            if ($source->sourceRevisionId === null || ! $this->lookup->fitsKey($source->sourceNodeId)
                || ! $this->lookup->fitsKey($source->sourceRevisionId)) {
                throw ExchangeException::sourceUnavailable('workbook_revision_unavailable');
            }
            $workbooks[$source->sourceNodeId][] = $source;
        }

        ksort($workbooks, SORT_STRING);
        foreach ($workbooks as $nodeId => $references) {
            try {
                $this->documents->in($drive)->lockForRelatedWrite($nodeId);
            } catch (NodeNotFoundException|PermissionDeniedException) {
                $this->container->make(Dispatcher::class)->dispatch(new ReleaseSourceDenied(null, 'create'));

                throw ExchangeException::sourceAccessDenied(reason: 'embedded_source_access_denied');
            }
            $document = $this->lookup->documentForNode($nodeId);
            $locked = [];
            foreach ($references as $source) {
                $revision = $source->sourceRevisionId ?? throw ExchangeException::sourceUnavailable('workbook_revision_unavailable');
                if (Identity::stringify($document['node_id']) !== $source->sourceNodeId
                    || ! $this->sourceAccess->allowsSource($this->context, $source->sourceKind, $source->sourceNodeId, $revision, $source->sourceSelector)) {
                    $this->container->make(Dispatcher::class)->dispatch(new ReleaseSourceDenied(null, 'create'));

                    throw ExchangeException::sourceAccessDenied($source->sourceNodeId, 'embedded_source_access_denied');
                }
                if (! isset($locked[$revision])) {
                    $this->lockRevision($document['id'], $revision, 'vaulter/spreadsheet');
                    $locked[$revision] = true;
                }
            }
        }
    }

    private function lockRevision(int|string $documentId, string $revisionId, string $type): void
    {
        $id = $this->lookup->connection()->table($this->lookup->table('document_revisions'))
            ->where('document_id', $documentId)->where('id', $revisionId)
            ->where('type', $type)->sharedLock()->value('id');
        if ($id === null || Identity::stringify($id) !== $revisionId) {
            throw ExchangeException::sourceUnavailable('revision_not_found');
        }
    }

    private function drive(): DriveHandle
    {
        return ExchangeDriveHandle::fromContext($this->vaulter, $this->context);
    }

    private function activeDrive(): DriveHandle
    {
        $drive = $this->drive();
        if ($drive->snapshot()->status !== DriveStatus::Active) {
            throw DriveArchivedException::forDrive($drive->snapshot()->id);
        }

        return $drive;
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

    private function artifactRenderers(): ReleaseArtifactRendererRegistry
    {
        if ($this->artifactRenderers !== null) {
            return $this->artifactRenderers;
        }
        if ($this->container->bound(ReleaseArtifactRendererRegistry::class)) {
            return $this->container->make(ReleaseArtifactRendererRegistry::class);
        }

        return new ReleaseArtifactRendererRegistry;
    }

    private function protectionPolicy(): ?ContentProtectionPolicy
    {
        if (! interface_exists(ContentProtectionPolicy::class) || ! $this->container->bound(ContentProtectionPolicy::class)) {
            return null;
        }

        return $this->container->make(ContentProtectionPolicy::class);
    }

    private static function nodeIdOf(NodeSnapshot|string|int $node): string
    {
        return $node instanceof NodeSnapshot ? $node->id : (string) $node;
    }

    private static function revisionIdOf(DocumentRevisionSnapshot|string|int|null $revision): ?string
    {
        if ($revision === null) {
            return null;
        }

        return $revision instanceof DocumentRevisionSnapshot ? $revision->id : (string) $revision;
    }

    /** @return list<array<string, mixed>> */
    private static function listOfStringMaps(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $item) {
            if (! is_array($item)) {
                continue;
            }
            $row = [];
            foreach ($item as $k => $v) {
                $row[(string) $k] = $v;
            }
            $out[] = $row;
        }

        return $out;
    }
}

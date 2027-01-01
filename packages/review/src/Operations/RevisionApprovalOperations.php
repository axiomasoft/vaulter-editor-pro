<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Operations;

use DateTimeImmutable;
use Illuminate\Contracts\Container\Container;
use Override;
use Packman\Attributes\Api;
use Packman\Attributes\Internal;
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
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Review\Approvals\ApprovalSourceVerifierRegistry;
use Vaulter\EditorPro\Review\Approvals\DefaultApprovalDecisionPolicy;
use Vaulter\EditorPro\Review\Approvals\WorkbookApprovalSourceVerifier;
use Vaulter\EditorPro\Review\Configuration\ReviewOptions;
use Vaulter\EditorPro\Review\Contracts\ApprovalDecisionPolicy;
use Vaulter\EditorPro\Review\Contracts\ApprovedLayoutStore;
use Vaulter\EditorPro\Review\Contracts\RevisionApprovalPort;
use Vaulter\EditorPro\Review\Data\ApprovalSourceInput;
use Vaulter\EditorPro\Review\Data\BindRevisionApprovalInput;
use Vaulter\EditorPro\Review\Data\RecordApprovalOutcomeInput;
use Vaulter\EditorPro\Review\Data\RevisionApprovalData;
use Vaulter\EditorPro\Review\Enums\ApprovalState;
use Vaulter\EditorPro\Review\Enums\HoldReason;
use Vaulter\EditorPro\Review\Enums\ReviewEventType;
use Vaulter\EditorPro\Review\Exceptions\InvalidAnchorSelectorException;
use Vaulter\EditorPro\Review\Exceptions\RevisionApprovalConflictException;
use Vaulter\EditorPro\Review\Exceptions\RevisionPinNotFoundException;
use Vaulter\EditorPro\Review\Idempotency\ReviewNodeReplayAuthorizer;
use Vaulter\EditorPro\Review\Idempotency\RevisionApprovalReceiptCodec;
use Vaulter\EditorPro\Review\Repositories\ReviewLookup;
use Vaulter\EditorPro\Review\Repositories\RevisionApprovalRepository;
use Vaulter\EditorPro\Review\Repositories\RevisionHoldRepository;
use Vaulter\EditorPro\Review\Support\ContentProtectionGuard;
use Vaulter\EditorPro\Review\Support\ReviewDriveHandle;
use Vaulter\EditorPro\Review\Support\ReviewEventEmitter;
use Vaulter\Idempotency\IdempotentWrite;
use Vaulter\Modules\ModuleId;
use Vaulter\Operations\OperationRunner;
use Vaulter\Operations\OperationSpec;
use Vaulter\Support\Identity;

/**
 * External approval / workflow binding operations (`v_document_revision_approvals`).
 */
#[Api(since: '1.0')]
final readonly class RevisionApprovalOperations implements DriveExtension, RevisionApprovalPort
{
    #[Internal]
    public function __construct(
        private DriveContext $context,
        private Vaulter $vaulter,
        private DocumentsManager $documents,
        private OperationRunner $runner,
        private ReviewLookup $lookup,
        private RevisionHoldRepository $holds,
        private RevisionApprovalRepository $approvals,
        private ReviewOptions $options,
        private ReviewEventEmitter $events,
        private ApprovalDecisionPolicy $policy,
        private ?Container $container = null,
        private ?ApprovalSourceVerifierRegistry $sourceVerifiers = null,
    ) {}

    #[Override]
    public function bind(
        NodeSnapshot|string|int $document,
        DocumentRevisionSnapshot|string|int $revision,
        BindRevisionApprovalInput $input,
    ): RevisionApprovalData {
        if (trim($input->externalSystem) === '' || strlen($input->externalSystem) > 64) {
            throw InvalidAnchorSelectorException::because('external_system must be 1..64 bytes.', 'invalid_external_system');
        }
        if (trim($input->externalAssignmentId) === '' || strlen($input->externalAssignmentId) > 191) {
            throw InvalidAnchorSelectorException::because('external_assignment_id must be 1..191 bytes.', 'invalid_external_assignment_id');
        }
        if (trim($input->assigneeSubject) === '' || strlen($input->assigneeSubject) > 255) {
            throw InvalidAnchorSelectorException::because('assignee_subject must be 1..255 bytes.', 'invalid_assignee_subject');
        }
        if ($input->sourceVersion < 1) {
            throw InvalidAnchorSelectorException::because('source_version must be >= 1.', 'invalid_source_version');
        }

        $nodeId = self::nodeIdOf($document);
        $revisionId = self::revisionIdOf($revision);
        $verifiers = $this->sourceVerifiers();

        $idempotency = new IdempotentWrite(
            codec: new RevisionApprovalReceiptCodec($nodeId),
            authorizer: new ReviewNodeReplayAuthorizer($this->context, $this->vaulter, $nodeId, Ability::Edit),
            fingerprint: [
                'node' => $nodeId,
                'revision' => $revisionId,
                'external_system' => $input->externalSystem,
                'external_assignment_id' => $input->externalAssignmentId,
                'assignee_subject' => $input->assigneeSubject,
                'anchor_block_id' => $input->anchorBlockId,
                'anchor_comment_id' => $input->anchorCommentId,
                'due_at' => $input->dueAt?->format(DateTimeImmutable::ATOM),
                ...($input->retainUntil === null ? [] : ['retain_until' => $input->retainUntil->format(DateTimeImmutable::ATOM)]),
                'source_version' => $input->sourceVersion,
                'sources' => array_map(
                    static fn (ApprovalSourceInput $s): array => [
                        'kind' => $s->sourceKind,
                        'node' => $s->sourceNodeId,
                        'rev' => $s->sourceRevisionId,
                        'selector' => $s->sourceSelector,
                        'sha' => $s->valueSha256,
                        ...($verifiers->has($s->sourceKind) ? ['resolved' => $s->resolvedValue] : []),
                    ],
                    $input->sources,
                ),
            ],
        );

        /** @var RevisionApprovalData $result */
        $result = $this->runner->write(
            new OperationSpec('review.approvals.bind', new ModuleId('review')),
            $this->context->operation,
            function () use ($document, $revisionId, $input): RevisionApprovalData {
                $drive = $this->drive();
                $this->assertActiveDrive($drive);

                $node = $drive->nodes()->find($document);
                $abilities = $drive->nodes()->abilities($node->id)->flags;
                if (! ($abilities[Ability::Edit->value] ?? false)) {
                    throw PermissionDeniedException::forAbility(Ability::Edit->value);
                }
                ContentProtectionGuard::assertWriteAllowed($this->container, $this->context, $node->id, 'review.approvals.bind');

                $docOps = $this->documents->forContext($this->context);
                $docOps->lockForRelatedWrite($node->id);
                if (! $this->policy->canBind($this->context, $node, $input)) {
                    throw PermissionDeniedException::forAbility(Ability::Edit->value);
                }
                $snapshot = $docOps->content($node->id, $revisionId);
                $revisionMeta = $snapshot->revision
                    ?? throw RevisionPinNotFoundException::forRevision($node->id, $revisionId);

                $tenantId = $this->lookup->tenantForDocument($revisionMeta->documentId);
                $digest = $this->approvals->canonicalDigest($revisionMeta->id, $revisionMeta->contentHash, $input);
                $this->lockAndVerifySources($drive, $input);

                $existing = $this->approvals->findExistingForAssignment($tenantId, $input->externalSystem, $input->externalAssignmentId);
                if ($existing !== null) {
                    if ($existing->documentId === Identity::stringify($revisionMeta->documentId)
                        && $existing->revisionId === $revisionMeta->id
                        && $existing->assigneeSubject === $input->assigneeSubject
                        && $existing->anchorBlockId === $input->anchorBlockId
                        && $existing->anchorCommentId === $input->anchorCommentId
                        && $existing->sourceVersion === $input->sourceVersion
                        && $existing->dueAt?->getTimestamp() === $input->dueAt?->getTimestamp()
                        && hash_equals($existing->snapshotDigest, $digest)) {
                        $active = $existing->holdId === null ? null : $this->holds->findActive($existing->holdId, $existing->documentId);
                        if ($active === null || $active->expiresAt?->getTimestamp() !== $input->retainUntil?->getTimestamp()) {
                            throw RevisionApprovalConflictException::because('Assignment retention changed or ended.', 'approval_retention_conflict');
                        }

                        return $existing;
                    }

                    throw RevisionApprovalConflictException::because(
                        'External assignment is already bound with conflicting revision or sources.',
                        'approval_binding_conflict',
                    );
                }

                $hold = $this->holds->acquire(
                    documentId: $revisionMeta->documentId,
                    revisionId: $revisionMeta->id,
                    tenantId: $tenantId,
                    reason: HoldReason::ApprovalAssignment,
                    ownerType: 'review.approval',
                    ownerRef: self::assignmentRef($input),
                    sourceGeneration: $revisionMeta->epoch,
                    sourcePosition: $revisionMeta->stateVersion,
                    contentSha256: $revisionMeta->contentHash,
                    heldBySubject: $this->actorSubject(),
                    canEdit: true,
                    expiresAt: $input->retainUntil,
                );

                if ($this->options->enforceRetention && $input->retainUntil === null && ! $revisionMeta->keepForever) {
                    $systemDrive = $this->vaulter->findDriveById($this->context->operation->scope->id);
                    if ($systemDrive !== null) {
                        $this->documents->in($systemDrive->asSystem('review.approval_retention'))
                            ->setRetention($node->id, $revisionMeta->id, keepForever: true);
                    }
                }

                $approval = $this->approvals->insertBinding(
                    tenantId: $tenantId,
                    documentId: $revisionMeta->documentId,
                    revisionId: $revisionMeta->id,
                    holdId: $hold->id,
                    input: $input,
                    requestedBySubject: $this->actorSubject(),
                    snapshotDigest: $digest,
                );

                if ($this->container !== null && $this->container->bound(ApprovedLayoutStore::class)) {
                    $layoutStore = $this->container->make(ApprovedLayoutStore::class);
                    $sourceDigests = array_map(
                        static fn (ApprovalSourceInput $s): array => [
                            'kind' => $s->sourceKind,
                            'node' => $s->sourceNodeId,
                            'revision' => $s->sourceRevisionId,
                            'sha256' => $s->valueSha256,
                        ],
                        $input->sources,
                    );
                    $layoutStore->capture(
                        tenantId: $tenantId,
                        documentId: $revisionMeta->documentId,
                        revisionId: $revisionMeta->id,
                        approvalId: $approval->id,
                        holdId: $hold->id,
                        generation: $revisionMeta->epoch,
                        position: $revisionMeta->stateVersion,
                        contentHash: $revisionMeta->contentHash
                            ?? throw RevisionApprovalConflictException::because('Missing layout content hash.', 'approval_content_missing'),
                        schemaVersion: $snapshot->schemaVersion,
                        projection: 'original',
                        profileId: 'default',
                        templateVersion: null,
                        sourceDigests: $sourceDigests,
                        snapshot: $snapshot->content->toArray(),
                        requiredLayout: false,
                        createdBySubject: $this->actorSubject(),
                    );
                }

                $this->events->emit($this->context, ReviewEventType::HoldAcquired, $node->id, [
                    'hold_id' => $hold->id,
                    'revision_id' => $hold->revisionId,
                    'hold_reason' => $hold->holdReason->value,
                    'owner_type' => $hold->ownerType,
                    'owner_ref' => $hold->ownerRef,
                ]);
                $this->events->emit($this->context, ReviewEventType::ApprovalBound, $node->id, [
                    'approval_id' => $approval->id,
                    'revision_id' => $approval->revisionId,
                    'hold_id' => $approval->holdId,
                    'external_system' => $approval->externalSystem,
                    'external_assignment_id' => $approval->externalAssignmentId,
                    'state' => $approval->state->value,
                    'snapshot_digest' => $approval->snapshotDigest,
                ]);

                return $approval;
            },
            $idempotency,
        );

        return $this->visibleApproval($result);
    }

    #[Override]
    public function recordOutcome(
        NodeSnapshot|string|int $document,
        string $approvalId,
        RecordApprovalOutcomeInput $input,
    ): RevisionApprovalData {
        if ($input->sourceVersion < 1) {
            throw InvalidAnchorSelectorException::because('source_version must be >= 1.', 'invalid_source_version');
        }
        if (preg_match('/^[0-9a-f]{64}$/D', $input->eventHash) !== 1) {
            throw InvalidAnchorSelectorException::because('event_hash must be 64-char lowercase hex SHA-256.', 'invalid_event_hash');
        }

        $nodeId = self::nodeIdOf($document);
        $idempotency = new IdempotentWrite(
            codec: new RevisionApprovalReceiptCodec($nodeId),
            authorizer: new ReviewNodeReplayAuthorizer($this->context, $this->vaulter, $nodeId, Ability::Edit),
            fingerprint: [
                'node' => $nodeId,
                'approval_id' => $approvalId,
                'state' => $input->state->value,
                'source_version' => $input->sourceVersion,
                'event_hash' => $input->eventHash,
                'assignee_subject' => $input->assigneeSubject,
                'decision_note' => $input->decisionNote,
            ],
        );

        /** @var RevisionApprovalData $result */
        $result = $this->runner->write(
            new OperationSpec('review.approvals.outcome', new ModuleId('review')),
            $this->context->operation,
            function () use ($document, $approvalId, $input): RevisionApprovalData {
                $drive = $this->drive();
                $this->assertActiveDrive($drive);

                $node = $drive->nodes()->find($document);
                $abilities = $drive->nodes()->abilities($node->id)->flags;
                if (! ($abilities[Ability::Edit->value] ?? false)) {
                    throw PermissionDeniedException::forAbility(Ability::Edit->value);
                }
                ContentProtectionGuard::assertWriteAllowed($this->container, $this->context, $node->id, 'review.approvals.outcome');

                $docOps = $this->documents->forContext($this->context);
                $docOps->lockForRelatedWrite($node->id);
                $docRow = $this->lookup->documentForNode($node->id);

                $outcome = $this->approvals->recordOutcome(
                    documentId: $docRow['id'],
                    nodeId: $node->id,
                    approvalId: $approvalId,
                    input: $input,
                    decidedBySubject: $this->actorSubject(),
                    authorize: function (RevisionApprovalData $approval) use ($input): void {
                        if (! $this->policy->canDecide($this->context, $approval, $input)) {
                            throw PermissionDeniedException::forAbility(Ability::Edit->value);
                        }
                    },
                );

                $updated = $outcome['approval'];
                $this->visibleApproval($updated);
                if (! $outcome['changed']) {
                    return $updated;
                }
                if ($updated->state === ApprovalState::Approved && ($updated->holdId === null
                    || $this->holds->findActive($updated->holdId, $updated->documentId) === null)) {
                    throw RevisionApprovalConflictException::because('Assignment retention ended.', 'approval_retention_conflict');
                }

                $this->events->emit($this->context, ReviewEventType::ApprovalDecided, $node->id, [
                    'approval_id' => $updated->id,
                    'revision_id' => $updated->revisionId,
                    'external_system' => $updated->externalSystem,
                    'external_assignment_id' => $updated->externalAssignmentId,
                    'state' => $updated->state->value,
                    'source_version' => $updated->sourceVersion,
                ]);

                return $updated;
            },
            $idempotency,
        );

        return $this->visibleApproval($result);
    }

    #[Override]
    public function releaseRetention(
        NodeSnapshot|string|int $document,
        string $approvalId,
        ?string $reason = null,
    ): RevisionApprovalData {
        /** @var RevisionApprovalData $result */
        $result = $this->runner->write(
            new OperationSpec('review.approvals.release_retention', new ModuleId('review')),
            $this->context->operation,
            function () use ($document, $approvalId, $reason): RevisionApprovalData {
                $drive = $this->drive();
                $this->assertActiveDrive($drive);
                $node = $drive->nodes()->find($document);
                $abilities = $drive->nodes()->abilities($node->id)->flags;
                if (! ($abilities[Ability::Edit->value] ?? false)) {
                    throw PermissionDeniedException::forAbility(Ability::Edit->value);
                }
                ContentProtectionGuard::assertWriteAllowed($this->container, $this->context, $node->id, 'review.approvals.release_retention');

                $this->documents->forContext($this->context)->lockForRelatedWrite($node->id);
                $doc = $this->lookup->documentForNode($node->id);
                $approval = $this->approvals->lockForUpdate($doc['id'], $node->id, $approvalId);
                if (! $approval->state->isTerminal()) {
                    throw RevisionApprovalConflictException::because('Pending approvals require retention.', 'approval_retention_conflict');
                }

                $outcome = new RecordApprovalOutcomeInput(
                    $approval->state,
                    $approval->sourceVersion,
                    $approval->eventHash,
                    $approval->assigneeSubject,
                    $approval->decisionNote,
                );
                if (! $this->policy->canDecide($this->context, $approval, $outcome)) {
                    throw PermissionDeniedException::forAbility(Ability::Edit->value);
                }
                $this->visibleApproval($approval);

                if ($approval->holdId !== null) {
                    $released = $this->holds->release($approval->holdId, $doc['id'], $this->actorSubject(), allowApproval: true);
                    if ($released !== null) {
                        $this->events->emit($this->context, ReviewEventType::HoldReleased, $node->id, [
                            'hold_id' => $released->id,
                            'revision_id' => $released->revisionId,
                            'hold_reason' => $released->holdReason->value,
                            'owner_type' => $released->ownerType,
                            'owner_ref' => $released->ownerRef,
                            'released_retention' => false,
                            'reason' => $reason,
                        ]);
                    }
                }

                return $approval;
            },
        );

        return $result;
    }

    /** @return list<RevisionApprovalData> */
    #[Override]
    public function list(NodeSnapshot|string|int $document): array
    {
        return array_map($this->visibleApproval(...), $this->approvals->listForDocument($this->viewableDocumentId($document)));
    }

    /** @return Page<RevisionApprovalData> */
    public function page(NodeSnapshot|string|int $document, ListOptions $options): Page
    {
        $page = $this->approvals->pageForDocument($this->viewableDocumentId($document), $options);

        return new Page(array_map($this->visibleApproval(...), $page->items), $page->nextCursor);
    }

    private function viewableDocumentId(NodeSnapshot|string|int $document): int|string
    {
        $drive = $this->drive();
        $snapshot = $drive->nodes()->find($document);
        $abilities = $drive->nodes()->abilities($snapshot->id)->flags;
        if (! ($abilities[Ability::View->value] ?? false)) {
            throw PermissionDeniedException::forAbility(Ability::View->value);
        }

        return $this->lookup->documentForNode($snapshot->id)['id'];
    }

    #[Override]
    public function findByExternal(
        NodeSnapshot|string|int $document,
        string $externalSystem,
        string $externalAssignmentId,
    ): ?RevisionApprovalData {
        $approval = $this->approvals->findByExternal($this->viewableDocumentId($document), $externalSystem, $externalAssignmentId);

        return $approval === null ? null : $this->visibleApproval($approval);
    }

    private function visibleApproval(RevisionApprovalData $approval): RevisionApprovalData
    {
        $verifiers = $this->sourceVerifiers();
        $seen = [];
        $drive = null;
        foreach ($approval->sources as $source) {
            $verifier = $verifiers->forKind($source->sourceKind);
            if ($verifier === null) {
                continue;
            }
            $dedupKey = $source->sourceKind === RevisionHoldRepository::WORKBOOK
                ? $source->sourceKind."\0".$source->sourceNodeId
                : $source->sourceKind."\0".$source->sourceNodeId."\0".($source->sourceRevisionId ?? '')."\0".$source->valueSha256;
            if (isset($seen[$dedupKey])) {
                continue;
            }
            $drive ??= $this->drive();
            $verifier->assertVisible($this->context, $drive, $source);
            $seen[$dedupKey] = true;
        }

        return $approval;
    }

    private function assertActiveDrive(DriveHandle $drive): void
    {
        if ($drive->snapshot()->status !== DriveStatus::Active) {
            throw DriveArchivedException::forDrive($drive->snapshot()->id);
        }
    }

    private static function assignmentRef(BindRevisionApprovalInput $input): string
    {
        $ref = $input->externalSystem.':'.$input->externalAssignmentId;

        return strlen($ref) <= 191 && ! str_contains($input->externalSystem, ':')
            ? $ref
            : hash('sha256', json_encode([$input->externalSystem, $input->externalAssignmentId], JSON_THROW_ON_ERROR));
    }

    private function lockAndVerifySources(DriveHandle $drive, BindRevisionApprovalInput $input): void
    {
        $verifiers = $this->sourceVerifiers();
        /** @var array<array-key, array<string, list<ApprovalSourceInput>>> $byNode */
        $byNode = [];
        foreach ($input->sources as $source) {
            if (! $verifiers->has($source->sourceKind)) {
                continue;
            }
            $byNode[$source->sourceNodeId][$source->sourceKind][] = $source;
        }

        // Every assignment takes the primary document lock first, then each source node in ascending order.
        ksort($byNode, SORT_STRING);
        foreach ($byNode as $nodeId => $byKind) {
            $sourceNodeId = (string) $nodeId;
            ksort($byKind, SORT_STRING);
            foreach ($byKind as $kind => $sources) {
                $verifier = $verifiers->forKind($kind);
                if ($verifier !== null) {
                    $verifier->lockAndVerify($this->context, $drive, $sourceNodeId, $sources);
                }
            }
        }
    }

    private function sourceVerifiers(): ApprovalSourceVerifierRegistry
    {
        if ($this->sourceVerifiers !== null) {
            return $this->sourceVerifiers;
        }
        if ($this->container !== null && $this->container->bound(ApprovalSourceVerifierRegistry::class)) {
            return $this->container->make(ApprovalSourceVerifierRegistry::class);
        }

        return new ApprovalSourceVerifierRegistry([
            new WorkbookApprovalSourceVerifier(
                $this->documents,
                $this->lookup,
                $this->approvals,
                $this->options,
                $this->container,
            ),
        ]);
    }

    private function drive(): DriveHandle
    {
        return ReviewDriveHandle::fromContext($this->vaulter, $this->context, withIdempotency: true);
    }

    private function actorSubject(): string
    {
        return DefaultApprovalDecisionPolicy::actorSubject($this->context);
    }

    private static function nodeIdOf(NodeSnapshot|string|int $node): string
    {
        return $node instanceof NodeSnapshot ? $node->id : (string) $node;
    }

    private static function revisionIdOf(DocumentRevisionSnapshot|string|int $revision): string
    {
        return $revision instanceof DocumentRevisionSnapshot ? $revision->id : (string) $revision;
    }
}

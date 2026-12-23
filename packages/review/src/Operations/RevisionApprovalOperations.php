<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Operations;

use DateTimeImmutable;
use Illuminate\Contracts\Container\Container;
use Override;
use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use Vaulter\Documents\Data\Snapshots\DocumentRevisionSnapshot;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\Contracts\DriveExtension;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\Drive\Data\Snapshots\NodeSnapshot;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Enums\DriveStatus;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Exceptions\DriveArchivedException;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Review\Configuration\ReviewOptions;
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
        private ?Container $container = null,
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
                    static fn ($s): array => [
                        'kind' => $s->sourceKind,
                        'node' => $s->sourceNodeId,
                        'rev' => $s->sourceRevisionId,
                        'selector' => $s->sourceSelector,
                        'sha' => $s->valueSha256,
                        ...($s->sourceKind === RevisionHoldRepository::WORKBOOK ? ['resolved' => $s->resolvedValue] : []),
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
                $snapshot = $docOps->content($node->id, $revisionId);
                $revisionMeta = $snapshot->revision
                    ?? throw RevisionPinNotFoundException::forRevision($node->id, $revisionId);

                $tenantId = $this->lookup->tenantForDocument($revisionMeta->documentId);
                $digest = $this->approvals->canonicalDigest($revisionMeta->id, $revisionMeta->contentHash, $input);
                $this->lockWorkbookSources($drive, $input);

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
                    if ($layoutStore instanceof ApprovedLayoutStore) {
                        $sourceDigests = array_map(
                            static fn ($s): array => [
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
                            contentHash: $revisionMeta->contentHash,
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

    /** @return list<RevisionApprovalData> */
    #[Override]
    public function list(NodeSnapshot|string|int $document): array
    {
        $drive = $this->drive();
        $snapshot = $drive->nodes()->find($document);
        $abilities = $drive->nodes()->abilities($snapshot->id)->flags;
        if (! ($abilities[Ability::View->value] ?? false)) {
            throw PermissionDeniedException::forAbility(Ability::View->value);
        }
        $doc = $this->lookup->documentForNode($snapshot->id);

        return array_map($this->visibleApproval(...), $this->approvals->listForDocument($doc['id']));
    }

    #[Override]
    public function findByExternal(
        NodeSnapshot|string|int $document,
        string $externalSystem,
        string $externalAssignmentId,
    ): ?RevisionApprovalData {
        $drive = $this->drive();
        $snapshot = $drive->nodes()->find($document);
        $abilities = $drive->nodes()->abilities($snapshot->id)->flags;
        if (! ($abilities[Ability::View->value] ?? false)) {
            throw PermissionDeniedException::forAbility(Ability::View->value);
        }
        $doc = $this->lookup->documentForNode($snapshot->id);

        $approval = $this->approvals->findByExternal($doc['id'], $externalSystem, $externalAssignmentId);

        return $approval === null ? null : $this->visibleApproval($approval);
    }

    private function visibleApproval(RevisionApprovalData $approval): RevisionApprovalData
    {
        $seen = [];
        foreach ($approval->sources as $source) {
            if ($source->sourceKind !== RevisionHoldRepository::WORKBOOK || isset($seen[$source->sourceNodeId])) {
                continue;
            }
            $drive = $this->drive();
            $node = $drive->nodes()->find($source->sourceNodeId);
            if ($node->trashedAt !== null || ! ($drive->nodes()->abilities($node)->flags[Ability::Download->value] ?? false)) {
                throw PermissionDeniedException::forAbility(Ability::Download->value);
            }
            $seen[$source->sourceNodeId] = true;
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

    private function lockWorkbookSources(DriveHandle $drive, BindRevisionApprovalInput $input): void
    {
        $workbooks = [];
        foreach ($input->sources as $source) {
            if ($source->sourceKind !== RevisionHoldRepository::WORKBOOK) {
                continue;
            }
            if (! $this->options->enforceRetention || $source->sourceRevisionId === null
                || ! $this->lookup->fitsKey($source->sourceNodeId) || ! $this->lookup->fitsKey($source->sourceRevisionId)) {
                throw RevisionApprovalConflictException::because('Workbook retention is unavailable.', 'workbook_revision_unavailable');
            }
            $workbooks[$source->sourceNodeId][] = $source;
        }

        // Every assignment takes the text lock first, then each workbook in the same order.
        ksort($workbooks, SORT_STRING);
        foreach ($workbooks as $nodeId => $sources) {
            $this->documents->forContext($this->context)->lockForRelatedWrite($nodeId);
            $node = $drive->nodes()->find($nodeId);
            if ($node->trashedAt !== null || ! ($drive->nodes()->abilities($node)->flags[Ability::Download->value] ?? false)) {
                throw PermissionDeniedException::forAbility(Ability::Download->value);
            }
            $document = $this->lookup->documentForNode($nodeId);
            foreach ($sources as $source) {
                $id = $this->lookup->connection()->table($this->lookup->table('document_revisions'))
                    ->where('document_id', $document['id'])->where('id', $source->sourceRevisionId)
                    ->where('type', 'vaulter/spreadsheet')->sharedLock()->value('id');
                if ($node->id !== $source->sourceNodeId || $id === null || Identity::stringify($id) !== $source->sourceRevisionId) {
                    throw RevisionApprovalConflictException::because('The selected workbook revision is unavailable.', 'workbook_revision_unavailable');
                }
                $this->verifyWorkbookValue($source);
            }
        }
    }

    private function verifyWorkbookValue(ApprovalSourceInput $source): void
    {
        $selector = $source->sourceSelector;
        $sheet = $selector['sheet_id'] ?? null;
        $table = $selector['table_id'] ?? null;
        $rows = $selector['row_ids'] ?? null;
        $columns = $selector['column_ids'] ?? null;
        $reader = 'Vaulter\\Sheets\\Operations\\WorkbookReviewSource';
        if (! is_string($sheet) || ! is_string($table) || ! is_array($rows) || ! array_is_list($rows)
            || ! is_array($columns) || ! array_is_list($columns) || $rows === [] || $columns === []
            || array_any([...$rows, ...$columns], static fn (mixed $id): bool => ! is_string($id) || $id === '')
            || $this->container === null || ! class_exists($reader)) {
            throw RevisionApprovalConflictException::because('Provide a pinned Sheets selector and install Sheets.', 'workbook_selector_unavailable');
        }
        $freeze = [$this->container->make($reader), 'freeze'];
        if (! is_callable($freeze)) {
            throw RevisionApprovalConflictException::because('Sheets cannot resolve this revision.', 'workbook_selector_unavailable');
        }
        try {
            $actual = $freeze($this->context, $source->sourceNodeId, $source->sourceRevisionId, $sheet, $table, $rows, $columns);
        } catch (\RuntimeException $error) {
            if (! is_a($error, 'Vaulter\\Sheets\\Data\\WorkbookProblem')) {
                throw $error;
            }

            throw RevisionApprovalConflictException::because('Sheets cannot resolve this revision.', 'workbook_selector_unavailable');
        }
        if (! is_array($actual) || ! $this->approvals->matchesFrozenSource($source, $actual)) {
            throw RevisionApprovalConflictException::because('The selected cells differ from the checkpoint.', 'workbook_value_mismatch');
        }
    }

    private function drive(): DriveHandle
    {
        return ReviewDriveHandle::fromContext($this->vaulter, $this->context, withIdempotency: true);
    }

    private function actorSubject(): string
    {
        $ref = $this->context->actor->ref();
        if ($this->context->actor->isSystem()) {
            return substr('system:'.($ref->reason ?? 'review'), 0, 255);
        }

        return substr(($ref->type ?? 'user').':'.Identity::stringify($ref->id), 0, 255);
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

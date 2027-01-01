<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Operations;

use DateTimeImmutable;
use Illuminate\Contracts\Container\Container;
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
use Vaulter\EditorPro\Review\Configuration\ReviewOptions;
use Vaulter\EditorPro\Review\Data\AcquireHoldInput;
use Vaulter\EditorPro\Review\Data\RevisionHoldData;
use Vaulter\EditorPro\Review\Enums\ReviewEventType;
use Vaulter\EditorPro\Review\Exceptions\InvalidAnchorSelectorException;
use Vaulter\EditorPro\Review\Exceptions\RevisionHoldNotFoundException;
use Vaulter\EditorPro\Review\Exceptions\RevisionPinNotFoundException;
use Vaulter\EditorPro\Review\Idempotency\ReviewNodeReplayAuthorizer;
use Vaulter\EditorPro\Review\Idempotency\RevisionHoldReceiptCodec;
use Vaulter\EditorPro\Review\Repositories\ReviewLookup;
use Vaulter\EditorPro\Review\Repositories\RevisionHoldRepository;
use Vaulter\EditorPro\Review\Support\ContentProtectionGuard;
use Vaulter\EditorPro\Review\Support\ReviewDriveHandle;
use Vaulter\EditorPro\Review\Support\ReviewEventEmitter;
use Vaulter\EditorPro\Review\Support\RevisionRetentionGuard;
use Vaulter\Idempotency\IdempotentWrite;
use Vaulter\Modules\ModuleId;
use Vaulter\Operations\OperationRunner;
use Vaulter\Operations\OperationSpec;
use Vaulter\Support\Identity;

/**
 * Multi-owner revision retention hold operations (`v_document_revision_holds`).
 */
#[Api(since: '1.0')]
final readonly class RevisionHoldOperations implements DriveExtension
{
    #[Internal]
    public function __construct(
        private DriveContext $context,
        private Vaulter $vaulter,
        private DocumentsManager $documents,
        private OperationRunner $runner,
        private ReviewLookup $lookup,
        private RevisionHoldRepository $holds,
        private ReviewOptions $options,
        private ReviewEventEmitter $events,
        private ?Container $container = null,
    ) {}

    /** @return list<RevisionHoldData> */
    public function list(
        NodeSnapshot|string|int $document,
        bool $includeReleased = false,
        bool $includeExpired = false,
    ): array {
        $snapshot = $this->drive()->nodes()->find($document);
        $doc = $this->lookup->documentForNode($snapshot->id);

        return $this->holds->listForDocument($doc['id'], $includeReleased, $includeExpired);
    }

    /** @return Page<RevisionHoldData> */
    public function page(
        NodeSnapshot|string|int $document,
        ListOptions $options,
        bool $includeReleased = false,
        bool $includeExpired = false,
    ): Page {
        $snapshot = $this->drive()->nodes()->find($document);
        $doc = $this->lookup->documentForNode($snapshot->id);

        return $this->holds->pageForDocument($doc['id'], $options, $includeReleased, $includeExpired);
    }

    public function acquire(
        NodeSnapshot|string|int $document,
        DocumentRevisionSnapshot|string|int $revision,
        AcquireHoldInput $input,
    ): RevisionHoldData {
        if (strtolower(trim($input->ownerType)) === 'review.approval') {
            throw InvalidAnchorSelectorException::because('Assignment holds belong to the approval binding.', 'invalid_owner_type');
        }
        if (trim($input->ownerType) === '' || strlen($input->ownerType) > 64) {
            throw InvalidAnchorSelectorException::because('owner_type must be 1..64 bytes.', 'invalid_owner_type');
        }
        if (trim($input->ownerRef) === '' || strlen($input->ownerRef) > 191) {
            throw InvalidAnchorSelectorException::because('owner_ref must be 1..191 bytes.', 'invalid_owner_ref');
        }

        $nodeId = self::nodeIdOf($document);
        $revisionId = self::revisionIdOf($revision);
        $ability = RevisionRetentionGuard::requiredAbility($input->reason);

        $idempotency = new IdempotentWrite(
            codec: new RevisionHoldReceiptCodec($nodeId),
            authorizer: new ReviewNodeReplayAuthorizer($this->context, $this->vaulter, $nodeId, $ability),
            fingerprint: [
                'node' => $nodeId,
                'revision' => $revisionId,
                'reason' => $input->reason->value,
                'owner_type' => $input->ownerType,
                'owner_ref' => $input->ownerRef,
                'content_sha256' => $input->contentSha256,
                'expires_at' => $input->expiresAt?->format(DateTimeImmutable::ATOM),
            ],
        );

        /** @var RevisionHoldData $result */
        $result = $this->runner->write(
            new OperationSpec('review.holds.acquire', new ModuleId('review')),
            $this->context->operation,
            function () use ($document, $revisionId, $input, $ability): RevisionHoldData {
                $drive = $this->drive();
                $this->assertActiveDrive($drive);

                $node = $drive->nodes()->find($document);
                $abilities = $drive->nodes()->abilities($node->id)->flags;
                if (! ($abilities[$ability->value] ?? false)) {
                    throw PermissionDeniedException::forAbility($ability->value);
                }
                ContentProtectionGuard::assertWriteAllowed($this->container, $this->context, $node->id, 'review.holds.acquire');

                $docOps = $this->documents->forContext($this->context);
                $docOps->lockForRelatedWrite($node->id);
                $snapshot = $docOps->content($node->id, $revisionId);
                $revisionMeta = $snapshot->revision
                    ?? throw RevisionPinNotFoundException::forRevision($node->id, $revisionId);

                $contentSha = $input->contentSha256 ?? $revisionMeta->contentHash;
                $hold = $this->holds->acquire(
                    documentId: $revisionMeta->documentId,
                    revisionId: $revisionMeta->id,
                    tenantId: $this->lookup->tenantForDocument($revisionMeta->documentId),
                    reason: $input->reason,
                    ownerType: $input->ownerType,
                    ownerRef: $input->ownerRef,
                    sourceGeneration: $revisionMeta->epoch,
                    sourcePosition: $revisionMeta->stateVersion,
                    contentSha256: $contentSha,
                    heldBySubject: $this->actorSubject(),
                    canEdit: $this->context->actor->isSystem() || ($abilities[Ability::Edit->value] ?? false),
                    expiresAt: $input->expiresAt,
                );

                if ($this->options->enforceRetention && $hold->expiresAt === null && ! $revisionMeta->keepForever) {
                    $systemDrive = $this->vaulter->findDriveById($this->context->operation->scope->id);
                    if ($systemDrive !== null) {
                        $this->documents->in($systemDrive->asSystem('review.hold_retention'))
                            ->setRetention($node->id, $revisionMeta->id, keepForever: true);
                    }
                }

                $this->events->emit($this->context, ReviewEventType::HoldAcquired, $node->id, [
                    'hold_id' => $hold->id,
                    'revision_id' => $hold->revisionId,
                    'hold_reason' => $hold->holdReason->value,
                    'owner_type' => $hold->ownerType,
                    'owner_ref' => $hold->ownerRef,
                ]);

                return $hold;
            },
            $idempotency,
        );

        return $result;
    }

    public function release(
        NodeSnapshot|string|int $document,
        string $holdId,
        bool $releaseRetention = false,
    ): bool {
        $nodeId = self::nodeIdOf($document);

        $idempotency = new IdempotentWrite(
            codec: new RevisionHoldReceiptCodec($nodeId),
            authorizer: new ReviewNodeReplayAuthorizer($this->context, $this->vaulter, $nodeId, Ability::Edit),
            fingerprint: [
                'node' => $nodeId,
                'hold_id' => $holdId,
                'release_retention' => $releaseRetention,
            ],
        );

        /** @var bool $result */
        $result = $this->runner->write(
            new OperationSpec('review.holds.release', new ModuleId('review')),
            $this->context->operation,
            function () use ($document, $holdId, $releaseRetention): bool {
                $drive = $this->drive();
                $this->assertActiveDrive($drive);

                $node = $drive->nodes()->find($document);
                $abilities = $drive->nodes()->abilities($node->id)->flags;
                if (! ($abilities[Ability::Edit->value] ?? false)) {
                    throw PermissionDeniedException::forAbility(Ability::Edit->value);
                }
                ContentProtectionGuard::assertWriteAllowed($this->container, $this->context, $node->id, 'review.holds.release');

                $docOps = $this->documents->forContext($this->context);
                $docOps->lockForRelatedWrite($node->id);
                $docRow = $this->lookup->documentForNode($node->id);

                $released = $this->holds->release(
                    $holdId,
                    $docRow['id'],
                    $this->actorSubject(),
                    allowApproval: $this->context->actor->isSystem(),
                );
                if ($released === null) {
                    if ($this->holds->wasReleased($holdId, $docRow['id'])) {
                        return false;
                    }
                    throw RevisionHoldNotFoundException::forHold($node->id, $holdId);
                }

                $releasedRetentionFlag = false;
                if ($releaseRetention && $released->expiresAt === null && ! $this->holds->hasIndefiniteActiveRetention($released->revisionId, $docRow['id'])) {
                    $docOps->setRetention($node->id, $released->revisionId, keepForever: false);
                    $releasedRetentionFlag = true;
                }

                $this->events->emit($this->context, ReviewEventType::HoldReleased, $node->id, [
                    'hold_id' => $released->id,
                    'revision_id' => $released->revisionId,
                    'hold_reason' => $released->holdReason->value,
                    'owner_type' => $released->ownerType,
                    'owner_ref' => $released->ownerRef,
                    'released_retention' => $releasedRetentionFlag,
                ]);

                return true;
            },
            $idempotency,
        );

        return $result;
    }

    private function assertActiveDrive(DriveHandle $drive): void
    {
        if ($drive->snapshot()->status !== DriveStatus::Active) {
            throw DriveArchivedException::forDrive($drive->snapshot()->id);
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
            return mb_strcut('system:'.($ref->reason ?? 'review'), 0, 255, 'UTF-8');
        }

        return mb_strcut(($ref->type ?? 'user').':'.Identity::stringify($ref->id), 0, 255, 'UTF-8');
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

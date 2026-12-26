<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Operations;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use JsonException;
use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use stdClass;
use Vaulter\Data\Page;
use Vaulter\Documents\Configuration\DocumentsOptions;
use Vaulter\Documents\Data\Comments\AddCommentInput;
use Vaulter\Documents\Data\Snapshots\CommentSnapshot;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Documents\Exceptions\CommentNotFoundException;
use Vaulter\Drive\Contracts\DriveExtension;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\Drive\Data\Snapshots\NodeSnapshot;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Enums\DriveStatus;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Exceptions\DriveArchivedException;
use Vaulter\Drive\Exceptions\Profiles\ProfileRestrictionException;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Review\Anchors\SelectorValidator;
use Vaulter\EditorPro\Review\Anchors\SnapshotAnchorReconciler;
use Vaulter\EditorPro\Review\Anchors\SnapshotAnchorResolver;
use Vaulter\EditorPro\Review\Data\AcquireHoldInput;
use Vaulter\EditorPro\Review\Data\AddAnchoredCommentInput;
use Vaulter\EditorPro\Review\Data\AnchoredCommentData;
use Vaulter\EditorPro\Review\Data\CommentAnchorData;
use Vaulter\EditorPro\Review\Data\CommentAnchorInput;
use Vaulter\EditorPro\Review\Enums\AnchorState;
use Vaulter\EditorPro\Review\Enums\CommentFilterStatus;
use Vaulter\EditorPro\Review\Enums\HoldReason;
use Vaulter\EditorPro\Review\Enums\ReviewEventType;
use Vaulter\EditorPro\Review\Enums\SelectorKind;
use Vaulter\EditorPro\Review\Exceptions\InvalidCommentStateException;
use Vaulter\EditorPro\Review\Idempotency\AnchoredCommentReceiptCodec;
use Vaulter\EditorPro\Review\Idempotency\ReviewCommentReplayAuthorizer;
use Vaulter\EditorPro\Review\Idempotency\RevisionPinReceiptCodec;
use Vaulter\EditorPro\Review\Models\DocumentCommentAnchor;
use Vaulter\EditorPro\Review\Repositories\CommentAnchorRepository;
use Vaulter\EditorPro\Review\Repositories\ReviewLookup;
use Vaulter\EditorPro\Review\Support\ContentProtectionGuard;
use Vaulter\EditorPro\Review\Support\ReviewDriveHandle;
use Vaulter\EditorPro\Review\Support\ReviewEventEmitter;
use Vaulter\EditorPro\Review\Support\ReviewTags;
use Vaulter\Exceptions\Access\MissingActorException;
use Vaulter\Exceptions\Concurrency\StaleWriteException;
use Vaulter\Idempotency\IdempotentWrite;
use Vaulter\Modules\ModuleId;
use Vaulter\Operations\OperationRunner;
use Vaulter\Operations\OperationSpec;
use Vaulter\Support\Identity;

/**
 * Public operations extending Vaulter `v_node_comments` with generation-scoped range
 * anchors (`v_document_comment_anchors`), CAS reopen/resolve, reanchor, and snapshot
 * reconciliation while preserving full backwards compatibility with plain node comments.
 */
#[Api(since: '1.0')]
final readonly class AnchoredCommentOperations implements DriveExtension
{
    #[Internal]
    public function __construct(
        private DriveContext $context,
        private Vaulter $vaulter,
        private DocumentsManager $documents,
        private DocumentsOptions $documentsOptions,
        private OperationRunner $runner,
        private ReviewLookup $lookup,
        private CommentAnchorRepository $anchors,
        private SelectorValidator $selectorValidator,
        private SnapshotAnchorReconciler $snapshotReconciler,
        private ?Container $container = null,
    ) {}

    /**
     * List comments (merged with any range anchors), optionally filtered by thread status.
     * Preserves plain node comments (`anchor === null`) alongside range-anchored discussions.
     *
     * @return Page<AnchoredCommentData>
     */
    public function list(
        NodeSnapshot|string|int $node,
        CommentFilterStatus $filter = CommentFilterStatus::All,
        ?ListOptions $options = null,
    ): Page {
        $drive = $this->drive();
        $documentComments = $this->documents->comments($drive);
        $commentPage = $documentComments->list($node, $options);
        $comments = $commentPage->items;

        $ids = array_map(static fn (CommentSnapshot $c): string => $c->id, $comments);
        $roots = $filter === CommentFilterStatus::All || $comments === []
            ? []
            : $this->threadRoots($comments[0]->nodeId, $comments);
        foreach ($roots as $root) {
            $ids[] = $root->id;
        }
        $anchorsByComment = $this->anchors->mapByCommentIds(array_values(array_unique($ids)));
        $statesByComment = $this->anchors->mapStatesByCommentIds(array_values(array_unique($ids)));

        $merged = array_map(
            static function (CommentSnapshot $c) use ($anchorsByComment, $statesByComment): AnchoredCommentData {
                $state = $statesByComment[$c->id] ?? null;

                return new AnchoredCommentData(
                    comment: $c,
                    anchor: $anchorsByComment[$c->id] ?? null,
                    etag: self::commentTag($c),
                    editedAt: $state['editedAt'] ?? null,
                    archivedAt: $state['archivedAt'] ?? null,
                    archivedBy: $state['archivedBy'] ?? null,
                );
            },
            $comments,
        );

        if ($filter === CommentFilterStatus::All) {
            return new Page(items: $merged, nextCursor: $commentPage->nextCursor);
        }

        $filtered = array_values(array_filter(
            $merged,
            static function (AnchoredCommentData $item) use ($filter, $roots, $anchorsByComment, $statesByComment): bool {
                $root = $roots[$item->comment->id] ?? null;
                $rootState = $root === null ? null : ($statesByComment[$root->id] ?? null);
                $subject = $root === null ? $item : new AnchoredCommentData(
                    comment: $root,
                    anchor: $anchorsByComment[$root->id] ?? null,
                    etag: self::commentTag($root),
                    editedAt: $rootState['editedAt'] ?? null,
                    archivedAt: $rootState['archivedAt'] ?? null,
                    archivedBy: $rootState['archivedBy'] ?? null,
                );

                return match ($filter) {
                    CommentFilterStatus::Resolved => $subject->isResolved(),
                    CommentFilterStatus::Detached => ! $subject->isResolved() && ! $subject->isArchived() && $subject->isDetached(),
                    CommentFilterStatus::Archived => $subject->isArchived(),
                    CommentFilterStatus::Active => $subject->isActive(),
                };
            },
        ));

        return new Page(items: $filtered, nextCursor: $commentPage->nextCursor);
    }

    /** @var list<string> */
    private const array COMMENT_COLUMNS = [
        'id',
        'node_id',
        'parent_id',
        'author_type',
        'author_id',
        'body',
        'anchor',
        'resolved_at',
        'resolved_by',
        'created_at',
        'version',
    ];

    /**
     * @param  list<CommentSnapshot>  $comments
     * @return array<string, CommentSnapshot> Thread roots keyed by reply ID
     */
    private function threadRoots(string $nodeId, array $comments): array
    {
        $known = [];
        $replies = [];
        foreach ($comments as $comment) {
            $known[$comment->id] = $comment;
            if ($comment->parentId !== null) {
                $replies[$comment->id] = $comment->parentId;
            }
        }

        if ($replies === [] || ! $this->lookup->fitsKey($nodeId)) {
            return [];
        }

        $queried = array_fill_keys(array_keys($known), true);
        $roots = [];

        while (true) {
            foreach ($replies as $replyId => $parentId) {
                while (isset($known[$parentId])) {
                    $parent = $known[$parentId];
                    if ($parent->parentId === null) {
                        $roots[$replyId] = $parent;
                        unset($replies[$replyId]);
                        break;
                    }

                    $parentId = $parent->parentId;
                    $replies[$replyId] = $parentId;
                }
            }

            if ($replies === []) {
                break;
            }

            $missingIds = [];
            foreach ($replies as $parentId) {
                if (! isset($queried[$parentId])) {
                    $queried[$parentId] = true;
                    if ($this->lookup->fitsKey($parentId)) {
                        $missingIds[] = $parentId;
                    }
                }
            }

            if ($missingIds === []) {
                break;
            }

            $fetchedAny = false;
            foreach (array_chunk($missingIds, 500) as $chunk) {
                $rows = $this->lookup->connection()
                    ->table($this->lookup->table('node_comments'))
                    ->where('node_id', $nodeId)
                    ->whereIn('id', $chunk)
                    ->get(self::COMMENT_COLUMNS);

                foreach ($rows as $row) {
                    $snapshot = self::rowToCommentSnapshot($row);
                    $known[$snapshot->id] = $snapshot;
                    $fetchedAny = true;
                }
            }

            if (! $fetchedAny) {
                break;
            }
        }

        return $roots;
    }

    public function find(NodeSnapshot|string|int $node, CommentSnapshot|string|int $comment): AnchoredCommentData
    {
        $drive = $this->drive();
        $nodeSnapshot = $drive->nodes()->find($node);
        if (! $this->documentsOptions->comments->enabled || ! $drive->profile()->commentsEnabled()) {
            throw ProfileRestrictionException::forOperation('comments');
        }

        $commentId = self::commentIdOf($comment);
        if (! $this->lookup->fitsKey($nodeSnapshot->id) || ! $this->lookup->fitsKey($commentId)) {
            throw CommentNotFoundException::forNode($nodeSnapshot->id, $commentId);
        }

        $row = $this->lookup->connection()
            ->table($this->lookup->table('node_comments'))
            ->where('id', $commentId)
            ->where('node_id', $nodeSnapshot->id)
            ->first(self::COMMENT_COLUMNS);

        if (! $row instanceof stdClass) {
            throw CommentNotFoundException::forNode($nodeSnapshot->id, $commentId);
        }

        $snapshot = self::rowToCommentSnapshot($row);
        $anchor = $this->anchors->findByComment($snapshot->id);
        $states = $this->anchors->mapStatesByCommentIds([$snapshot->id]);
        $state = $states[$snapshot->id] ?? null;

        return new AnchoredCommentData(
            comment: $snapshot,
            anchor: $anchor,
            etag: self::commentTag($snapshot),
            editedAt: $state['editedAt'] ?? null,
            archivedAt: $state['archivedAt'] ?? null,
            archivedBy: $state['archivedBy'] ?? null,
        );
    }

    private static function rowToCommentSnapshot(stdClass $row): CommentSnapshot
    {
        /** @var int|string|null $rawId */
        $rawId = $row->id ?? null;
        /** @var int|string|null $rawNodeId */
        $rawNodeId = $row->node_id ?? null;
        /** @var int|string|null $rawParentId */
        $rawParentId = $row->parent_id ?? null;
        /** @var int|string|null $rawAuthorId */
        $rawAuthorId = $row->author_id ?? null;
        /** @var int|string|null $rawResolvedBy */
        $rawResolvedBy = $row->resolved_by ?? null;

        $anchor = null;
        $rawAnchor = $row->anchor ?? null;
        if (is_string($rawAnchor) && $rawAnchor !== '') {
            try {
                $decoded = json_decode($rawAnchor, true, 512, JSON_THROW_ON_ERROR);
                if (is_array($decoded)) {
                    $anchor = self::stringKeyMap($decoded);
                }
            } catch (JsonException) {
                $anchor = null;
            }
        } elseif (is_array($rawAnchor)) {
            $anchor = self::stringKeyMap($rawAnchor);
        }

        return new CommentSnapshot(
            id: Identity::stringify($rawId),
            nodeId: Identity::stringify($rawNodeId),
            parentId: $rawParentId !== null ? Identity::stringify($rawParentId) : null,
            authorType: is_string($row->author_type ?? null) ? $row->author_type : '',
            authorId: Identity::stringify($rawAuthorId),
            body: is_string($row->body ?? null) ? $row->body : '',
            anchor: $anchor,
            resolvedAt: self::parseUtcTime($row->resolved_at ?? null),
            resolvedBy: $rawResolvedBy !== null ? Identity::stringify($rawResolvedBy) : null,
            createdAt: self::parseUtcTime($row->created_at ?? null) ?? new DateTimeImmutable('@0'),
            version: is_numeric($row->version ?? null) ? (int) $row->version : 0,
        );
    }

    private static function parseUtcTime(mixed $raw): ?DateTimeImmutable
    {
        if ($raw instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($raw)->setTimezone(new DateTimeZone('UTC'));
        }
        if (is_string($raw) && $raw !== '') {
            return Carbon::parse($raw)->toImmutable()->setTimezone(new DateTimeZone('UTC'));
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $raw
     * @return array<string, mixed>
     */
    private static function stringKeyMap(array $raw): array
    {
        $out = [];
        foreach ($raw as $k => $v) {
            $out[(string) $k] = $v;
        }

        return $out;
    }

    /**
     * Add a root comment (plain or range-anchored) or a threaded reply.
     * Author identity always comes from `$context->actor` (client payload cannot spoof authorship).
     */
    public function add(NodeSnapshot|string|int $node, AddAnchoredCommentInput $input): AnchoredCommentData
    {
        if ($input->parentId !== null && $input->anchor !== null) {
            throw InvalidCommentStateException::replyCannotCarryRangeAnchor();
        }

        if ($input->anchor === null) {
            $drive = $this->drive();
            ContentProtectionGuard::assertWriteAllowed($this->container, $this->context, $drive->nodes()->find($node)->id, 'review.comments.add');
            $created = $this->documents->comments($drive)->add(
                $node,
                new AddCommentInput(
                    body: $input->body,
                    parentId: $input->parentId,
                ),
            );

            return new AnchoredCommentData($created, null, self::commentTag($created));
        }

        $nodeId = self::nodeIdOf($node);
        $anchorInput = $input->anchor;
        $normalizedPayload = $this->selectorValidator->validateAndNormalize($anchorInput);

        $idempotency = new IdempotentWrite(
            codec: new AnchoredCommentReceiptCodec,
            authorizer: new ReviewCommentReplayAuthorizer(
                context: $this->context,
                vaulter: $this->vaulter,
                documentsOptions: $this->documentsOptions,
                verb: ReviewCommentReplayAuthorizer::VERB_ADD,
                nodeId: $nodeId,
            ),
            fingerprint: [
                'node' => $nodeId,
                'body' => $input->body,
                'parent_id' => $input->parentId,
                'anchor' => [
                    'generation' => $anchorInput->generation,
                    'source_position' => $anchorInput->sourcePosition,
                    'schema_version' => $anchorInput->schemaVersion,
                    'block_id' => $anchorInput->blockId,
                    'selector_kind' => $anchorInput->selectorKindName(),
                    'selector_payload' => $normalizedPayload,
                    'quote_text' => $anchorInput->quoteText,
                    'pin_revision_id' => $anchorInput->pinRevisionId,
                ],
            ],
        );

        /** @var AnchoredCommentData $result */
        $result = $this->runner->write(
            new OperationSpec('review.comments.add', new ModuleId('review')),
            $this->context->operation,
            function () use ($node, $input, $anchorInput, $normalizedPayload): AnchoredCommentData {
                $drive = $this->driveWithoutIdempotency();
                $nodeSnapshot = $drive->nodes()->find($node);
                ContentProtectionGuard::assertWriteAllowed($this->container, $this->context, $nodeSnapshot->id, 'review.comments.add');
                $doc = $this->lookup->documentForNode($nodeSnapshot->id);

                if ($anchorInput->generation !== $doc['collab_epoch']) {
                    throw InvalidCommentStateException::staleGeneration($anchorInput->generation, $doc['collab_epoch']);
                }

                $legacyAnchorSummary = [
                    'kind' => $anchorInput->selectorKindName(),
                    'block_id' => $anchorInput->blockId,
                    'generation' => $anchorInput->generation,
                ];

                $comment = $this->documents->comments($drive)->add(
                    $nodeSnapshot->id,
                    new AddCommentInput(
                        body: $input->body,
                        parentId: null,
                        anchor: $legacyAnchorSummary,
                    ),
                );

                // Documents holds the node lock until this operation commits. If a restore won
                // that lock before the add, the refusal rolls back the delegated comment as well.
                $doc = $this->lookup->documentForNode($nodeSnapshot->id);
                if ($anchorInput->generation !== $doc['collab_epoch']) {
                    throw InvalidCommentStateException::staleGeneration($anchorInput->generation, $doc['collab_epoch']);
                }

                $anchorData = $this->anchors->create(
                    tenantId: $doc['tenant_id'],
                    commentId: $comment->id,
                    documentId: $doc['id'],
                    generation: $anchorInput->generation,
                    sourcePosition: $anchorInput->sourcePosition,
                    schemaVersion: $anchorInput->schemaVersion,
                    blockId: $anchorInput->blockId,
                    selectorKind: $anchorInput->selectorKind,
                    selectorPayload: $normalizedPayload,
                    quoteText: $anchorInput->quoteText,
                    anchorState: AnchorState::Attached,
                );

                if ($anchorInput->pinRevisionId !== null && $anchorInput->pinRevisionId !== '') {
                    $drive->extension(RevisionHoldOperations::class)->acquire(
                        $nodeSnapshot->id,
                        $anchorInput->pinRevisionId,
                        new AcquireHoldInput(
                            reason: HoldReason::CommentHistory,
                            ownerType: 'review.comment',
                            ownerRef: $comment->id,
                        ),
                    );
                }

                if ($this->container !== null && $this->container->bound(ReviewEventEmitter::class)) {
                    $this->container->make(ReviewEventEmitter::class)->emit($this->context, ReviewEventType::CommentAnchored, $nodeSnapshot->id, [
                        'comment_id' => $comment->id,
                        'block_id' => $anchorInput->blockId,
                        'generation' => $anchorInput->generation,
                        'selector_kind' => $anchorInput->selectorKindName(),
                    ]);
                }

                return new AnchoredCommentData(
                    comment: $comment,
                    anchor: $anchorData,
                    etag: self::commentTag($comment),
                );
            },
            $idempotency,
        );

        return $result;
    }

    /** Resolve a comment thread with CAS on the comment version. */
    public function resolve(NodeSnapshot|string|int $node, CommentSnapshot|string|int $comment, ?int $expectedVersion = null): AnchoredCommentData
    {
        $nodeId = self::nodeIdOf($node);
        $commentId = self::commentIdOf($comment);
        $authorizer = new ReviewCommentReplayAuthorizer(
            context: $this->context,
            vaulter: $this->vaulter,
            documentsOptions: $this->documentsOptions,
            verb: ReviewCommentReplayAuthorizer::VERB_RESOLVE,
            nodeId: $nodeId,
        );

        $idempotency = new IdempotentWrite(
            codec: new AnchoredCommentReceiptCodec,
            authorizer: $authorizer,
            fingerprint: [
                'node' => $nodeId,
                'comment' => $commentId,
                'expected_version' => $expectedVersion,
            ],
        );

        /** @var AnchoredCommentData $result */
        $result = $this->runner->write(
            new OperationSpec('review.comments.resolve', new ModuleId('review')),
            $this->context->operation,
            function () use ($node, $comment, $expectedVersion, $authorizer): AnchoredCommentData {
                $drive = $this->driveWithoutIdempotency();
                ContentProtectionGuard::assertWriteAllowed($this->container, $this->context, $drive->nodes()->find($node)->id, 'review.comments.resolve');
                $actor = $this->context->actor->ref();
                try {
                    $resolved = $this->documents->comments($drive)->resolve($node, $comment, $expectedVersion);
                } catch (StaleWriteException $stale) {
                    $current = $this->find($node, $comment)->comment;
                    if (! $this->context->actor->isSystem() && $actor->type === $current->authorType && Identity::stringify($actor->id) === $current->authorId) {
                        $authorizer->provedByAuthorship();
                    }
                    throw $stale;
                }
                if (! $this->context->actor->isSystem() && $actor->type === $resolved->authorType && Identity::stringify($actor->id) === $resolved->authorId) {
                    $authorizer->provedByAuthorship();
                }
                $anchor = $this->anchors->findByComment($resolved->id);

                return new AnchoredCommentData($resolved, $anchor, self::commentTag($resolved));
            },
            $idempotency,
        );

        return $result;
    }

    /**
     * Reopen a resolved comment thread with strict CAS (`v_node_comments.version`),
     * clearing `resolved_at`/`resolved_by` and incrementing `version`.
     */
    public function reopen(NodeSnapshot|string|int $node, CommentSnapshot|string|int $comment, ?int $expectedVersion = null): AnchoredCommentData
    {
        $actorRef = $this->context->actor->ref();
        if ($this->context->actor->isSystem() || $actorRef->type === null || $actorRef->id === null) {
            throw MissingActorException::required();
        }

        $nodeId = self::nodeIdOf($node);
        $commentId = self::commentIdOf($comment);
        $authorizer = new ReviewCommentReplayAuthorizer(
            context: $this->context,
            vaulter: $this->vaulter,
            documentsOptions: $this->documentsOptions,
            verb: ReviewCommentReplayAuthorizer::VERB_REOPEN,
            nodeId: $nodeId,
        );

        $idempotency = new IdempotentWrite(
            codec: new AnchoredCommentReceiptCodec,
            authorizer: $authorizer,
            fingerprint: [
                'node' => $nodeId,
                'comment' => $commentId,
                'expected_version' => $expectedVersion,
            ],
        );

        /** @var AnchoredCommentData $result */
        $result = $this->runner->write(
            new OperationSpec('review.comments.reopen', new ModuleId('review')),
            $this->context->operation,
            function () use ($node, $commentId, $expectedVersion, $authorizer, $actorRef): AnchoredCommentData {
                $drive = $this->driveWithoutIdempotency();
                $this->assertMutableCommentsContext($drive);
                ContentProtectionGuard::assertWriteAllowed($this->container, $this->context, $drive->nodes()->find($node)->id, 'review.comments.reopen');

                try {
                    $commentSnapshot = $this->documents->comments($drive)->reopen($node, $commentId, $expectedVersion);
                } catch (StaleWriteException $stale) {
                    $current = $this->find($node, $commentId)->comment;
                    if ($current->authorType === $actorRef->type && $current->authorId === Identity::stringify($actorRef->id)) {
                        $authorizer->provedByAuthorship();
                    }
                    throw $stale;
                }

                $anchor = $this->anchors->findByComment($commentId);

                return new AnchoredCommentData($commentSnapshot, $anchor, self::commentTag($commentSnapshot));
            },
            $idempotency,
        );

        return $result;
    }

    /**
     * Reattach or move a root comment's anchor to a new valid range in the current document generation,
     * with CAS check on `v_document_comment_anchors.version` when an anchor row already exists.
     */
    public function reanchor(
        NodeSnapshot|string|int $node,
        CommentSnapshot|string|int $comment,
        CommentAnchorInput $input,
        ?int $expectedAnchorVersion = null,
        ?bool $expectExistingAnchor = null,
    ): AnchoredCommentData {
        $actorRef = $this->context->actor->ref();
        if ($this->context->actor->isSystem() || $actorRef->type === null || $actorRef->id === null) {
            throw MissingActorException::required();
        }

        $nodeId = self::nodeIdOf($node);
        $commentId = self::commentIdOf($comment);
        $normalizedPayload = $this->selectorValidator->validateAndNormalize($input);

        $authorizer = new ReviewCommentReplayAuthorizer(
            context: $this->context,
            vaulter: $this->vaulter,
            documentsOptions: $this->documentsOptions,
            verb: ReviewCommentReplayAuthorizer::VERB_REANCHOR,
            nodeId: $nodeId,
        );

        $idempotency = new IdempotentWrite(
            codec: new AnchoredCommentReceiptCodec,
            authorizer: $authorizer,
            fingerprint: [
                'node' => $nodeId,
                'comment' => $commentId,
                'expected_anchor_version' => $expectedAnchorVersion,
                ...($expectExistingAnchor === null ? [] : ['expect_existing_anchor' => $expectExistingAnchor]),
                'generation' => $input->generation,
                'source_position' => $input->sourcePosition,
                'schema_version' => $input->schemaVersion,
                'block_id' => $input->blockId,
                'selector_kind' => $input->selectorKindName(),
                'selector_payload' => $normalizedPayload,
                'quote_text' => $input->quoteText,
                'pin_revision_id' => $input->pinRevisionId,
            ],
        );

        /** @var AnchoredCommentData $result */
        $result = $this->runner->write(
            new OperationSpec('review.comments.reanchor', new ModuleId('review')),
            $this->context->operation,
            function () use ($node, $commentId, $input, $normalizedPayload, $expectedAnchorVersion, $expectExistingAnchor, $authorizer, $actorRef): AnchoredCommentData {
                $drive = $this->driveWithoutIdempotency();
                $this->assertMutableCommentsContext($drive);

                $nodeSnapshot = $drive->nodes()->find($node);
                $abilities = $drive->nodes()->abilities($nodeSnapshot->id)->flags;
                if (! ($abilities[Ability::Comment->value] ?? false)) {
                    throw PermissionDeniedException::forAbility(Ability::Comment->value);
                }
                ContentProtectionGuard::assertWriteAllowed($this->container, $this->context, $nodeSnapshot->id, 'review.comments.reanchor');

                if (! $nodeSnapshot->kind->isDocument()) {
                    throw InvalidCommentStateException::targetIsNotDocument();
                }
                $this->documents->in($drive)->lockForRelatedWrite($nodeSnapshot->id);
                $row = $this->lookup->lockCommentRow($nodeSnapshot->id, $commentId);
                if ($row->parent_id !== null) {
                    throw InvalidCommentStateException::replyCannotCarryRangeAnchor();
                }

                $isAuthor = is_string($row->author_type ?? null)
                    && $row->author_type === $actorRef->type
                    && Identity::stringify($row->author_id ?? null) === Identity::stringify($actorRef->id);

                if (! $isAuthor && ! ($abilities[Ability::Edit->value] ?? false)) {
                    throw PermissionDeniedException::forAbility(Ability::Edit->value);
                }

                if ($isAuthor) {
                    $authorizer->provedByAuthorship();
                }

                $doc = $this->lookup->documentForNode($nodeSnapshot->id);
                if ($input->generation !== $doc['collab_epoch']) {
                    throw InvalidCommentStateException::staleGeneration($input->generation, $doc['collab_epoch']);
                }

                $existingAnchor = $this->anchors->findByComment($commentId);
                if ($existingAnchor === null) {
                    if ($expectExistingAnchor === true) {
                        throw StaleWriteException::of('documents.comment', $commentId);
                    }
                    $commentVersion = is_numeric($row->version ?? null) ? (int) $row->version : 0;
                    if ($expectedAnchorVersion !== null && $expectedAnchorVersion !== $commentVersion) {
                        throw StaleWriteException::of('documents.comment', $commentId);
                    }
                } else {
                    if ($expectExistingAnchor === false) {
                        throw StaleWriteException::of(DocumentCommentAnchor::AGGREGATE, $existingAnchor->id);
                    }
                    if ($expectedAnchorVersion !== null && $existingAnchor->version !== $expectedAnchorVersion) {
                        throw StaleWriteException::of(DocumentCommentAnchor::AGGREGATE, $existingAnchor->id);
                    }
                }

                // Manual snapshot selection is exact. Automatic recovery here could
                // silently attach a stale choice to another occurrence of the quote.
                if ($input->selectorKindName() === SelectorKind::SnapshotUtf16->value) {
                    $current = $this->documents->in($drive)->content($nodeSnapshot->id);
                    $text = (new SnapshotAnchorResolver)->findBlockTextById($current->content->toArray(), $input->blockId);
                    $from = $normalizedPayload['from_utf16'];
                    $to = $normalizedPayload['to_utf16'];
                    if ($text === null || ! is_int($from) || ! is_int($to) || $to > SnapshotAnchorResolver::utf16Length($text)
                        || $to - $from !== SnapshotAnchorResolver::utf16Length($input->quoteText)
                        || SnapshotAnchorResolver::utf16Substr($text, $from, $to - $from) !== $input->quoteText) {
                        throw StaleWriteException::of('documents.comment', $commentId);
                    }
                }

                if ($existingAnchor === null) {
                    $anchor = $this->anchors->create(
                        tenantId: $doc['tenant_id'],
                        commentId: $commentId,
                        documentId: $doc['id'],
                        generation: $input->generation,
                        sourcePosition: $input->sourcePosition,
                        schemaVersion: $input->schemaVersion,
                        blockId: $input->blockId,
                        selectorKind: $input->selectorKind,
                        selectorPayload: $normalizedPayload,
                        quoteText: $input->quoteText,
                        anchorState: AnchorState::Attached,
                    );
                } else {
                    $anchor = $this->anchors->updateWithCas(
                        commentId: $commentId,
                        documentId: $doc['id'],
                        generation: $input->generation,
                        sourcePosition: $input->sourcePosition,
                        schemaVersion: $input->schemaVersion,
                        blockId: $input->blockId,
                        selectorKind: $input->selectorKind,
                        selectorPayload: $normalizedPayload,
                        quoteText: $input->quoteText,
                        anchorState: AnchorState::Attached,
                        expectedVersion: $expectedAnchorVersion,
                    );
                }

                if ($input->pinRevisionId !== null && $input->pinRevisionId !== '') {
                    $drive->extension(RevisionHoldOperations::class)->acquire(
                        $nodeSnapshot->id,
                        $input->pinRevisionId,
                        new AcquireHoldInput(
                            reason: HoldReason::CommentHistory,
                            ownerType: 'review.comment',
                            ownerRef: $commentId,
                        ),
                    );
                }

                if ($this->container !== null && $this->container->bound(ReviewEventEmitter::class)) {
                    $this->container->make(ReviewEventEmitter::class)->emit($this->context, ReviewEventType::CommentReanchored, $nodeSnapshot->id, [
                        'comment_id' => $commentId,
                        'block_id' => $anchor->blockId,
                        'generation' => $anchor->generation,
                        'selector_kind' => $anchor->selectorKindName(),
                        'anchor_version' => $anchor->version,
                    ]);
                }

                $commentSnapshot = $this->find($nodeSnapshot->id, $commentId)->comment;

                return new AnchoredCommentData($commentSnapshot, $anchor, self::commentTag($commentSnapshot));
            },
            $idempotency,
        );

        return $result;
    }

    /**
     * Reconcile attached `snapshot_utf16` anchors of the current generation after a snapshot edit
     * (`$oldDoc -> $newDoc` when both supplied, else stateless remap).
     *
     * @param  array<string, mixed>  $newDoc
     * @param  array<string, mixed>|null  $oldDoc
     * @return list<CommentAnchorData> updated anchors
     */
    public function reconcileSnapshot(
        NodeSnapshot|string|int $node,
        array $newDoc,
        ?array $oldDoc = null,
        ?int $generation = null,
    ): array {
        /** @var list<CommentAnchorData> $updated */
        $updated = $this->runner->write(
            new OperationSpec('review.comments.reconcile_snapshot', new ModuleId('review')),
            $this->context->operation,
            function () use ($node, $newDoc, $oldDoc, $generation): array {
                $drive = $this->driveWithoutIdempotency();
                $this->assertMutableCommentsContext($drive);

                $nodeSnapshot = $drive->nodes()->find($node);
                $abilities = $drive->nodes()->abilities($nodeSnapshot->id)->flags;
                if (! ($abilities[Ability::Edit->value] ?? false)) {
                    throw PermissionDeniedException::forAbility(Ability::Edit->value);
                }
                ContentProtectionGuard::assertWriteAllowed($this->container, $this->context, $nodeSnapshot->id, 'review.comments.reconcile_snapshot');

                if (! $nodeSnapshot->kind->isDocument()) {
                    throw InvalidCommentStateException::targetIsNotDocument();
                }
                $this->documents->in($drive)->lockForRelatedWrite($nodeSnapshot->id);
                $doc = $this->lookup->documentForNode($nodeSnapshot->id);

                return $this->snapshotReconciler->reconcile($doc['id'], $generation ?? $doc['collab_epoch'], $newDoc, $oldDoc);
            },
        );

        return $updated;
    }

    /** Delete a comment thread (cascade deletes any range anchor row via FK). */
    public function delete(NodeSnapshot|string|int $node, CommentSnapshot|string|int $comment, ?int $expectedVersion = null): void
    {
        // Note: deleting delegates to documents' idempotent comment deletion when not wrapped,
        // or runs cleanly under `review.comments.delete` for HTTP idempotency tracking.
        $nodeId = self::nodeIdOf($node);
        $commentId = self::commentIdOf($comment);
        if ($this->context->operation->idempotencyKey === null) {
            $drive = $this->drive();
            ContentProtectionGuard::assertWriteAllowed($this->container, $this->context, $drive->nodes()->find($node)->id, 'review.comments.delete');
            $this->documents->comments($drive)->delete($node, $comment, $expectedVersion);

            return;
        }

        $authorizer = new ReviewCommentReplayAuthorizer(
            context: $this->context,
            vaulter: $this->vaulter,
            documentsOptions: $this->documentsOptions,
            verb: ReviewCommentReplayAuthorizer::VERB_ADD,
            nodeId: $nodeId,
        );

        $idempotency = new IdempotentWrite(
            codec: new RevisionPinReceiptCodec($nodeId),
            authorizer: $authorizer,
            fingerprint: [
                'node' => $nodeId,
                'comment' => $commentId,
                'expected_version' => $expectedVersion,
            ],
        );

        $this->runner->write(
            new OperationSpec('review.comments.delete', new ModuleId('review')),
            $this->context->operation,
            function () use ($node, $comment, $expectedVersion): bool {
                $drive = $this->driveWithoutIdempotency();
                ContentProtectionGuard::assertWriteAllowed($this->container, $this->context, $drive->nodes()->find($node)->id, 'review.comments.delete');
                $this->documents->comments($drive)->delete($node, $comment, $expectedVersion);

                return true;
            },
            $idempotency,
        );
    }

    /** Edit a comment's body (author-only) with CAS on the comment version. */
    public function edit(
        NodeSnapshot|string|int $node,
        CommentSnapshot|string|int $comment,
        string $body,
        ?int $expectedVersion = null,
    ): AnchoredCommentData {
        $nodeId = self::nodeIdOf($node);
        $commentId = self::commentIdOf($comment);
        $trimmed = trim($body);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Comment body must not be empty.');
        }

        $authorizer = new ReviewCommentReplayAuthorizer(
            context: $this->context,
            vaulter: $this->vaulter,
            documentsOptions: $this->documentsOptions,
            verb: ReviewCommentReplayAuthorizer::VERB_EDIT,
            nodeId: $nodeId,
        );

        $idempotency = new IdempotentWrite(
            codec: new AnchoredCommentReceiptCodec,
            authorizer: $authorizer,
            fingerprint: [
                'node' => $nodeId,
                'comment' => $commentId,
                'body' => $trimmed,
                'expected_version' => $expectedVersion,
            ],
        );

        /** @var AnchoredCommentData $result */
        $result = $this->runner->write(
            new OperationSpec('review.comments.edit', new ModuleId('review')),
            $this->context->operation,
            function () use ($node, $comment, $trimmed, $expectedVersion, $authorizer): AnchoredCommentData {
                $drive = $this->driveWithoutIdempotency();
                $this->assertMutableCommentsContext($drive);

                $existing = $this->find($node, $comment);
                $abilities = $drive->nodes()->abilities($existing->comment->nodeId)->flags;
                if (($abilities[Ability::Comment->value] ?? false) !== true) {
                    throw PermissionDeniedException::forAbility(Ability::Comment->value);
                }
                $actor = $this->context->actor->ref();
                if (! $this->context->actor->isSystem() && ($actor->type !== $existing->comment->authorType || Identity::stringify($actor->id) !== $existing->comment->authorId)) {
                    throw PermissionDeniedException::forAction('comment.edit');
                }
                $authorizer->provedByAuthorship();
                ContentProtectionGuard::assertWriteAllowed($this->container, $this->context, $existing->comment->nodeId, 'review.comments.edit');

                $targetVersion = $expectedVersion ?? $existing->comment->version;
                $updated = $this->lookup->connection()
                    ->table($this->lookup->table('node_comments'))
                    ->where('id', $existing->comment->id)
                    ->where('node_id', $existing->comment->nodeId)
                    ->where('version', $targetVersion)
                    ->update([
                        'body' => $trimmed,
                        'version' => $targetVersion + 1,
                    ]);

                if ($updated === 0) {
                    throw StaleWriteException::of('documents.comment', $existing->comment->id);
                }

                $this->anchors->upsertCommentState(
                    tenantId: $drive->snapshot()->tenantId ?? '',
                    commentId: $existing->comment->id,
                    editedAt: CarbonImmutable::now(),
                    touchEditedAt: true,
                );

                return $this->find($node, $comment);
            },
            $idempotency,
        );

        return $result;
    }

    /** Archive or unarchive a comment discussion with CAS on the comment version. */
    public function archive(
        NodeSnapshot|string|int $node,
        CommentSnapshot|string|int $comment,
        bool $archived = true,
        ?int $expectedVersion = null,
    ): AnchoredCommentData {
        $nodeId = self::nodeIdOf($node);
        $commentId = self::commentIdOf($comment);
        $authorizer = new ReviewCommentReplayAuthorizer(
            context: $this->context,
            vaulter: $this->vaulter,
            documentsOptions: $this->documentsOptions,
            verb: ReviewCommentReplayAuthorizer::VERB_ARCHIVE,
            nodeId: $nodeId,
        );

        $idempotency = new IdempotentWrite(
            codec: new AnchoredCommentReceiptCodec,
            authorizer: $authorizer,
            fingerprint: [
                'node' => $nodeId,
                'comment' => $commentId,
                'archived' => $archived,
                'expected_version' => $expectedVersion,
            ],
        );

        /** @var AnchoredCommentData $result */
        $result = $this->runner->write(
            new OperationSpec('review.comments.archive', new ModuleId('review')),
            $this->context->operation,
            function () use ($node, $comment, $archived, $expectedVersion): AnchoredCommentData {
                $drive = $this->driveWithoutIdempotency();
                $this->assertMutableCommentsContext($drive);

                $existing = $this->find($node, $comment);
                $abilities = $drive->nodes()->abilities($existing->comment->nodeId)->flags;
                if (($abilities[Ability::Comment->value] ?? false) !== true) {
                    throw PermissionDeniedException::forAbility(Ability::Comment->value);
                }
                $actor = $this->context->actor->ref();
                $isAuthor = ! $this->context->actor->isSystem()
                    && $actor->type === $existing->comment->authorType
                    && Identity::stringify($actor->id) === $existing->comment->authorId;
                if (! $isAuthor && ($abilities[Ability::Edit->value] ?? false) !== true) {
                    throw PermissionDeniedException::forAbility(Ability::Edit->value);
                }
                ContentProtectionGuard::assertWriteAllowed($this->container, $this->context, $existing->comment->nodeId, 'review.comments.archive');

                $targetVersion = $expectedVersion ?? $existing->comment->version;
                $updated = $this->lookup->connection()
                    ->table($this->lookup->table('node_comments'))
                    ->where('id', $existing->comment->id)
                    ->where('node_id', $existing->comment->nodeId)
                    ->where('version', $targetVersion)
                    ->update([
                        'version' => $targetVersion + 1,
                    ]);

                if ($updated === 0) {
                    throw StaleWriteException::of('documents.comment', $existing->comment->id);
                }

                $this->anchors->upsertCommentState(
                    tenantId: $drive->snapshot()->tenantId ?? '',
                    commentId: $existing->comment->id,
                    archivedAt: $archived ? CarbonImmutable::now() : null,
                    archivedBy: $archived ? Identity::stringify($actor->id) : null,
                    touchArchived: true,
                );

                return $this->find($node, $comment);
            },
            $idempotency,
        );

        return $result;
    }

    public static function commentTag(CommentSnapshot $comment): string
    {
        return ReviewTags::comment($comment->id, $comment->version);
    }

    private function assertMutableCommentsContext(DriveHandle $drive): void
    {
        if ($drive->snapshot()->status !== DriveStatus::Active) {
            throw DriveArchivedException::forDrive($drive->snapshot()->id);
        }

        if (! $this->documentsOptions->comments->enabled || ! $drive->profile()->commentsEnabled()) {
            throw ProfileRestrictionException::forOperation('comments');
        }
    }

    private function drive(): DriveHandle
    {
        return ReviewDriveHandle::fromContext($this->vaulter, $this->context, withIdempotency: true);
    }

    private function driveWithoutIdempotency(): DriveHandle
    {
        return ReviewDriveHandle::fromContext($this->vaulter, $this->context, withIdempotency: false);
    }

    private static function nodeIdOf(NodeSnapshot|string|int $node): string
    {
        return $node instanceof NodeSnapshot ? $node->id : (string) $node;
    }

    private static function commentIdOf(CommentSnapshot|string|int $comment): string
    {
        return $comment instanceof CommentSnapshot ? $comment->id : (string) $comment;
    }
}

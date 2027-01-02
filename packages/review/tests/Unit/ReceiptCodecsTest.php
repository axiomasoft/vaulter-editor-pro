<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Vaulter\Documents\Data\Snapshots\CommentSnapshot;
use Vaulter\EditorPro\Review\Data\AnchoredCommentData;
use Vaulter\EditorPro\Review\Data\CommentAnchorData;
use Vaulter\EditorPro\Review\Data\RevisionApprovalData;
use Vaulter\EditorPro\Review\Data\RevisionHoldData;
use Vaulter\EditorPro\Review\Data\RevisionPinData;
use Vaulter\EditorPro\Review\Data\TextSuggestion;
use Vaulter\EditorPro\Review\Enums\AnchorState;
use Vaulter\EditorPro\Review\Enums\ApprovalState;
use Vaulter\EditorPro\Review\Enums\CommentMutationVerb;
use Vaulter\EditorPro\Review\Enums\HoldReason;
use Vaulter\EditorPro\Review\Enums\PinReason;
use Vaulter\EditorPro\Review\Enums\SelectorKind;
use Vaulter\EditorPro\Review\Idempotency\AnchoredCommentReceiptCodec;
use Vaulter\EditorPro\Review\Idempotency\ReviewCommentReplayAuthorizer;
use Vaulter\EditorPro\Review\Idempotency\RevisionApprovalReceiptCodec;
use Vaulter\EditorPro\Review\Idempotency\RevisionHoldReceiptCodec;
use Vaulter\EditorPro\Review\Idempotency\RevisionPinReceiptCodec;
use Vaulter\EditorPro\Review\Idempotency\SuggestionReceiptCodec;

it('round-trips all review receipt codecs and rejects unsupported versions', function (): void {
    $now = CarbonImmutable::parse('2027-01-01T10:00:00.123456+00:00')->toDateTimeImmutable();

    $pinCodec = new RevisionPinReceiptCodec('node-1');
    $pin = new RevisionPinData('rev-1', 'doc-1', PinReason::ManualVersion, 1, 2, 'user:1', $now);
    expect($pinCodec->decode($pinCodec->encode($pin), 1)->revisionId)->toBe('rev-1')
        ->and($pinCodec->decode($pinCodec->encode(true), 1))->toBeTrue();
    expect(fn (): RevisionPinData|bool => $pinCodec->decode([], 2))->toThrow(LogicException::class);

    $holdCodec = new RevisionHoldReceiptCodec('node-1');
    $hold = new RevisionHoldData('hold-1', 'doc-1', 'rev-1', HoldReason::ApprovalAssignment, 'workflow', 'wf-1', 1, 2, null, 'user:1', $now);
    expect($holdCodec->decode($holdCodec->encode($hold), 1)->id)->toBe('hold-1')
        ->and($holdCodec->decode($holdCodec->encode(false), 1))->toBeFalse();
    expect(fn (): RevisionHoldData|bool => $holdCodec->decode([], 2))->toThrow(LogicException::class);

    $approvalCodec = new RevisionApprovalReceiptCodec('node-1');
    $approval = new RevisionApprovalData(
        id: 'app-1',
        documentId: 'doc-1',
        revisionId: 'rev-1',
        holdId: 'hold-1',
        externalSystem: 'bpm',
        externalAssignmentId: 'asg-1',
        anchorBlockId: null,
        anchorCommentId: null,
        state: ApprovalState::Pending,
        sourceVersion: 1,
        eventHash: str_repeat('a', 64),
        requestedBySubject: 'user:1',
        assigneeSubject: 'user:2',
        dueAt: null,
        decidedBySubject: null,
        decidedAt: null,
        decisionNote: null,
        snapshotDigest: str_repeat('b', 64),
        createdAt: $now,
        updatedAt: $now,
    );
    expect($approvalCodec->decode($approvalCodec->encode($approval), 1)->state)->toBe(ApprovalState::Pending);
    expect(fn (): RevisionApprovalData => $approvalCodec->decode([], 2))->toThrow(LogicException::class);

    $commentCodec = new AnchoredCommentReceiptCodec;
    $comment = new AnchoredCommentData(
        comment: new CommentSnapshot('c-1', 'node-1', null, 'user', '1', 'Hello', null, null, null, $now, 1),
        anchor: new CommentAnchorData('a-1', 'c-1', 'doc-1', 1, 2, 1, 'b-1', SelectorKind::SnapshotUtf16, ['exact' => 'Hi'], 'Hi', AnchorState::Attached, 1, 'etag-a', $now, $now),
        etag: 'etag-1',
    );
    $decodedComment = $commentCodec->decode($commentCodec->encode($comment), 1);
    expect($decodedComment->comment->body)->toBe('Hello')
        ->and($decodedComment->anchor?->selectorKind)->toBe(SelectorKind::SnapshotUtf16);
    expect(fn (): AnchoredCommentData => $commentCodec->decode([], 2))->toThrow(LogicException::class);

    $suggestionCodec = new SuggestionReceiptCodec('node-1');
    $suggestion = new TextSuggestion(
        id: 's-1',
        groupId: 'g-1',
        proposalId: null,
        documentId: 'doc-1',
        generation: 1,
        basePosition: 2,
        schemaVersion: 1,
        authorSubject: 'user:1',
        kind: 'replace_text',
        targetBlockId: 'b-1',
        from: 0,
        to: 2,
        parentId: null,
        conflicted: false,
        before: 'hi',
        after: 'hello',
        state: 'pending',
        version: 1,
        receiptId: null,
        decidedBySubject: null,
        decidedAt: $now,
        targetSelector: ['block' => 'b-1'],
        payload: ['text' => 'hello'],
    );
    $decodedSuggestion = $suggestionCodec->decode($suggestionCodec->encode($suggestion), 1);
    expect($decodedSuggestion)->toBeInstanceOf(TextSuggestion::class)
        ->and($decodedSuggestion->after)->toBe('hello');
    expect(fn (): TextSuggestion|array => $suggestionCodec->decode([], 2))->toThrow(LogicException::class);
});

it('keeps CommentMutationVerb enum aligned with legacy VERB_* constants', function (): void {
    expect(ReviewCommentReplayAuthorizer::VERB_ADD)->toBe(CommentMutationVerb::Add->value)
        ->and(ReviewCommentReplayAuthorizer::VERB_EDIT)->toBe(CommentMutationVerb::Edit->value)
        ->and(ReviewCommentReplayAuthorizer::VERB_ARCHIVE)->toBe(CommentMutationVerb::Archive->value)
        ->and(ReviewCommentReplayAuthorizer::VERB_RESOLVE)->toBe(CommentMutationVerb::Resolve->value)
        ->and(ReviewCommentReplayAuthorizer::VERB_REOPEN)->toBe(CommentMutationVerb::Reopen->value)
        ->and(ReviewCommentReplayAuthorizer::VERB_REANCHOR)->toBe(CommentMutationVerb::Reanchor->value)
        ->and(CommentMutationVerb::cases())->toHaveCount(6);
});

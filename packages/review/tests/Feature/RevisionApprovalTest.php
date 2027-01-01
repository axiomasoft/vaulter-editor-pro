<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Enums\Access\GrantScope;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Review\Data\BindRevisionApprovalInput;
use Vaulter\EditorPro\Review\Data\RecordApprovalOutcomeInput;
use Vaulter\EditorPro\Review\Data\TextSuggestionInput;
use Vaulter\EditorPro\Review\Enums\ApprovalState;
use Vaulter\EditorPro\Review\Enums\HoldReason;
use Vaulter\EditorPro\Review\Enums\ReviewEventType;
use Vaulter\EditorPro\Review\Exceptions\InvalidAnchorSelectorException;
use Vaulter\EditorPro\Review\Exceptions\RevisionApprovalConflictException;
use Vaulter\EditorPro\Review\ReviewManager;
use Vaulter\EditorPro\Review\Tests\WithApprovalHttp;

function approvalDocContent(string $text, string $blockId = 'blk_approval'): array
{
    return [
        'type' => 'doc',
        'content' => [
            [
                'type' => 'paragraph',
                'attrs' => ['blockId' => $blockId],
                'content' => [
                    ['type' => 'text', 'text' => $text],
                ],
            ],
        ],
    ];
}

uses(WithApprovalHttp::class);

it('binds external revision approvals with holds and companion source digests, enforces monotonic terminal transitions, ACLs, and outbox events', function (): void {
    $owner = AccessTestHelpers::user(1);
    $reader = AccessTestHelpers::user(2);
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);

    $ownerDrive = app(Vaulter::class)->drive($storage)->actingAs($owner);
    $docs = app(DocumentsManager::class)->in($ownerDrive);
    $review = app(ReviewManager::class);

    $doc = $docs->create('approval-contract', 'vaulter/rich-text', approvalDocContent('Total quarterly revenue is 12000'));
    $readerGrant = AccessTestHelpers::grant($doc, RoleRegistry::READER, scope: GrantScope::Item, subjectId: 2);
    $rev1 = $docs->snapshot($doc, 'Approval v1', keepForever: false);
    $rev2 = $docs->snapshot($doc, 'Approval v2', keepForever: false);

    $valueSha = hash('sha256', 'revenue-cell-b4-12000');
    $bindPayload = [
        'external_system' => 'approval-hub',
        'external_assignment_id' => 'assign-42',
        'assignee_subject' => AccessTestHelpers::user(20)->getMorphClass().':20',
        'anchor_block_id' => 'blk_approval',
        'source_version' => 1,
        'sources' => [
            [
                'source_kind' => 'sheets.cell',
                'source_node_id' => '999',
                'source_revision_id' => 'rev-s-1',
                'source_selector' => ['sheet' => 'Summary', 'cell' => 'B4'],
                'resolved_value' => ['formatted' => '12000'],
                'value_sha256' => $valueSha,
            ],
        ],
    ];

    $this->actingAs($owner);
    $bound = $this->withHeaders(['Idempotency-Key' => 'bind-approval-1'])
        ->postJson("api/vaulter/v1/review/documents/{$doc->id}/revisions/{$rev1->id}/approvals", $bindPayload)
        ->assertCreated()
        ->assertJsonPath('data.state', ApprovalState::Pending->value)
        ->assertJsonPath('data.sources.0.value_sha256', $valueSha)
        ->assertJsonPath('data.sources.0.source_kind', 'sheets.cell');

    $approvalId = (string) $bound->json('data.id');
    $holdId = (string) $bound->json('data.hold_id');
    $digest = (string) $bound->json('data.snapshot_digest');
    expect($approvalId)->not->toBe('')
        ->and($holdId)->not->toBe('')
        ->and($digest)->toHaveLength(64);

    // Hold for approval_assignment was acquired on the bound revision.
    $holds = $review->holds($ownerDrive)->list($doc);
    expect($holds)->toHaveCount(1)
        ->and($holds[0]->id)->toBe($holdId)
        ->and($holds[0]->holdReason)->toBe(HoldReason::ApprovalAssignment);

    // Exact idempotent replay returns identical binding.
    $this->withHeaders(['Idempotency-Key' => 'bind-approval-1'])
        ->postJson("api/vaulter/v1/review/documents/{$doc->id}/revisions/{$rev1->id}/approvals", $bindPayload)
        ->assertCreated()
        ->assertJsonPath('data.id', $approvalId);

    $this->withHeaders(['Idempotency-Key' => 'bind-retry'])
        ->postJson("api/vaulter/v1/review/documents/{$doc->id}/revisions/{$rev1->id}/approvals", $bindPayload)
        ->assertCreated()->assertJsonPath('data.id', $approvalId);
    expect($review->holds($ownerDrive)->list($doc))->toHaveCount(1);

    // Different key with same assignment + conflicting revision/payload fails 409.
    $conflictPayload = $bindPayload;
    $conflictPayload['assignee_subject'] = 'user:99';
    $this->withHeaders(['Idempotency-Key' => 'bind-approval-conflict'])
        ->postJson("api/vaulter/v1/review/documents/{$doc->id}/revisions/{$rev2->id}/approvals", $conflictPayload)
        ->assertConflict()
        ->assertJsonPath('code', 'revision_approval_conflict');

    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::WRITER, subjectId: 20);
    $this->actingAs(AccessTestHelpers::user(20));

    // Confirm the assignment while still pending (source_version = 2).
    $pendingHash = hash('sha256', 'event-pending-2');
    $pendingPayload = [
        'state' => ApprovalState::Pending->value,
        'source_version' => 2,
        'event_hash' => $pendingHash,
        'assignee_subject' => AccessTestHelpers::user(20)->getMorphClass().':20',
        'decision_note' => 'Received by CFO',
    ];
    $this->withHeaders(['Idempotency-Key' => 'outcome-v2'])
        ->postJson("api/vaulter/v1/review/documents/{$doc->id}/approvals/{$approvalId}/outcome", $pendingPayload)
        ->assertOk()
        ->assertJsonPath('data.source_version', 2)
        ->assertJsonPath('data.assignee_subject', AccessTestHelpers::user(20)->getMorphClass().':20');

    // Duplicate delivery of the same (source_version, event_hash) under a different Idempotency-Key is idempotent.
    $this->withHeaders(['Idempotency-Key' => 'outcome-v2-dup'])
        ->postJson("api/vaulter/v1/review/documents/{$doc->id}/approvals/{$approvalId}/outcome", $pendingPayload)
        ->assertOk()
        ->assertJsonPath('data.source_version', 2);

    // Stale source_version <= current is rejected with 409.
    $this->withHeaders(['Idempotency-Key' => 'outcome-stale'])
        ->postJson("api/vaulter/v1/review/documents/{$doc->id}/approvals/{$approvalId}/outcome", [
            'state' => ApprovalState::Approved->value,
            'source_version' => 1,
            'event_hash' => hash('sha256', 'stale-event'),
        ])
        ->assertConflict()
        ->assertJsonPath('code', 'revision_approval_conflict');

    // Terminal outcome approved (source_version = 3).
    $outcomeUrl = "api/vaulter/v1/review/documents/{$doc->id}/approvals/{$approvalId}/outcome";
    $accepted = [
        'state' => 'approved',
        'source_version' => 3,
        'event_hash' => hash('sha256', 'event-approved-3'),
        'decision_note' => 'Signed off',
    ];
    $this->withHeaders(['Idempotency-Key' => 'outcome-approved'])
        ->postJson($outcomeUrl, $accepted)->assertOk()
        ->assertJsonPath('data.state', ApprovalState::Approved->value)
        ->assertJsonPath('data.decision_note', 'Signed off');
    $this->withHeaders(['Idempotency-Key' => 'approved-again'])
        ->postJson($outcomeUrl, $accepted)->assertOk()->assertJsonPath('data.state', 'approved');
    $outbox = DB::table(app(DatabaseOptions::class)->table('outbox'));
    expect((clone $outbox)->where('type', ReviewEventType::ApprovalBound->value)->count())->toBe(1)
        ->and((clone $outbox)->where('type', ReviewEventType::ApprovalDecided->value)->count())->toBe(2);

    foreach (['state' => 'rejected', 'decision_note' => 'Changed'] as $field => $value) {
        $this->withHeaders(['Idempotency-Key' => 'changed-'.$field])
            ->postJson($outcomeUrl, [...$accepted, $field => $value])
            ->assertConflict()->assertJsonPath('code', 'revision_approval_conflict');
    }

    // Subsequent outcome transition after terminal state fails with 409 even with higher source_version.
    $this->withHeaders(['Idempotency-Key' => 'outcome-post-terminal'])
        ->postJson("api/vaulter/v1/review/documents/{$doc->id}/approvals/{$approvalId}/outcome", [
            'state' => ApprovalState::Rejected->value,
            'source_version' => 4,
            'event_hash' => hash('sha256', 'event-rejected-4'),
        ])
        ->assertConflict()
        ->assertJsonPath('code', 'revision_approval_conflict');

    // Reader can list approvals; once View is revoked, GET returns 404.
    $this->actingAs($reader);
    $this->getJson("api/vaulter/v1/review/documents/{$doc->id}/approvals")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.state', ApprovalState::Approved->value)
        ->assertJsonPath('data.0.revision_id', (string) $rev1->id)
        ->assertJsonPath('data.0.snapshot_digest', $digest)
        ->assertJsonPath('data.0.assignee_subject', AccessTestHelpers::user(20)->getMorphClass().':20')
        ->assertJsonPath('data.0.decision_note', 'Signed off');

    $ownerDrive->access()->revoke($doc->id, $readerGrant->id);
    $this->getJson("api/vaulter/v1/review/documents/{$doc->id}/approvals")
        ->assertNotFound()
        ->assertJsonPath('code', 'node_not_found');

    // Accept one suggestion to also verify review.suggestion.decided is emitted to outbox.
    $suggestion = $review->suggestions($ownerDrive)->save($doc->id, new TextSuggestionInput(
        id: (string) Str::uuid7(),
        groupId: (string) Str::uuid7(),
        generation: 0,
        basePosition: 1,
        schemaVersion: 2,
        targetBlockId: 'blk_approval',
        from: 27,
        to: 32,
        before: '12000',
        after: '12500',
    ));
    $review->suggestions($ownerDrive)->accept($doc->id, $suggestion->id, 0, $suggestion->version);

    $outboxTypes = DB::table(app(DatabaseOptions::class)->table('outbox'))->pluck('type')->all();
    expect($outboxTypes)->toContain(
        ReviewEventType::HoldAcquired->value,
        ReviewEventType::ApprovalBound->value,
        ReviewEventType::ApprovalDecided->value,
        ReviewEventType::SuggestionDecided->value,
    );
});

it('keeps a cancelled assignment closed when a late approval arrives', function (): void {
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);
    $owner = AccessTestHelpers::user(1);
    $drive = app(Vaulter::class)->drive($storage)->actingAs($owner);
    $docs = app(DocumentsManager::class)->in($drive);
    $node = $docs->create('Withdrawn');
    $revision = $docs->snapshot($node, 'For approval');
    $this->actingAs($owner);
    $base = "api/vaulter/v1/review/documents/{$node->id}";
    $id = $this->postJson($base.'/revisions/'.$revision->id.'/approvals', [
        'external_system' => 'workflows',
        'external_assignment_id' => 'withdrawn-1',
        'assignee_subject' => AccessTestHelpers::user(3)->getMorphClass().':3',
    ], ['Idempotency-Key' => 'bind-withdrawn'])->assertCreated()->json('data.id');
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::WRITER, subjectId: 3);
    $this->actingAs(AccessTestHelpers::user(3));
    $url = $base.'/approvals/'.$id.'/outcome';
    $this->postJson($url, [
        'state' => 'cancelled',
        'source_version' => 2,
        'event_hash' => hash('sha256', 'withdrawn-1:2:cancelled'),
    ], ['Idempotency-Key' => 'withdraw'])->assertOk()->assertJsonPath('data.state', 'cancelled');
    $this->postJson($url, [
        'state' => 'approved',
        'source_version' => 3,
        'event_hash' => hash('sha256', 'withdrawn-1:3:approved'),
    ], ['Idempotency-Key' => 'late'])->assertConflict()->assertJsonPath('code', 'revision_approval_conflict');
    $this->getJson($base.'/approvals')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.state', 'cancelled')
        ->assertJsonPath('data.0.source_version', 2);
});

it('reserves direct approval hold release for system actors', function (): void {
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);
    $drive = app(Vaulter::class)->drive($storage)->actingAs(AccessTestHelpers::user(1));
    $docs = app(DocumentsManager::class)->in($drive);
    $node = $docs->create('Protected assignment');
    $revision = $docs->snapshot($node, 'For approval');
    $review = app(ReviewManager::class);
    $approval = $review->approvals($drive)->bind($node, $revision, new BindRevisionApprovalInput('workflow', 'A', 'user:2'));
    $holds = $review->holds($drive);

    expect(fn () => $holds->release($node, $approval->holdId, true))
        ->toThrow(function (InvalidAnchorSelectorException $exception): void {
            expect($exception->problemDetails()['reason'])->toBe('invalid_owner_type');
        });
    expect($holds->list($node)[0]->id)->toBe($approval->holdId);

    $system = app(Vaulter::class)->drive($storage)->asSystem('workflow');
    expect($review->holds($system)->release($node, $approval->holdId))->toBeTrue()
        ->and($holds->list($node))->toBe([]);
});

it('requires a terminal decision and decision authority to release assignment retention', function (bool $system): void {
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::WRITER, subjectId: 2);
    $owner = app(Vaulter::class)->drive($storage)->actingAs(AccessTestHelpers::user(1));
    $assignee = AccessTestHelpers::user(2);
    $docs = app(DocumentsManager::class)->in($owner);
    $node = $docs->create('Decision retention');
    $revision = $docs->snapshot($node, 'For approval');
    $review = app(ReviewManager::class);
    $requester = $review->approvals($owner);
    $approval = $requester->bind($node, $revision, new BindRevisionApprovalInput('workflow', 'A', $assignee->getMorphClass().':2'));
    $drive = app(Vaulter::class)->drive($storage);
    $decider = $review->approvals($system ? $drive->asSystem('workflow') : $drive->actingAs($assignee));

    expect(fn () => $decider->releaseRetention($node, $approval->id))->toThrow(RevisionApprovalConflictException::class);
    $decider->recordOutcome($node, $approval->id, new RecordApprovalOutcomeInput(
        ApprovalState::Approved, 2, hash('sha256', 'approved'),
    ));
    expect(fn () => $requester->releaseRetention($node, $approval->id))->toThrow(PermissionDeniedException::class);
    expect($review->holds($owner)->list($node)[0]->id)->toBe($approval->holdId);

    $released = $decider->releaseRetention($node, $approval->id, 'Evidence window ended');
    expect($released->state)->toBe(ApprovalState::Approved)
        ->and($review->holds($owner)->list($node))->toBe([])
        ->and($decider->releaseRetention($node, $approval->id)->id)->toBe($approval->id)
        ->and(DB::table(app(DatabaseOptions::class)->table('outbox'))->where('type', ReviewEventType::HoldReleased->value)->count())->toBe(1);
})->with(['assignee' => false, 'system' => true]);

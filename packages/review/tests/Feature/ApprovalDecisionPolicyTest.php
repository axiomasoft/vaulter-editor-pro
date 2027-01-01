<?php

declare(strict_types=1);

use DateTimeImmutable;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Route;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Review\Approvals\DefaultApprovalDecisionPolicy;
use Vaulter\EditorPro\Review\Data\BindRevisionApprovalInput;
use Vaulter\EditorPro\Review\Data\RecordApprovalOutcomeInput;
use Vaulter\EditorPro\Review\Data\RevisionApprovalData;
use Vaulter\EditorPro\Review\Enums\ApprovalState;
use Vaulter\EditorPro\Review\ReviewManager;
use Vaulter\Operations\OperationContext;
use Vaulter\ValueObjects\Access\Actor;
use Vaulter\ValueObjects\Operations\ScopeRef;
use Vaulter\ValueObjects\Operations\TenantRef;

it('leaves approval writes unregistered by default', function (): void {
    expect(Route::has('vaulter.v1.review.approvals.store'))->toBeFalse()
        ->and(Route::has('vaulter.v1.review.approvals.outcome'))->toBeFalse()
        ->and(Route::has('vaulter.v1.review.approvals.index'))->toBeTrue();
});

it('authorizes the current assignee before changing an approval', function (int $caller, int $assigned, ?string $replacement, bool $allowed): void {
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::WRITER, subjectId: 2);
    $drive = app(Vaulter::class)->drive($storage);
    $owner = $drive->actingAs(AccessTestHelpers::user(1));
    $docs = app(DocumentsManager::class)->in($owner);
    $node = $docs->create('Approval policy');
    $revision = $docs->snapshot($node, 'For review');
    $review = app(ReviewManager::class);
    $port = $review->approvals($owner);
    $subject = AccessTestHelpers::user($assigned)->getMorphClass().':'.$assigned;
    $bound = $port->bind($node, $revision, new BindRevisionApprovalInput('workflow', 'task', $subject));
    $actor = $caller === 0 ? $drive->asSystem('workflow') : $drive->actingAs(AccessTestHelpers::user($caller));
    $decide = fn () => $review->approvals($actor)->recordOutcome($node, $bound->id, new RecordApprovalOutcomeInput(
        ApprovalState::Approved, 2, hash('sha256', 'approved'), assigneeSubject: $replacement,
    ));

    if ($allowed) {
        expect($decide()->state)->toBe(ApprovalState::Approved);
    } else {
        expect($decide)->toThrow(PermissionDeniedException::class)
            ->and($port->findByExternal($node, 'workflow', 'task'))->toEqual($bound);
    }
})->with([
    'other editor' => [2, 1, null, false],
    'requester assigned to self' => [1, 1, null, false],
    'assignee changing assignment' => [2, 2, 'user:3', false],
    'assigned editor' => [2, 2, null, true],
    'system bridge' => [0, 1, null, true],
]);

it('denies overlong actor subjects that share a stored prefix with the assignee', function (string $longId, string $storedId): void {
    $storage = AccessTestHelpers::storage();
    $longType = str_repeat('t', 130);
    $truncatedPrefix = $longType.':'.$storedId;
    $longUser = new class($longType, $longId) extends User
    {
        public function __construct(private readonly string $morph, private readonly string $authId)
        {
            parent::__construct();
            $this->setRawAttributes(['id' => $authId]);
            $this->exists = true;
        }

        public function getMorphClass(): string
        {
            return $this->morph;
        }

        public function getAuthIdentifier(): string
        {
            return $this->authId;
        }

        public function getKey(): string
        {
            return $this->authId;
        }
    };

    $context = new DriveContext(
        new OperationContext(
            actor: Actor::user($longUser),
            scope: ScopeRef::drive($storage->getKey()),
            tenant: TenantRef::none(),
            correlationId: 'review-01-overlong-actor',
        ),
        $storage,
    );
    $now = new DateTimeImmutable('2026-01-01T00:00:00Z');
    $approval = new RevisionApprovalData(
        id: 'approval-long',
        documentId: 'doc-1',
        revisionId: 'rev-1',
        holdId: null,
        externalSystem: 'workflow',
        externalAssignmentId: 'task-long',
        anchorBlockId: null,
        anchorCommentId: null,
        state: ApprovalState::Pending,
        sourceVersion: 1,
        eventHash: hash('sha256', 'pending'),
        requestedBySubject: 'user:1',
        assigneeSubject: $truncatedPrefix,
        dueAt: null,
        decidedBySubject: null,
        decidedAt: null,
        decisionNote: null,
        snapshotDigest: hash('sha256', 'snapshot'),
        createdAt: $now,
        updatedAt: $now,
    );

    $allowed = (new DefaultApprovalDecisionPolicy)->canDecide(
        $context,
        $approval,
        new RecordApprovalOutcomeInput(ApprovalState::Approved, 2, hash('sha256', 'approved')),
    );

    expect($allowed)->toBeFalse()
        ->and(DefaultApprovalDecisionPolicy::actorSubject($context))->toBe($truncatedPrefix);
})->with([
    '255-byte ASCII prefix' => [str_repeat('9', 130), str_repeat('9', 124)],
    'split Cyrillic character' => [str_repeat('9', 123).'Я', str_repeat('9', 123)],
]);

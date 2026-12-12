<?php

declare(strict_types=1);

use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Review\Contracts\RevisionApprovalPort;
use Vaulter\EditorPro\Review\Data\BindRevisionApprovalInput;
use Vaulter\EditorPro\Review\Data\RecordApprovalOutcomeInput;
use Vaulter\EditorPro\Review\Enums\ApprovalState;
use Vaulter\EditorPro\Review\ReviewManager;

it('lets the host reserve approval writes for its Workflows port while editors see the current assignment', function (): void {
    // All browser writes go to Workflows. Only its trusted projection calls the port.
    Gate::define('publish-workflow-event', static fn (): bool => false);
    foreach (['store', 'outcome'] as $action) {
        Route::getRoutes()->getByName('vaulter.v1.review.approvals.'.$action)
            ->middleware(Authorize::using('publish-workflow-event'));
    }

    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);
    $owner = AccessTestHelpers::user(1);
    $drive = app(Vaulter::class)->drive($storage)->actingAs($owner);
    $docs = app(DocumentsManager::class)->in($drive);
    $node = $docs->create('Project estimate');
    $revision = $docs->snapshot($node, 'For review');
    $this->actingAs($owner);
    $base = "api/vaulter/v1/review/documents/{$node->id}";

    $this->postJson($base.'/revisions/'.$revision->id.'/approvals', [
        'external_system' => 'workflows',
        'external_assignment_id' => 'task-22',
        'assignee_subject' => 'user:1',
    ])->assertForbidden();

    $port = app(ReviewManager::class)->approvals($drive);
    expect($port)->toBeInstanceOf(RevisionApprovalPort::class);
    $assignment = new BindRevisionApprovalInput('workflows', 'task-22', 'user:1');
    $bound = $port->bind($node, $revision, $assignment);
    expect($port->bind($node, $revision, $assignment)->id)->toBe($bound->id);
    $port->recordOutcome($node, $bound->id, new RecordApprovalOutcomeInput(
        ApprovalState::Pending, 2, hash('sha256', 'task-22:2:delegate'), assigneeSubject: 'user:8',
    ));

    $this->postJson($base.'/approvals/'.$bound->id.'/outcome', [
        'state' => 'approved',
        'source_version' => 3,
        'event_hash' => hash('sha256', 'task-22:3:approve'),
    ])->assertForbidden();
    $this->getJson($base.'/approvals')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.assignee_subject', 'user:8')
        ->assertJsonPath('data.0.state', 'pending');

    $port->recordOutcome($node, $bound->id, new RecordApprovalOutcomeInput(
        ApprovalState::Cancelled, 3, hash('sha256', 'task-22:3:withdraw'),
    ));
    $this->getJson($base.'/approvals')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.revision_id', (string) $revision->id)
        ->assertJsonPath('data.0.state', 'cancelled');
});

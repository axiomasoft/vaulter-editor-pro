<?php

declare(strict_types=1);

use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Enums\Access\GrantScope;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Review\Contracts\RevisionApprovalPort;
use Vaulter\EditorPro\Review\Data\ApprovalSourceInput;
use Vaulter\EditorPro\Review\Data\BindRevisionApprovalInput;
use Vaulter\EditorPro\Review\Data\RecordApprovalOutcomeInput;
use Vaulter\EditorPro\Review\Enums\ApprovalState;
use Vaulter\EditorPro\Review\ReviewManager;
use Vaulter\EditorPro\Review\Tests\WithApprovalHttp;
use Vaulter\Exceptions\Idempotency\IdempotencyKeyReusedException;

uses(WithApprovalHttp::class);

it('reserves the Workflows bridge for the host and reauthorizes each source when showing a card', function (): void {
    // All browser writes go to Workflows. Only its trusted projection calls the port.
    Gate::define('use-direct-approval-routes', static fn (): bool => false);
    foreach (['index', 'store', 'outcome'] as $action) {
        Route::getRoutes()->getByName('vaulter.v1.review.approvals.'.$action)
            ->middleware(Authorize::using('use-direct-approval-routes'));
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

    $port = app(ReviewManager::class)->approvals(app(Vaulter::class)->drive($storage)->asSystem('workflow'));
    expect($port)->toBeInstanceOf(RevisionApprovalPort::class);
    $source = $docs->create('Companion document');
    $snapshot = $docs->snapshot($source, 'Pinned');
    $assignment = new BindRevisionApprovalInput('workflows', 'task-22', 'user:1', sources: [
        new ApprovalSourceInput('document', $source->id, $snapshot->id, ['paragraph' => 1], ['text' => 'restricted'], hash('sha256', 'restricted')),
    ]);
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
    $this->getJson($base.'/approvals')->assertForbidden()->assertDontSee('restricted');

    // The host knows which actor can open this assignment. Resolve each pinned
    // source via its owner under that actor before returning even the summary.
    AccessTestHelpers::grant($node, RoleRegistry::READER, scope: GrantScope::Item, subjectId: 8);
    $grant = AccessTestHelpers::grant($source, RoleRegistry::READER, scope: GrantScope::Item, subjectId: 8);
    $reviewer = AccessTestHelpers::user(8);
    $this->actingAs($reviewer);
    $readerDrive = app(Vaulter::class)->drive($storage)->actingAs($reviewer);
    Route::get('/host/my-approval', static function () use ($readerDrive, $node) {
        $current = app(ReviewManager::class)->approvals($readerDrive)->findByExternal($node, 'workflows', 'task-22');
        abort_unless($current !== null && $current->assigneeSubject === 'user:'.auth()->id(), 404);
        $documents = app(DocumentsManager::class)->in($readerDrive);
        try {
            $documents->content($node, $current->revisionId);
            foreach ($current->sources as $item) {
                abort_unless($item->sourceKind === 'document' && $item->sourceRevisionId !== null, 404);
                $documents->content($item->sourceNodeId, $item->sourceRevisionId);
            }
        } catch (NodeNotFoundException) {
            abort(404);
        }

        return ['revision' => $current->revisionId, 'state' => $current->state->value];
    });
    $this->getJson('/host/my-approval')->assertOk()->assertExactJson(['revision' => $revision->id, 'state' => 'pending']);

    $port->recordOutcome($node, $bound->id, new RecordApprovalOutcomeInput(
        ApprovalState::Cancelled, 3, hash('sha256', 'task-22:3:withdraw'),
    ));
    $this->getJson('/host/my-approval')->assertOk()->assertExactJson(['revision' => $revision->id, 'state' => 'cancelled']);
    $drive->access()->revoke($source->id, $grant->id);
    $this->getJson('/host/my-approval')->assertNotFound()->assertDontSee('restricted')->assertDontSee('cancelled');
    $this->getJson($base.'/approvals')->assertForbidden()->assertDontSee('restricted');
    $this->getJson("api/vaulter/v1/documents/{$node->id}/content")->assertOk();
});

it('refuses to replay a PHP binding for a different source cell with the same value', function (): void {
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);
    $drive = app(Vaulter::class)->drive($storage)->actingAs(AccessTestHelpers::user(1));
    $docs = app(DocumentsManager::class)->in($drive);
    $node = $docs->create('Figures');
    $revision = $docs->snapshot($node, 'For review');
    $port = app(ReviewManager::class)->approvals($drive->withIdempotencyKey('delivery-1'));
    $assignment = static fn (string $cell) => new BindRevisionApprovalInput('workflows', 'task-23', 'user:1', sources: [
        new ApprovalSourceInput('sheets.cell', 'book', 'rev-1', ['cell' => $cell], ['value' => 41], hash('sha256', '41')),
    ]);
    $first = $port->bind($node, $revision, $assignment('B4'));
    expect($port->bind($node, $revision, $assignment('B4'))->id)->toBe($first->id);
    expect(fn () => $port->bind($node, $revision, $assignment('C4')))->toThrow(IdempotencyKeyReusedException::class);
});

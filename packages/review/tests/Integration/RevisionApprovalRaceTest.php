<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Review\Data\BindRevisionApprovalInput;
use Vaulter\EditorPro\Review\Enums\ReviewEventType;
use Vaulter\EditorPro\Review\ReviewManager;
use Vaulter\Testing\Concurrency\ForkRace;

it('accepts one of two concurrent outcomes and lets the other window read the decision', function (): void {
    ForkRace::skipUnlessSupported($this);
    $owner = AccessTestHelpers::user(1);
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);
    $drive = app(Vaulter::class)->drive($storage)->actingAs($owner);
    $docs = app(DocumentsManager::class)->in($drive);
    $node = $docs->create('Approval race');
    $revision = $docs->snapshot($node, 'For review');
    $port = app(ReviewManager::class)->approvals($drive);
    $approval = $port->bind($node, $revision, new BindRevisionApprovalInput('workflows', 'task-8', 'user:1'));
    $url = "api/vaulter/v1/review/documents/{$node->id}/approvals";
    $this->actingAs($owner);

    $tasks = [];
    foreach (['approved', 'rejected'] as $state) {
        $tasks[] = function () use ($url, $approval, $state): array {
            $response = $this->postJson("{$url}/{$approval->id}/outcome", [
                'state' => $state,
                'source_version' => 2,
                'event_hash' => hash('sha256', 'task-8:2:'.$state),
            ], ['Idempotency-Key' => 'delivery-'.$state]);
            $current = $this->getJson($url)->assertOk()->assertJsonCount(1, 'data');

            return [
                'status' => $response->status(),
                'result' => $response->json('data.state') ?? $response->json('code'),
                'current' => $current->json('data.0.state'),
            ];
        };
    }

    $results = ForkRace::run($tasks);
    $current = $port->findByExternal($node, 'workflows', 'task-8');
    expect(array_column($results, 'message'))->toBe([null, null])
        ->and($current->id)->toBe($approval->id)
        ->and($current->sourceVersion)->toBe(2)
        ->and($current->state->value)->toBeIn(['approved', 'rejected']);
    $values = array_column($results, 'value');
    expect(array_column($values, 'status'))->toEqualCanonicalizing([200, 409])
        ->and(array_column($values, 'result'))->toEqualCanonicalizing([$current->state->value, 'revision_approval_conflict'])
        ->and(array_column($values, 'current'))->toBe([$current->state->value, $current->state->value])
        ->and(DB::table(app(DatabaseOptions::class)->table('outbox'))->where('type', ReviewEventType::ApprovalDecided->value)->count())->toBe(1);
})->group('engine:pgsql');

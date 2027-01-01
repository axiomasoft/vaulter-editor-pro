<?php

declare(strict_types=1);

use Pest\TestSuite;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Review\Data\ApprovalSourceInput;
use Vaulter\EditorPro\Review\Data\BindRevisionApprovalInput;
use Vaulter\EditorPro\Review\Repositories\RevisionApprovalRepository;
use Vaulter\EditorPro\Review\ReviewManager;
use Vaulter\EditorPro\Review\Tests\TestCase;
use Vaulter\EditorPro\Review\Tests\WithApprovalHttp;

uses(WithApprovalHttp::class);

it('reads approvals and their ordered sources in two queries regardless of list size', function (int $count, ?int $perPage): void {
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode()->firstOrFail(), RoleRegistry::OWNER);
    $drive = app(Vaulter::class)->drive($storage)->actingAs(AccessTestHelpers::user());
    $docs = app(DocumentsManager::class)->in($drive);
    $node = $docs->create('Approval sources');
    $revision = $docs->snapshot($node);
    $approvals = app(ReviewManager::class)->approvals($drive);
    for ($i = 1; $i <= $count; $i++) {
        $approvals->bind($node, $revision, new BindRevisionApprovalInput('workflow', (string) $i, 'user:2', sources: $i === 2 ? [] : [
            new ApprovalSourceInput('sheets.range', (string) $i, null, [], [], hash('sha256', 'range')),
            new ApprovalSourceInput('sheets.cell', (string) $i, null, [], [], hash('sha256', 'cell')),
        ]));
    }

    $repository = app(RevisionApprovalRepository::class);
    $connection = app(VaulterDatabase::class)->connection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();
    try {
        $items = $perPage === null
            ? $repository->listForDocument($revision->documentId)
            : $repository->pageForDocument($revision->documentId, new ListOptions(perPage: $perPage))->items;
        $queries = $connection->getQueryLog();
    } finally {
        $connection->disableQueryLog();
    }
    expect($queries)->toHaveCount(2)
        ->and($queries[1]['query'])->toContain('document_revision_approval_sources')
        ->and($queries[1]['bindings'])->toBe(array_column($items, 'id'))
        ->and($items)->toHaveCount($perPage ?? $count);
    foreach ($items as $item) {
        expect(array_column($item->sources, 'sourceKind'))->toBe($item->externalAssignmentId === '2' ? [] : ['sheets.cell', 'sheets.range']);
        foreach ($item->sources as $source) {
            expect($source->approvalId)->toBe($item->id)
                ->and($source->sourceNodeId)->toBe($item->externalAssignmentId);
        }
    }
})->with([[1, null], [6, null], [6, 2]]);

it('pages approvals and holds only on request and filters released holds before limiting', function (): void {
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode()->firstOrFail(), RoleRegistry::OWNER);
    $owner = AccessTestHelpers::user();
    $drive = app(Vaulter::class)->drive($storage)->actingAs($owner);
    $docs = app(DocumentsManager::class)->in($drive);
    $node = $docs->create('Review pages');
    $revision = $docs->snapshot($node);
    $review = app(ReviewManager::class);
    $ids = [];
    foreach (['A', 'B', 'C'] as $assignment) {
        $approval = $review->approvals($drive)->bind($node, $revision, new BindRevisionApprovalInput('workflow', $assignment, 'user:2'));
        $ids['approvals'][] = $approval->id;
        $ids['holds'][] = $approval->holdId ?? throw new RuntimeException('Missing approval hold');
    }

    /** @var TestCase $http */
    $http = TestSuite::getInstance()->test;
    $http->actingAs($owner);
    $base = "api/vaulter/v1/review/documents/{$node->id}";
    foreach ($ids as $path => $keys) {
        sort($keys);
        $url = $base.'/'.$path;
        $http->getJson($url)->assertOk()->assertJsonCount(3, 'data')->assertJsonMissingPath('meta');
        $http->getJson($url.'?per_page=2')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $keys[0])->assertJsonPath('data.1.id', $keys[1])
            ->assertJsonPath('meta.per_page', 2)->assertJsonPath('meta.next_cursor', $keys[1]);
        $http->getJson($url.'?cursor='.strtoupper($keys[1]))->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $keys[2])->assertJsonPath('meta.next_cursor', null);
        $http->getJson($url.'?cursor=invalid')->assertUnprocessable();
        $http->getJson($url.'?per_page=0')->assertUnprocessable();
        $http->getJson($url.'?per_page=201')->assertUnprocessable();
    }

    sort($ids['holds']);
    $review->holds(app(Vaulter::class)->drive($storage)->asSystem('workflow'))->release($node, $ids['holds'][0]);
    $http->getJson($base.'/holds?per_page=2')->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $ids['holds'][1])->assertJsonPath('meta.next_cursor', null);
    $http->getJson($base.'/holds?per_page=2&include_released=1')->assertOk()
        ->assertJsonPath('data.0.id', $ids['holds'][0])->assertJsonPath('meta.next_cursor', $ids['holds'][1]);
});

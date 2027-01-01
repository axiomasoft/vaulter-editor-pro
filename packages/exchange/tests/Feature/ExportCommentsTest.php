<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Exchange\Exceptions\ExchangeException;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeLookup;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeReviewStateStore;
use Vaulter\EditorPro\Exchange\Tests\TestCase;
use Vaulter\EditorPro\Review\Data\AddAnchoredCommentInput;
use Vaulter\EditorPro\Review\ReviewManager;

uses(TestCase::class, DatabaseMigrations::class);

it('exports every discussion and reply across pages and rejects comment overflow', function (int $rootCount): void {
    $owner = AccessTestHelpers::user(1);
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);
    $drive = app(Vaulter::class)->drive($storage)->actingAs($owner);
    $node = app(DocumentsManager::class)->in($drive)->create('export-comments', 'vaulter/rich-text', [
        'type' => 'doc',
        'content' => [['type' => 'paragraph']],
    ]);
    $document = app(ExchangeLookup::class)->documentForNode($node->id);
    $comments = app(ReviewManager::class)->comments($drive);
    $expected = [];
    for ($i = 0; $i < $rootCount; $i++) {
        $id = $comments->add($node, new AddAnchoredCommentInput("Root $i"))->comment->id;
        $expected[$id] = [$id];
    }
    foreach (array_slice($expected, 0, 10) as [$id]) {
        $expected[$id][] = $comments->add($node, new AddAnchoredCommentInput("Reply $id", parentId: $id))->comment->id;
    }

    $store = app(ExchangeReviewStateStore::class);
    $outsider = $drive->actingAs(AccessTestHelpers::user(2));
    expect(fn () => $store->loadDiscussions($outsider, $node->id, $document['id'], $document['collab_epoch']))
        ->toThrow(NodeNotFoundException::class);

    $threads = $store->loadDiscussions($drive, $node->id, $document['id'], $document['collab_epoch']);
    expect($threads)->toHaveCount($rootCount);
    foreach ($threads as $thread) {
        expect(array_column($thread['comments'], 'id'))->toBe($expected[$thread['id']]);
        unset($expected[$thread['id']]);
    }

    expect(fn () => $store->loadDiscussions($drive, $node->id, $document['id'], $document['collab_epoch'], maxComments: 10))
        ->toThrow(function (ExchangeException $e): void {
            expect($e->problemDetails()['reason'])->toBe('comment_export_limit_exceeded');
        });
})->with([55, 200]);

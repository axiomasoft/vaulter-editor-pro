<?php

declare(strict_types=1);

use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Contracts\ContentProtectionPolicy;
use Vaulter\EditorPro\Review\Data\AddAnchoredCommentInput;
use Vaulter\EditorPro\Review\Data\PinRevisionInput;
use Vaulter\EditorPro\Review\Data\TextSuggestionInput;
use Vaulter\EditorPro\Review\Enums\PinReason;
use Vaulter\EditorPro\Review\ReviewManager;

it('blocks review suggestion, anchored comment, and revision pin mutations when ContentProtectionPolicy denies write', function (): void {
    $owner = AccessTestHelpers::user(1);
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);
    $drive = app(Vaulter::class)->drive($storage)->actingAs($owner);
    $documents = app(DocumentsManager::class)->in($drive);
    $docNode = $documents->create('review-protected', 'vaulter/rich-text', [
        'type' => 'doc',
        'content' => [['type' => 'paragraph', 'attrs' => ['blockId' => 'blk_1'], 'content' => [['type' => 'text', 'text' => 'Review target']]]],
    ]);
    $revision = $documents->snapshot($docNode, 'r1', keepForever: false);

    app()->instance(ContentProtectionPolicy::class, new class implements ContentProtectionPolicy
    {
        public function allowsWrite(DriveContext $context, string $nodeId, string $operation): bool
        {
            return false;
        }

        public function allowsExport(DriveContext $context, string $nodeId, string $format): bool
        {
            return false;
        }
    });

    $review = app(ReviewManager::class);

    expect(fn () => $review->suggestions($drive)->save($docNode->id, new TextSuggestionInput(
        id: '01950000-0000-7000-8000-000000000055',
        groupId: '01950000-0000-7000-8000-000000000056',
        generation: 0,
        basePosition: 1,
        schemaVersion: 1,
        targetBlockId: 'blk_1',
        from: 0,
        to: 6,
        before: 'Review',
        after: 'Blocked',
    )))->toThrow(PermissionDeniedException::class);

    expect(fn () => $review->comments($drive)->add($docNode, new AddAnchoredCommentInput(
        body: 'Protected note',
    )))->toThrow(PermissionDeniedException::class);

    expect(fn () => $review->pins($drive)->pin($docNode, $revision, new PinRevisionInput(PinReason::ManualVersion)))
        ->toThrow(PermissionDeniedException::class);
});

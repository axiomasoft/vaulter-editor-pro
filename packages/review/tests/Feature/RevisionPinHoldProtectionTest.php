<?php

declare(strict_types=1);

use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\Drive\Enums\Access\GrantScope;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Review\Data\AcquireHoldInput;
use Vaulter\EditorPro\Review\Data\PinRevisionInput;
use Vaulter\EditorPro\Review\Enums\HoldReason;
use Vaulter\EditorPro\Review\Enums\PinReason;
use Vaulter\EditorPro\Review\ReviewManager;

it('protects another subject’s retention and edit-only reasons after a downgrade', function (PinReason $reason): void {
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);
    $drive = app(Vaulter::class)->drive($storage);
    $owner = $drive->actingAs(AccessTestHelpers::user(1));
    $docs = app(DocumentsManager::class)->in($owner);
    $node = $docs->create('Protected retention');
    $revision = $docs->snapshot($node, 'For review');
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::COMMENTER, subjectId: 2);
    $commenter = $drive->actingAs(AccessTestHelpers::user(2));
    $writer = AccessTestHelpers::grant($node, RoleRegistry::WRITER, scope: GrantScope::Item, subjectId: 2);
    $creator = $reason === PinReason::ManualVersion ? $commenter : $owner;
    $review = app(ReviewManager::class);
    $pin = $review->pins($creator)->pin($node, $revision, new PinRevisionInput($reason));
    $hold = $review->holds($creator)->acquire($node, $revision, new AcquireHoldInput(HoldReason::fromPinReason($reason), 'host', 'A'));
    $owner->access()->revoke($node->id, $writer->id);

    expect(fn () => $review->pins($commenter)->pin($node, $revision, new PinRevisionInput(PinReason::ReviewBase)))
        ->toThrow(PermissionDeniedException::class);
    expect(fn () => $review->holds($commenter)->acquire($node, $revision, new AcquireHoldInput(HoldReason::ReviewBase, 'host', 'A')))
        ->toThrow(PermissionDeniedException::class);
    expect($review->pins($owner)->find($node, $revision))->toEqual($pin)
        ->and($review->holds($owner)->list($node))->toEqual([$hold]);
})->with([PinReason::ManualVersion, PinReason::ReviewBase]);

it('allows commenters only to extend their own retention while editors and system actors can shorten it', function (bool $pin): void {
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::COMMENTER, subjectId: 2);
    $drive = app(Vaulter::class)->drive($storage);
    $editor = $drive->actingAs(AccessTestHelpers::user(1));
    $commenter = $drive->actingAs(AccessTestHelpers::user(2));
    $docs = app(DocumentsManager::class)->in($editor);
    $node = $docs->create('Retention deadlines');
    $revision = $docs->snapshot($node, 'For review', keepForever: false);
    $review = app(ReviewManager::class);
    $refresh = static fn (DriveHandle $actor, ?DateTimeImmutable $until): ?int => ($pin
        ? $review->pins($actor)->pin($node, $revision, new PinRevisionInput(PinReason::CommentHistory, $until))
        : $review->holds($actor)->acquire($node, $revision, new AcquireHoldInput(HoldReason::CommentHistory, 'host', 'A', $until))
    )->expiresAt?->getTimestamp();

    $early = new DateTimeImmutable('+1 hour');
    $late = new DateTimeImmutable('+2 hours');
    expect($refresh($commenter, $early))->toBe($early->getTimestamp());
    expect($refresh($commenter, $late))->toBe($late->getTimestamp());
    expect($refresh($commenter, $early))->toBe($late->getTimestamp());
    expect($refresh($commenter, null))->toBeNull();
    expect($refresh($commenter, $early))->toBeNull();
    expect($refresh($editor, $late))->toBe($late->getTimestamp());
    expect($refresh($drive->asSystem('retention'), $early))->toBe($early->getTimestamp());
})->with(['pin' => true, 'hold' => false]);

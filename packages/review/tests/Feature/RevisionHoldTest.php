<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Documents\Data\Snapshots\DocumentRevisionSnapshot;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Enums\Access\GrantScope;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Review\Data\AcquireHoldInput;
use Vaulter\EditorPro\Review\Data\AddAnchoredCommentInput;
use Vaulter\EditorPro\Review\Data\ApprovalSourceInput;
use Vaulter\EditorPro\Review\Data\BindRevisionApprovalInput;
use Vaulter\EditorPro\Review\Data\CommentAnchorInput;
use Vaulter\EditorPro\Review\Enums\HoldReason;
use Vaulter\EditorPro\Review\Enums\PinReason;
use Vaulter\EditorPro\Review\Enums\ReviewEventType;
use Vaulter\EditorPro\Review\Enums\SelectorKind;
use Vaulter\EditorPro\Review\Exceptions\RevisionApprovalConflictException;
use Vaulter\EditorPro\Review\Repositories\RevisionHoldRepository;
use Vaulter\EditorPro\Review\ReviewManager;

function holdDocContent(string $text, string $blockId = 'blk_hold'): array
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

it('releases each reason once and filters a restored document by the retention deadline, independently of due time', function (): void {
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);
    $drive = app(Vaulter::class)->drive($storage)->actingAs(AccessTestHelpers::user(1));
    $docs = app(DocumentsManager::class)->in($drive);
    $node = $docs->create('Retention');
    $revision = $docs->snapshot($node, 'For review');
    $review = app(ReviewManager::class);
    $holds = $review->holds($drive);
    $until = new DateTimeImmutable('+1 hour');
    $assignment = new BindRevisionApprovalInput('workflows', 'A', 'user:1', dueAt: new DateTimeImmutable('+1 minute'), retainUntil: $until);
    $bound = $review->approvals($drive)->bind($node, $revision, $assignment);
    $protected = fn () => app(RevisionHoldRepository::class)->protectedRevisionIds($revision->documentId);
    $ids = [];
    foreach ([HoldReason::ExchangeSource, HoldReason::ReleasedReport] as $reason) {
        $ids[] = $holds->acquire($node, $revision, new AcquireHoldInput($reason, 'host', $reason->value, $until))->id;
    }

    expect($holds->list($node))->toHaveCount(3);
    foreach ($ids as $id) {
        expect($holds->release($node, $id))->toBeTrue()
            ->and($holds->release($node, $id))->toBeFalse()
            ->and($protected())->toContain($revision->id);
    }
    expect(DB::table(app(DatabaseOptions::class)->table('outbox'))->where('type', ReviewEventType::HoldReleased->value)->count())->toBe(2);
    try {
        Carbon::setTestNow(Carbon::instance($until)->subSecond());
        $docs->restore($node, $revision);
        expect($protected())->toBe([$revision->id])
            ->and($holds->list($node)[0]->id)->toBe($bound->holdId)
            ->and($docs->content($node, $revision)->revision?->keepForever)->toBeFalse();
        Carbon::setTestNow(Carbon::instance($until));
        expect($protected())->toBe([])
            ->and($holds->list($node))->toBe([]);
        expect(fn () => $review->approvals($drive)->bind($node, $revision, $assignment))->toThrow(RevisionApprovalConflictException::class);
    } finally {
        Carbon::setTestNow();
    }
});

it('refuses the whole binding when the companion revision belongs to another type', function (): void {
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);
    $drive = app(Vaulter::class)->drive($storage)->actingAs(AccessTestHelpers::user(1));
    $docs = app(DocumentsManager::class)->in($drive);
    $node = $docs->create('Report');
    $revision = $docs->snapshot($node);
    $review = app(ReviewManager::class);
    $input = new BindRevisionApprovalInput('workflows', 'B', 'user:1', sources: [
        new ApprovalSourceInput('sheets.workbook_revision', $node->id, $revision->id, ['sheet_id' => 'X'], ['value' => 41], hash('sha256', '41')),
    ]);
    expect(fn () => $review->approvals($drive)->bind($node, $revision, $input))->toThrow(RevisionApprovalConflictException::class);
    expect($review->holds($drive)->list($node))->toBe([])
        ->and($review->approvals($drive)->list($node))->toBe([]);
});

it('supports concurrent multi-reason holds on one revision and preserves retention until last indefinite hold releases', function (): void {
    config()->set('vaulter-documents.revisions.limit', 1);

    $owner = AccessTestHelpers::user(1);
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);

    $ownerDrive = app(Vaulter::class)->drive($storage)->actingAs($owner);
    $docs = app(DocumentsManager::class)->in($ownerDrive);
    $review = app(ReviewManager::class);

    $doc = $docs->create('hold-contract', 'vaulter/rich-text', holdDocContent('Clause Alpha 100'));
    $rev1 = $docs->snapshot($doc, 'Rev 1', keepForever: false);
    expect($rev1->keepForever)->toBeFalse();

    // Acquire a manual indefinite hold AND an anchored-comment hold on the exact same revision.
    $manualHold = $review->holds($ownerDrive)->acquire($doc, $rev1, new AcquireHoldInput(
        reason: HoldReason::ManualVersion,
        ownerType: 'user.bookmark',
        ownerRef: 'manual-1',
    ));

    $anchored = $review->comments($ownerDrive)->add($doc, new AddAnchoredCommentInput(
        body: 'Needs legal check',
        anchor: new CommentAnchorInput(
            generation: 0,
            sourcePosition: 1,
            schemaVersion: 2,
            blockId: 'blk_hold',
            selectorKind: SelectorKind::SnapshotUtf16,
            selectorPayload: ['from_utf16' => 0, 'to_utf16' => 6, 'prefix' => '', 'suffix' => ' Alpha 100'],
            quoteText: 'Clause',
            pinRevisionId: $rev1->id,
        ),
    ));
    expect($anchored->anchor)->not->toBeNull();

    $holds = $review->holds($ownerDrive)->list($doc);
    expect($holds)->toHaveCount(2);

    $reasons = array_map(static fn ($h): string => $h->holdReason->value, $holds);
    expect($reasons)->toContain(HoldReason::ManualVersion->value, HoldReason::CommentHistory->value)
        ->and($docs->content($doc, $rev1)->revision?->keepForever)->toBeTrue();

    // Push past revisions.limit = 1: active holds must keep rev1 alive via RevisionPruneProtection.
    for ($i = 1; $i <= 3; $i++) {
        $head = $docs->content($doc);
        $docs->update($doc, holdDocContent('Revision +'.$i, 'blk_hold'), expectedStateVersion: $head->stateVersion);
        $docs->snapshot($doc, 'Auto '.$i, keepForever: false);
    }

    $keptIds = array_map(static fn (DocumentRevisionSnapshot $r): string => $r->id, $docs->revisions($doc)->items);
    expect($keptIds)->toContain($rev1->id);

    // Releasing manualHold with releaseRetention=true must keep keep_forever=true while comment hold remains active.
    $commentHold = collect($holds)->first(static fn ($h): bool => $h->ownerType === 'review.comment');
    expect($commentHold)->not->toBeNull();

    expect($review->holds($ownerDrive)->release($doc, $manualHold->id, releaseRetention: true))->toBeTrue()
        ->and($docs->content($doc, $rev1)->revision?->keepForever)->toBeTrue();

    // Releasing the last remaining indefinite hold with releaseRetention=true clears keep_forever.
    expect($review->holds($ownerDrive)->release($doc, $commentHold->id, releaseRetention: true))->toBeTrue()
        ->and($docs->content($doc, $rev1)->revision?->keepForever)->toBeFalse();

    // Outbox recorded hold acquire/release & anchored comment events.
    $eventTypes = DB::table(app(DatabaseOptions::class)->table('outbox'))->pluck('type')->all();
    expect($eventTypes)->toContain(
        ReviewEventType::HoldAcquired->value,
        ReviewEventType::HoldReleased->value,
        ReviewEventType::CommentAnchored->value,
    );
});

it('allows pruning once an expiring hold expires and serves HTTP holds CRUD with idempotency and ACL checks', function (): void {
    config()->set('vaulter-documents.revisions.limit', 1);

    $owner = AccessTestHelpers::user(1);
    $reader = AccessTestHelpers::user(2);
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);

    $ownerDrive = app(Vaulter::class)->drive($storage)->actingAs($owner);
    $docs = app(DocumentsManager::class)->in($ownerDrive);
    $review = app(ReviewManager::class);

    $doc = $docs->create('hold-http', 'vaulter/rich-text', holdDocContent('Body v1'));
    $readerGrant = AccessTestHelpers::grant($doc, RoleRegistry::READER, scope: GrantScope::Item, subjectId: 2);
    $rev1 = $docs->snapshot($doc, 'Rev 1', keepForever: false);
    $rev2 = $docs->snapshot($doc, 'Rev 2', keepForever: false);

    // Expiring hold protects rev1 while active, then allows pruning once expired.
    $expiresAt = new DateTimeImmutable('+10 minutes');
    $this->actingAs($owner);

    $payload = [
        'hold_reason' => HoldReason::ManualVersion->value,
        'owner_type' => 'workflow.temp',
        'owner_ref' => 'temp-ref-1',
        'expires_at' => $expiresAt->format(DateTimeImmutable::ATOM),
    ];

    $first = $this->withHeaders(['Idempotency-Key' => 'hold-create-1'])
        ->postJson("api/vaulter/v1/review/documents/{$doc->id}/revisions/{$rev1->id}/holds", $payload)
        ->assertCreated()
        ->assertJsonPath('data.hold_reason', HoldReason::ManualVersion->value)
        ->assertJsonPath('data.owner_ref', 'temp-ref-1');

    // Idempotent replay returns identical hold ID without duplicating rows.
    $replay = $this->withHeaders(['Idempotency-Key' => 'hold-create-1'])
        ->postJson("api/vaulter/v1/review/documents/{$doc->id}/revisions/{$rev1->id}/holds", $payload)
        ->assertCreated();

    $holdId = (string) $first->json('data.id');
    expect($replay->json('data.id'))->toBe($holdId);

    // Reader can list holds; legacy pin endpoint stays backwards-compatible.
    $this->actingAs($reader);
    $this->getJson("api/vaulter/v1/review/documents/{$doc->id}/holds")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $holdId);

    // Legacy pin on rev2 writes pin and works alongside holds.
    $this->actingAs($owner);
    $this->withHeaders(['Idempotency-Key' => 'legacy-pin-1'])
        ->postJson("api/vaulter/v1/review/documents/{$doc->id}/revisions/{$rev2->id}/pin", [
            'pin_reason' => PinReason::ManualVersion->value,
        ])
        ->assertStatus(201)
        ->assertJsonPath('data.revision_id', $rev2->id);

    // Advance clock past expiry so expiring hold drops out of default listing.
    Carbon::setTestNow(Carbon::instance($expiresAt)->addMinutes(2));
    try {
        $this->getJson("api/vaulter/v1/review/documents/{$doc->id}/holds")
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->getJson("api/vaulter/v1/review/documents/{$doc->id}/holds?include_expired=1")
            ->assertOk()
            ->assertJsonCount(1, 'data');

        // Active protection dropped once expired -> pruning removes rev1 when pushing past limit=1.
        for ($i = 1; $i <= 3; $i++) {
            $head = $docs->content($doc);
            $docs->update($doc, holdDocContent('Later '.$i), expectedStateVersion: $head->stateVersion);
            $docs->snapshot($doc, 'Later '.$i, keepForever: false);
        }
        $remainingIds = array_map(static fn (DocumentRevisionSnapshot $r): string => $r->id, $docs->revisions($doc)->items);
        expect($remainingIds)->not->toContain($rev1->id)
            ->and($remainingIds)->toContain($rev2->id);

        // DELETE releases an active hold; create a fresh active hold then release via HTTP.
        $freshId = $review->holds($ownerDrive)->acquire($doc, $rev2, new AcquireHoldInput(
            reason: HoldReason::ManualVersion,
            ownerType: 'workflow.del',
            ownerRef: 'del-1',
        ))->id;

        $this->withHeaders(['Idempotency-Key' => 'hold-del-1'])
            ->deleteJson("api/vaulter/v1/review/documents/{$doc->id}/holds/{$freshId}")
            ->assertNoContent();
    } finally {
        Carbon::setTestNow();
    }

    // Revoking View hides the document behind 404.
    $ownerDrive->access()->revoke($doc->id, $readerGrant->id);
    $this->actingAs($reader);
    $this->getJson("api/vaulter/v1/review/documents/{$doc->id}/holds")
        ->assertNotFound()
        ->assertJsonPath('code', 'node_not_found');
});

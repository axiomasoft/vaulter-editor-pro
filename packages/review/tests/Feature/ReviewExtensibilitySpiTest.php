<?php

declare(strict_types=1);

use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Enums\Access\GrantScope;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Review\Anchors\AnchorSelectorRegistry;
use Vaulter\EditorPro\Review\Anchors\SelectorValidator;
use Vaulter\EditorPro\Review\Approvals\ApprovalSourceVerifierRegistry;
use Vaulter\EditorPro\Review\Approvals\WorkbookApprovalSourceVerifier;
use Vaulter\EditorPro\Review\Configuration\ReviewOptions;
use Vaulter\EditorPro\Review\Contracts\AnchorSelectorCodec;
use Vaulter\EditorPro\Review\Contracts\ApprovalSourceVerifier;
use Vaulter\EditorPro\Review\Data\AddAnchoredCommentInput;
use Vaulter\EditorPro\Review\Data\ApprovalSourceData;
use Vaulter\EditorPro\Review\Data\ApprovalSourceInput;
use Vaulter\EditorPro\Review\Data\BindRevisionApprovalInput;
use Vaulter\EditorPro\Review\Data\CommentAnchorInput;
use Vaulter\EditorPro\Review\Enums\SelectorKind;
use Vaulter\EditorPro\Review\Exceptions\InvalidAnchorSelectorException;
use Vaulter\EditorPro\Review\Exceptions\RevisionApprovalConflictException;
use Vaulter\EditorPro\Review\Repositories\RevisionHoldRepository;
use Vaulter\EditorPro\Review\ReviewManager;
use Vaulter\Exceptions\Idempotency\IdempotencyKeyReusedException;

/**
 * Reusable Office selector codec for SPI tests (`slide_element`, `board_region`, `pdf_page_quad`, `html_section_bytes`).
 */
final readonly class TestOfficeSelectorCodec implements AnchorSelectorCodec
{
    public function __construct(
        private string $kind,
        private string $requiredField,
    ) {}

    public function selectorKind(): string
    {
        return $this->kind;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function validateAndNormalize(array $payload, string $blockId): array
    {
        $val = $payload[$this->requiredField] ?? null;
        if (! is_string($val) && ! is_int($val)) {
            throw InvalidAnchorSelectorException::because(
                sprintf('%s requires %s.', $this->kind, $this->requiredField),
                'invalid_'.$this->kind,
            );
        }

        return [
            'schema' => 1,
            'block_id' => $blockId,
            $this->requiredField => $val,
        ];
    }
}

it('verifies and authorizes custom Office approval sources via ApprovalSourceVerifier SPI while keeping default Sheets adapter', function (): void {
    $registry = app(ApprovalSourceVerifierRegistry::class);
    expect($registry->has(RevisionHoldRepository::WORKBOOK))->toBeTrue()
        ->and($registry->forKind(RevisionHoldRepository::WORKBOOK))->toBeInstanceOf(WorkbookApprovalSourceVerifier::class);

    $lockOrder = [];
    $expectedSha = hash('sha256', 'slide-3-digest');
    $slidesVerifier = new class($lockOrder, $expectedSha) implements ApprovalSourceVerifier
    {
        /** @param list<string> $lockOrder */
        public function __construct(
            public array &$lockOrder,
            private readonly string $expectedSha,
        ) {}

        public function sourceKind(): string
        {
            return 'slides.deck_revision';
        }

        public function lockAndVerify(DriveContext $context, DriveHandle $drive, string $sourceNodeId, array $sources): void
        {
            $this->lockOrder[] = $sourceNodeId;
            $node = $drive->nodes()->find($sourceNodeId);
            if ($node->trashedAt !== null || ! ($drive->nodes()->abilities($node)->flags[Ability::Download->value] ?? false)) {
                throw PermissionDeniedException::forAbility(Ability::Download->value);
            }
            foreach ($sources as $source) {
                if (! hash_equals($this->expectedSha, $source->valueSha256)) {
                    throw RevisionApprovalConflictException::because('Slide checkpoint digest mismatch.', 'slides_value_mismatch');
                }
            }
        }

        public function assertVisible(DriveContext $context, DriveHandle $drive, ApprovalSourceData $source): void
        {
            $node = $drive->nodes()->find($source->sourceNodeId);
            if ($node->trashedAt !== null || ! ($drive->nodes()->abilities($node)->flags[Ability::Download->value] ?? false)) {
                throw PermissionDeniedException::forAbility(Ability::Download->value);
            }
        }
    };

    app()->forgetScopedInstances();
    app()->instance('test.slides.approval_verifier', $slidesVerifier);
    app()->tag('test.slides.approval_verifier', ApprovalSourceVerifierRegistry::TAG);

    $owner = AccessTestHelpers::user(1);
    $reader = AccessTestHelpers::user(2);
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);

    $ownerDrive = app(Vaulter::class)->drive($storage)->actingAs($owner);
    $readerDrive = app(Vaulter::class)->drive($storage)->actingAs($reader);
    $docs = app(DocumentsManager::class)->in($ownerDrive);
    $review = app(ReviewManager::class);

    $doc = $docs->create('board-packet', 'vaulter/rich-text', [
        'type' => 'doc',
        'content' => [['type' => 'paragraph', 'attrs' => ['blockId' => 'blk_1'], 'content' => [['type' => 'text', 'text' => 'Deck summary']]]],
    ]);
    $rev = $docs->snapshot($doc, 'Packet v1');
    $deckA = $ownerDrive->folders()->create('deck-a');
    $deckB = $ownerDrive->folders()->create('deck-b');

    AccessTestHelpers::grant($doc, RoleRegistry::READER, scope: GrantScope::Item, subjectId: 2);
    AccessTestHelpers::grant($deckA, RoleRegistry::READER, scope: GrantScope::Item, subjectId: 2);
    $deckBGrant = AccessTestHelpers::grant($deckB, RoleRegistry::READER, scope: GrantScope::Item, subjectId: 2);

    // Mismatched digest is rejected by the custom verifier.
    expect(fn () => $review->approvals($ownerDrive)->bind($doc, $rev, new BindRevisionApprovalInput(
        externalSystem: 'workflows',
        externalAssignmentId: 'slides-bad',
        assigneeSubject: 'user:2',
        sources: [
            new ApprovalSourceInput('slides.deck_revision', $deckA->id, 'srev-1', ['slide_id' => 's3'], ['title' => 'Q4'], hash('sha256', 'tampered')),
        ],
    )))->toThrow(RevisionApprovalConflictException::class);

    // Passing sources in unsorted order locks nodes in deterministic ascending nodeId order.
    $expectedOrder = [$deckA->id, $deckB->id];
    sort($expectedOrder, SORT_STRING);
    $reverseOrder = array_reverse($expectedOrder);

    $lockOrder = [];
    $idempotentDrive = $ownerDrive->withIdempotencyKey('bind-slides-1');
    $bound = $review->approvals($idempotentDrive)->bind($doc, $rev, new BindRevisionApprovalInput(
        externalSystem: 'workflows',
        externalAssignmentId: 'slides-ok',
        assigneeSubject: 'user:2',
        sources: [
            new ApprovalSourceInput('slides.deck_revision', $reverseOrder[0], 'srev-1', ['slide_id' => 's3'], ['title' => 'Q4'], $expectedSha),
            new ApprovalSourceInput('slides.deck_revision', $reverseOrder[1], 'srev-2', ['slide_id' => 's4'], ['title' => 'Q4-B'], $expectedSha),
        ],
    ));

    expect($lockOrder)->toBe($expectedOrder)
        ->and($bound->sources)->toHaveCount(2);

    // Fingerprint includes resolvedValue for verified source kinds -> changing resolvedValue fails replay.
    expect(fn () => $review->approvals($idempotentDrive)->bind($doc, $rev, new BindRevisionApprovalInput(
        externalSystem: 'workflows',
        externalAssignmentId: 'slides-ok',
        assigneeSubject: 'user:2',
        sources: [
            new ApprovalSourceInput('slides.deck_revision', $reverseOrder[0], 'srev-1', ['slide_id' => 's3'], ['title' => 'TAMPERED'], $expectedSha),
            new ApprovalSourceInput('slides.deck_revision', $reverseOrder[1], 'srev-2', ['slide_id' => 's4'], ['title' => 'Q4-B'], $expectedSha),
        ],
    )))->toThrow(IdempotencyKeyReusedException::class);

    // Reader with access to both decks sees the approval; revoking deckB masks visibility via assertVisible().
    expect($review->approvals($readerDrive)->list($doc))->toHaveCount(1);
    $ownerDrive->access()->revoke($deckB->id, $deckBGrant->id);
    expect(fn () => $review->approvals($readerDrive)->list($doc))
        ->toThrow(NodeNotFoundException::class);
});

it('registers and persists custom Office AnchorSelectorCodec kinds end-to-end without modifying core match blocks', function (): void {
    $defaultRegistry = app(AnchorSelectorRegistry::class);
    expect($defaultRegistry->kinds())->toContain('snapshot_utf16', 'yjs_relative')
        ->and($defaultRegistry->has('slide_element'))->toBeFalse();

    // Unregistered selector kind is rejected by SelectorValidator.
    $defaultValidator = new SelectorValidator(new ReviewOptions);
    expect(fn () => $defaultValidator->validateAndNormalize(new CommentAnchorInput(
        generation: 0,
        sourcePosition: 1,
        schemaVersion: 1,
        blockId: 'slide_1',
        selectorKind: 'slide_element',
        selectorPayload: ['element_id' => 'shape_42'],
        quoteText: 'Headline',
    )))->toThrow(InvalidAnchorSelectorException::class);

    // Register Office selector codecs via container tag.
    app()->forgetScopedInstances();
    $codecs = [
        'slide_element' => new TestOfficeSelectorCodec('slide_element', 'element_id'),
        'board_region' => new TestOfficeSelectorCodec('board_region', 'region_id'),
        'pdf_page_quad' => new TestOfficeSelectorCodec('pdf_page_quad', 'page'),
        'html_section_bytes' => new TestOfficeSelectorCodec('html_section_bytes', 'section_id'),
    ];
    foreach ($codecs as $name => $codec) {
        $serviceId = 'test.codec.'.$name;
        app()->instance($serviceId, $codec);
        app()->tag($serviceId, AnchorSelectorRegistry::TAG);
    }

    $registry = app(AnchorSelectorRegistry::class);
    expect($registry->kinds())->toContain('snapshot_utf16', 'yjs_relative', 'slide_element', 'board_region', 'pdf_page_quad', 'html_section_bytes');

    // Anti-spoofing and payload bounds still run before custom codecs.
    $validator = app(SelectorValidator::class);
    expect(fn () => $validator->validateAndNormalize(new CommentAnchorInput(
        generation: 0,
        sourcePosition: 1,
        schemaVersion: 1,
        blockId: 'slide_1',
        selectorKind: 'slide_element',
        selectorPayload: ['element_id' => 'shape_1', 'author_id' => 'spoof'],
        quoteText: 'Title',
    )))->toThrow(InvalidAnchorSelectorException::class);

    // End-to-end PHP + HTTP persistence, reanchor, and idempotent replay for custom Office selector kinds.
    $owner = AccessTestHelpers::user(1);
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);
    $drive = app(Vaulter::class)->drive($storage)->actingAs($owner);
    $doc = app(DocumentsManager::class)->in($drive)->create('office-anchors', 'vaulter/rich-text', [
        'type' => 'doc',
        'content' => [['type' => 'paragraph', 'attrs' => ['blockId' => 'slide_1'], 'content' => [['type' => 'text', 'text' => 'Slide body']]]],
    ]);
    $review = app(ReviewManager::class)->comments($drive);

    // 1. PHP API with custom 'board_region' selector + persistence + roundtrip.
    $boardComment = $review->add($doc, new AddAnchoredCommentInput(
        body: 'Align connector',
        anchor: new CommentAnchorInput(
            generation: 0,
            sourcePosition: 4,
            schemaVersion: 1,
            blockId: 'canvas_main',
            selectorKind: 'board_region',
            selectorPayload: ['region_id' => 'rect_9', 'extra_ignored' => true],
            quoteText: 'Auth Service',
        ),
    ));
    expect($boardComment->anchor)->not->toBeNull()
        ->and($boardComment->anchor->selectorKind)->toBe('board_region')
        ->and($boardComment->anchor->selectorKindName())->toBe('board_region')
        ->and($boardComment->anchor->selectorPayload)->toBe([
            'schema' => 1,
            'block_id' => 'canvas_main',
            'region_id' => 'rect_9',
        ]);

    // 2. HTTP POST with custom 'pdf_page_quad' + idempotent replay + reanchor to 'html_section_bytes'.
    $this->actingAs($owner);
    $createdRes = $this->withHeaders(['Idempotency-Key' => 'office-anchor-http-1'])
        ->postJson("api/vaulter/v1/review/nodes/{$doc->id}/comments", [
            'body' => 'Verify redaction box',
            'anchor' => [
                'generation' => 0,
                'source_position' => 2,
                'schema_version' => 1,
                'block_id' => 'page_3',
                'selector_kind' => 'pdf_page_quad',
                'selector_payload' => ['page' => 3],
                'quote_text' => 'SSN',
            ],
        ])
        ->assertCreated()
        ->assertJsonPath('data.anchor.selector_kind', 'pdf_page_quad')
        ->assertJsonPath('data.anchor.selector_payload.page', 3);

    $replayRes = $this->withHeaders(['Idempotency-Key' => 'office-anchor-http-1'])
        ->postJson("api/vaulter/v1/review/nodes/{$doc->id}/comments", [
            'body' => 'Verify redaction box',
            'anchor' => [
                'generation' => 0,
                'source_position' => 2,
                'schema_version' => 1,
                'block_id' => 'page_3',
                'selector_kind' => 'pdf_page_quad',
                'selector_payload' => ['page' => 3],
                'quote_text' => 'SSN',
            ],
        ])
        ->assertCreated();
    expect($replayRes->headers->get('Idempotent-Replayed'))->toBe('true')
        ->and($replayRes->json('data.anchor.selector_kind'))->toBe('pdf_page_quad');

    $commentId = (string) $createdRes->json('data.id');
    $anchorTag = (string) $createdRes->json('data.anchor.etag');

    $this->postJson("api/vaulter/v1/review/nodes/{$doc->id}/comments/{$commentId}/reanchor", [
        'generation' => 0,
        'source_position' => 5,
        'schema_version' => 1,
        'block_id' => 'sec_intro',
        'selector_kind' => 'html_section_bytes',
        'selector_payload' => ['section_id' => 'sec_intro'],
        'quote_text' => 'Overview',
    ], ['If-Match' => $anchorTag])
        ->assertOk()
        ->assertJsonPath('data.anchor.selector_kind', 'html_section_bytes')
        ->assertJsonPath('data.anchor.version', 2);

    // Unregistered selector_kind is still rejected at HTTP validation with 422.
    $this->postJson("api/vaulter/v1/review/nodes/{$doc->id}/comments", [
        'body' => 'Bad selector',
        'anchor' => [
            'generation' => 0,
            'source_position' => 1,
            'schema_version' => 1,
            'block_id' => 'x',
            'selector_kind' => 'unknown_selector',
            'selector_payload' => ['foo' => 'bar'],
            'quote_text' => 'x',
        ],
    ])->assertUnprocessable();

    // Built-in kinds still hydrate as SelectorKind enum cases for 100% backwards compatibility.
    $richComment = $review->add($doc, new AddAnchoredCommentInput(
        body: 'Built-in kind',
        anchor: new CommentAnchorInput(
            generation: 0,
            sourcePosition: 1,
            schemaVersion: 1,
            blockId: 'slide_1',
            selectorKind: SelectorKind::SnapshotUtf16,
            selectorPayload: ['from_utf16' => 0, 'to_utf16' => 5],
            quoteText: 'Slide',
        ),
    ));
    expect($richComment->anchor?->selectorKind)->toBe(SelectorKind::SnapshotUtf16);
});

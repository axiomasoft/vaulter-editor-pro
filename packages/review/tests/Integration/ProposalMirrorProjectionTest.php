<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\Data\Documents\DocumentMetadata;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Exchange\Contracts\DocxExchangeRuntime;
use Vaulter\EditorPro\Exchange\Enums\ExchangeFormat;
use Vaulter\EditorPro\Exchange\Enums\ExchangeJobKind;
use Vaulter\EditorPro\Exchange\Enums\ExchangeJobState;
use Vaulter\EditorPro\Exchange\Operations\ExchangeOperations;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeJobRepository;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeLookup;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeReviewStateStore;
use Vaulter\EditorPro\Exchange\Schema\ExchangeSchema;
use Vaulter\EditorPro\Review\Contracts\BatchProposalVisibilityPolicy;
use Vaulter\EditorPro\Review\Contracts\LegacyAttachResult;
use Vaulter\EditorPro\Review\Contracts\MirrorPhase;
use Vaulter\EditorPro\Review\Contracts\MirrorResult;
use Vaulter\EditorPro\Review\Contracts\MirrorTextTarget;
use Vaulter\EditorPro\Review\Contracts\OfficeMirrorState;
use Vaulter\EditorPro\Review\Contracts\PendingSuggestionReservations;
use Vaulter\EditorPro\Review\Contracts\ProposalMirrorPort;
use Vaulter\EditorPro\Review\Contracts\ProposalVisibilityPolicy;
use Vaulter\EditorPro\Review\Data\TextSuggestionInput;
use Vaulter\EditorPro\Review\Exceptions\SuggestionConflictException;
use Vaulter\EditorPro\Review\Http\Resources\SuggestionResource;
use Vaulter\EditorPro\Review\Repositories\ReviewLookup;
use Vaulter\EditorPro\Review\ReviewManager;
use Vaulter\Media\Contracts\Cas\BlobStore;
use Vaulter\Media\ValueObjects\Cas\BlobScope;
use Vaulter\ValueObjects\Access\Actor;

beforeEach(function (): void {
    $storage = AccessTestHelpers::storage();
    $this->writerGrant = AccessTestHelpers::grant($storage->rootNode, RoleRegistry::WRITER, subjectId: 1);
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::READER, subjectId: 2);
    $writer = AccessTestHelpers::user(1);
    $drive = app(Vaulter::class)->drive($storage);
    $this->drive = $drive;
    $editor = $drive->actingAs($writer);
    $this->docs = app(DocumentsManager::class)->in($editor);
    $this->node = $this->docs->create('Office mirror', 'vaulter/rich-text', ['type' => 'doc', 'content' => [[
        'type' => 'paragraph', 'attrs' => ['blockId' => 'p42'], 'content' => [['type' => 'text', 'text' => '😀 15 days']],
    ]]]);
    $this->meta = $this->docs->metadata($this->node);
    $this->lookup = app(ReviewLookup::class);
    $this->tenant = (string) $this->lookup->tenantForDocument($this->meta->documentId);
    $this->review = app(ReviewManager::class)->suggestions($editor);
    $reader = AccessTestHelpers::user(2);
    $this->reader = app(ReviewManager::class)->suggestions($drive->actingAs($reader));
    $this->readerContext = DriveContext::for($storage, Actor::user($reader), 'office-mirror-reader-test');
    $this->edit = DriveContext::for($storage, Actor::user($writer), 'office-mirror-test');
    $this->port = app(ProposalMirrorPort::class);
    $this->proposal = (string) Str::uuid7();
    $this->decisionTime = new DateTimeImmutable('2026-04-11T12:03:00+00:00');
    app()->instance(ProposalVisibilityPolicy::class, new class implements ProposalVisibilityPolicy
    {
        public function canRead(DriveContext $viewer, string $documentId, string $proposalId, string $blockId): bool
        {
            return (string) $viewer->actor->ref()->id === '1' && $blockId === 'p42';
        }
    });
});

function reviewMirrorEvent(
    object $fixture,
    MirrorPhase $phase = MirrorPhase::Prepared,
    int $version = 1,
    ?string $receipt = null,
    ?MirrorTextTarget $target = null,
    string $project = 'default',
    ?string $tenant = null,
    ?string $digest = null,
    ?string $executor = null,
    ?string $decision = null,
    ?string $command = null,
): OfficeMirrorState {
    return new OfficeMirrorState(
        $tenant ?? $fixture->tenant, $project, $fixture->node->id, $fixture->meta->documentId, $fixture->proposal,
        $version, $phase, 'user/1',
        $phase === MirrorPhase::Prepared ? null : 'user/2',
        $phase === MirrorPhase::Prepared ? null : $fixture->decisionTime,
        $fixture->decisionTime->modify('+1 hour'), $fixture->meta->generation, $fixture->meta->stateVersion,
        $fixture->meta->schemaVersion, $digest ?? str_repeat('a', 64), $receipt, $target,
        executorSubject: $executor, decisionId: $decision, commandId: $command,
    );
}

it('projects monotonic phases and filters protected mirrors before list, page and preview payloads', function (): void {
    $target = new MirrorTextTarget('p42', 3, 5, '15', '30');
    $prepared = reviewMirrorEvent($this, target: $target);
    expect($this->port->project($prepared, $this->edit))->toBe(MirrorResult::Projected)
        ->and($this->port->project($prepared, $this->edit))->toBe(MirrorResult::AlreadyApplied);
    $id = $this->review->list($this->node->id)[0]->id;
    expect($this->reader->list($this->node->id))->toBe([])
        ->and($this->reader->page($this->node->id, ListOptions::make())->items)->toBe([])
        ->and(fn () => $this->reader->find($this->node->id, $id))->toThrow(SuggestionConflictException::class)
        ->and($this->port->project(reviewMirrorEvent($this, target: new MirrorTextTarget('p42', 3, 5, '15', '20')), $this->edit))
        ->toBe(MirrorResult::IdentityMismatch)
        ->and($this->port->project(reviewMirrorEvent($this, target: $target, project: 'other'), $this->edit))
        ->toBe(MirrorResult::IdentityMismatch);
    $export = app(ExchangeReviewStateStore::class);
    $visible = $export->loadOpenSuggestions($this->meta->documentId, $this->meta->generation, viewer: $this->edit);
    expect($visible[0]['before'])->toBe('15')
        ->and($export->loadOpenSuggestions($this->meta->documentId, $this->meta->generation, viewer: $this->readerContext))->toBe([])
        ->and($export->canExportSuggestion($this->readerContext, $this->meta->documentId, $visible[0]))->toBeFalse();
    $approved = reviewMirrorEvent($this, MirrorPhase::Approved, 2, target: $target);
    expect($this->port->project($approved, $this->edit))->toBe(MirrorResult::Projected)
        ->and($this->review->list($this->node->id)[0]->officePhase)->toBe('approved');
    expect(fn () => $this->review->accept($this->node->id, $id, $this->meta->generation, 1))->toThrow(SuggestionConflictException::class);

    $receipt = (string) Str::uuid7();
    $committed = reviewMirrorEvent($this, MirrorPhase::Committed, 3, $receipt);
    expect($this->port->project($committed, null))->toBe(MirrorResult::Projected)
        ->and($this->port->project($committed, null))->toBe(MirrorResult::AlreadyApplied)
        ->and($this->port->project($prepared, $this->edit))->toBe(MirrorResult::AlreadyApplied)
        ->and($this->port->project(reviewMirrorEvent($this, MirrorPhase::Committed, 3, (string) Str::uuid7()), null))
        ->toBe(MirrorResult::IdentityMismatch);
    $closed = $this->review->find($this->node->id, $id);
    expect($closed->receiptId)->toBe($receipt)
        ->and($closed->decidedAt?->getTimestamp())->toBe($this->decisionTime->getTimestamp())
        ->and($closed->state)->toBe('accepted')
        ->and($closed->version)->toBe(2)
        ->and($this->docs->content($this->node)->content->toArray()['content'][0]['content'][0]['text'])->toBe('😀 15 days');
});

it('rechecks cached export status, process results and downloads against current mirror visibility', function (bool $missingProposalId, bool $hasRevisions = true, bool $batch = false): void {
    $target = new MirrorTextTarget('p42', 3, 5, '15', '30');
    $revisions = [];
    if ($hasRevisions) {
        expect($this->port->project(reviewMirrorEvent($this, target: $target), $this->edit))->toBe(MirrorResult::Projected);
        if ($batch) {
            $this->proposal = (string) Str::uuid7();
            $second = new MirrorTextTarget('p42', 6, 10, 'days', 'weeks');
            expect($this->port->project(reviewMirrorEvent($this, target: $second), $this->edit))->toBe(MirrorResult::Projected);
        }
        $export = app(ExchangeReviewStateStore::class);
        $revisions = $export->loadOpenSuggestions($this->meta->documentId, $this->meta->generation, viewer: $this->edit);
        if ($batch) {
            $revisions[] = $revisions[0];
        }
        if ($missingProposalId) {
            unset($revisions[0]['office_proposal_id']);
        }
    }

    $schema = app(ExchangeSchema::class);
    $schema->create('document_exchange_jobs');
    try {
        app()->instance(DocxExchangeRuntime::class, Mockery::mock(DocxExchangeRuntime::class));
        $edit = $this->edit;
        $meta = $this->meta;
        if (! $edit instanceof DriveContext || ! $meta instanceof DocumentMetadata) {
            throw new LogicException('Missing export context');
        }
        $operations = app()->makeWith(ExchangeOperations::class, ['context' => $edit]);
        $commitBlob = function (string $bytes) use ($edit): string {
            $stream = fopen('php://memory', 'w+b');
            fwrite($stream, $bytes);
            rewind($stream);
            try {
                return app(BlobStore::class)->commit($stream, BlobScope::forUpload('tenant', $this->tenant, (string) $edit->driveId()))->id;
            } finally {
                fclose($stream);
            }
        };
        $source = $commitBlob(json_encode(['revisions' => $revisions], JSON_THROW_ON_ERROR));
        $output = $commitBlob('exported docx');
        $lookup = app(ExchangeLookup::class);
        $jobs = app(ExchangeJobRepository::class);
        $job = app(VaulterDatabase::class)->transaction(fn () => $jobs->findOrCreate(
            $lookup->documentForNode($this->node->id)['tenant_id'],
            ExchangeLookup::projectScope($edit),
            ExchangeLookup::effectiveSubject($edit),
            $edit->actor->ref(),
            $meta->documentId,
            'cached-export',
            str_repeat('f', 64),
            ExchangeJobKind::Export,
            ExchangeFormat::Docx,
            'revisions',
            $source,
            null,
            $meta->generation,
            $meta->stateVersion,
        ))['job'];
        $diff = $hasRevisions ? ['insertions' => [['text' => '30']], 'deletions' => [['text' => '15']]] : [];
        $jobs->finalizeOutput($job->id, $jobs->claimLease($job->id, 60), ExchangeJobState::Completed, $output, [
            'output_bytes' => 13,
            'diff_summary' => $diff,
            'semantic' => ['revisions' => $diff, 'paragraphs' => [$hasRevisions ? '😀 15 30 days' : '😀 15 days']],
        ]);

        if (! $hasRevisions) {
            expect($operations->process($job->id)?->diagnosticsReport['semantic']['paragraphs'])->toBe(['😀 15 days']);
            $ownerDrive = $this->drive->asSystem('exchange-test');
            $ownerDrive->access()->revoke($ownerDrive->root()->id, $this->writerGrant->id);
            expect(fn () => $operations->status($this->node->id, $job->id))->toThrow(NodeNotFoundException::class)
                ->and($operations->process($job->id))->toBeNull();
            $readerOperations = app()->makeWith(ExchangeOperations::class, ['context' => $this->readerContext]);
            expect($readerOperations->process($job->id))->toBeNull();

            return;
        }

        if ($batch) {
            $policy = new class($this->lookup) implements BatchProposalVisibilityPolicy
            {
                public int $queries = 0;

                public ?string $denied = null;

                public function __construct(private readonly ReviewLookup $lookup) {}

                public function canRead(DriveContext $viewer, string $documentId, string $proposalId, string $blockId): bool
                {
                    throw new LogicException('Unexpected scalar visibility check');
                }

                public function canReadAll(DriveContext $viewer, string $documentId, array $targets): bool
                {
                    $this->queries++;
                    expect($targets)->toHaveCount(2);

                    return $this->lookup->connection()->table($this->lookup->table('document_suggestions'))
                        ->where('document_id', $documentId)->where('target_block_id', 'p42')
                        ->whereIn('proposal_id', array_column($targets, 'office_proposal_id'))
                        ->where('proposal_id', '!=', $this->denied)->count() === count($targets);
                }
            };
            app()->instance(ProposalVisibilityPolicy::class, $policy);
            expect($jobs->exportTargets($jobs->findById($job->id)))->toBeNull();
            expect($operations->status($this->node->id, $job->id)->semantic['revisions'])->toEqual($diff)
                ->and($policy->queries)->toBe(1)
                ->and($jobs->exportTargets($jobs->findById($job->id)))->toHaveCount(2);
            fclose($operations->download($this->node->id, $job->id)->stream);
            expect($policy->queries)->toBe(2);

            $policy->denied = $this->proposal;
            expect($operations->status($this->node->id, $job->id)->semantic)->toBeNull()
                ->and($policy->queries)->toBe(3);
            expect(fn () => $operations->download($this->node->id, $job->id))->toThrow(PermissionDeniedException::class);
            expect($policy->queries)->toBe(4);

            return;
        }

        if (! $missingProposalId) {
            $visible = $operations->status($this->node->id, $job->id);
            expect($visible->semantic['revisions'])->toEqual($diff)
                ->and($visible->job->diagnosticsReport['diff_summary'])->toEqual($diff)
                ->and($operations->process($job->id)?->diagnosticsReport['diff_summary'])->toEqual($diff);
            $download = $operations->download($this->node->id, $job->id);
            expect(stream_get_contents($download->stream))->toBe('exported docx');
            fclose($download->stream);

            app()->instance(ProposalVisibilityPolicy::class, new class implements ProposalVisibilityPolicy
            {
                public function canRead(DriveContext $viewer, string $documentId, string $proposalId, string $blockId): bool
                {
                    return false;
                }
            });
        }

        foreach ([true, false] as $includePreview) {
            $hidden = $operations->status($this->node->id, $job->id, $includePreview);
            expect($hidden->semantic)->toBeNull()->and($hidden->job->diagnosticsReport)->toBe(['output_bytes' => 13]);
        }
        $processed = $operations->process($job->id);
        expect($processed?->state)->toBe(ExchangeJobState::Completed)
            ->and($processed?->diagnosticsReport)->toBe(['output_bytes' => 13])
            ->and($jobs->findById($job->id)?->diagnosticsReport['diff_summary'])->toEqual($diff);
        expect(fn () => $operations->download($this->node->id, $job->id))->toThrow(PermissionDeniedException::class);
    } finally {
        $schema->drop('document_exchange_jobs');
    }
})->with([
    'legacy export backfills and batch checks both proposals' => [false, true, true],
    'revoked mirror visibility after export' => [false],
    'historical snapshot without Office proposal ID' => [true],
    'revoked document access after export with no revisions' => [false, false],
]);

it('attaches and supersedes a historically rejected legacy row after an owner conflict', function (): void {
    $id = (string) Str::uuid7();
    $target = new MirrorTextTarget('p42', 3, 5, '15', '30');
    $this->review->save($this->node->id, new TextSuggestionInput(
        $id, $id, $this->meta->generation, $this->meta->stateVersion,
        $this->meta->schemaVersion, 'p42', 3, 5, '15', '30', $this->proposal,
    ));
    $row = $this->lookup->connection()->table($this->lookup->table('document_suggestions'))->where('id', $id);
    $row->update([
        'state' => 'rejected',
        'author_subject' => 'user/1',
        'receipt_id' => null,
        'decided_at' => $this->decisionTime->format(DATE_ATOM),
    ]);
    $key = $this->port->scanLegacyProposals($this->tenant, null, 1)->items[0];
    $event = reviewMirrorEvent($this, MirrorPhase::Conflict, target: $target);

    expect($this->port->attachLegacySuggestion($key, $event))->toBe(LegacyAttachResult::Attached)
        ->and($this->port->attachLegacySuggestion($key, $event))->toBe(LegacyAttachResult::Attached);
    $suggestion = $this->review->find($this->node->id, $id);
    expect($suggestion->state)->toBe('superseded')
        ->and($suggestion->officePhase)->toBe('conflict')
        ->and($suggestion->receiptId)->toBeNull();
});

it('keeps an unrenderable or over-capacity mirror in Workspace while context is unavailable', function (): void {
    $target = new MirrorTextTarget('p42', 3, 5, '15', '30');
    $first = reviewMirrorEvent($this, MirrorPhase::Committed, 3, (string) Str::uuid7(), $target);
    expect($this->port->project($first, null))->toBe(MirrorResult::WorkspaceOnly)
        ->and($this->port->project(reviewMirrorEvent($this, target: $target), $this->edit))->toBe(MirrorResult::AlreadyApplied);
    app()->instance(PendingSuggestionReservations::class, new class implements PendingSuggestionReservations
    {
        public function count(string $documentId, int $generation): int
        {
            return 1000;
        }
    });
    $this->proposal = (string) Str::uuid7();
    expect($this->port->project(reviewMirrorEvent($this, target: $target), $this->edit))->toBe(MirrorResult::WorkspaceOnly)
        ->and($this->review->list($this->node->id))->toBe([]);
    $this->proposal = (string) Str::uuid7();
    expect($this->port->project(reviewMirrorEvent($this, target: $target, tenant: '987654'), $this->edit))->toBe(MirrorResult::WorkspaceOnly)
        ->and($this->lookup->connection()->table($this->lookup->table('review_proposal_mirrors'))->count())->toBe(2);
});

it('attaches one legacy row in place and blocks duplicate rows across seek pages', function (): void {
    $conn = $this->lookup->connection();
    $table = $this->lookup->table('document_suggestions');
    $write = function () use ($conn, $table): string {
        $id = (string) Str::uuid7();
        $this->review->save($this->node->id, new TextSuggestionInput(
            $id, $id, $this->meta->generation, $this->meta->stateVersion,
            $this->meta->schemaVersion, 'p42', 3, 5, '15', '30', $this->proposal,
        ));
        $conn->table($table)->where('id', $id)->update(['author_subject' => 'user/1']);

        return $id;
    };

    $single = $write();
    $event = reviewMirrorEvent($this, target: new MirrorTextTarget('p42', 3, 5, '15', '30'));
    $key = $this->port->scanLegacyProposals($this->tenant, null, 1)->items[0];
    expect($this->port->project($event, $this->edit))->toBe(MirrorResult::WorkspaceOnly)
        ->and($this->review->list($this->node->id))->toBe([])
        ->and($key->suggestionId)->toBe($single)
        ->and($this->port->attachLegacySuggestion($key, $event))->toBe(LegacyAttachResult::Attached)
        ->and($this->port->attachLegacySuggestion($key, $event))->toBe(LegacyAttachResult::Attached)
        ->and($this->review->find($this->node->id, $single)->officePhase)->toBe('prepared');

    $this->proposal = (string) Str::uuid7();
    $write();
    $write();
    $page = $this->port->scanLegacyProposals($this->tenant, null, 1);
    expect($page->nextCursor)->not->toBeNull()
        ->and($this->port->attachLegacySuggestion($page->items[0], reviewMirrorEvent($this, target: $event->target)))->toBe(LegacyAttachResult::Duplicate)
        ->and(array_column($this->review->list($this->node->id), 'id'))->toBe([$single])
        ->and($conn->table($table)->count())->toBe(3);
});

it('reconciles an owner write twice after missed delivery and exposes one authorized result', function (bool $missingContext): void {
    $target = new MirrorTextTarget('p42', 3, 5, '15', '30');
    $receipt = (string) Str::uuid7();
    // The owner performed the only write. Review missed prepared and approved.
    $stored = $this->docs->update($this->node, ['type' => 'doc', 'content' => [[
        'type' => 'paragraph', 'attrs' => ['blockId' => 'p42'], 'content' => [['type' => 'text', 'text' => '😀 30 days']],
    ]]], $this->meta->stateVersion);
    $committed = reviewMirrorEvent(
        $this, MirrorPhase::Committed, 3, $receipt, $target,
        executor: 'user/7', decision: 'review-decision-2', command: 'owner-command-6',
    );
    if ($missingContext) {
        expect($this->port->project(reviewMirrorEvent(
            $this, MirrorPhase::Committed, 3, $receipt,
            executor: 'user/7', decision: 'review-decision-2', command: 'owner-command-6',
        ), null))->toBe(MirrorResult::WorkspaceOnly);
    }
    expect($this->port->project($committed, $this->edit))->toBe(MirrorResult::Projected)
        ->and($this->port->project($committed, $this->edit))->toBe(MirrorResult::AlreadyApplied)
        ->and($this->port->project(reviewMirrorEvent(
            $this, MirrorPhase::Committed, 3, $receipt, $target,
            executor: 'user/8', decision: 'review-decision-2', command: 'owner-command-6',
        ), $this->edit))->toBe(MirrorResult::IdentityMismatch);
    $rows = $this->review->list($this->node->id, $this->proposal);
    expect($rows)->toHaveCount(1)
        ->and($rows[0]->state)->toBe('accepted')
        ->and($rows[0]->before)->toBe('15')
        ->and($rows[0]->after)->toBe('30')
        ->and($rows[0]->receiptId)->toBe($receipt)
        ->and($this->reader->list($this->node->id))->toBe([])
        ->and($this->docs->metadata($this->node)->stateVersion)->toBe($stored->stateVersion);
    $this->lookup->connection()->table($this->lookup->table('document_suggestions'))->where('id', $rows[0]->id)->update([
        'provenance_json' => json_encode(['office' => $rows[0]->officeEvidence + ['chat' => 'private dialogue']], JSON_THROW_ON_ERROR),
    ]);
    $page = $this->review->page($this->node->id, ListOptions::make());
    $json = (new SuggestionResource($page->items[0]))->resolve();
    expect($json['office_evidence'])->toEqual([
        'source_version' => 3, 'plan_digest' => str_repeat('a', 64),
        'initiator_subject' => 'user/1', 'reviewer_subject' => 'user/2', 'executor_subject' => 'user/7',
        'decision_id' => 'review-decision-2', 'command_id' => 'owner-command-6',
    ])->and(json_encode($json, JSON_THROW_ON_ERROR))->not->toContain('private dialogue');
})->with([true, false]);

it('enriches a v1 decision once and refuses changes to its external identity', function (): void {
    $target = new MirrorTextTarget('p42', 3, 5, '15', '30');
    $approved = reviewMirrorEvent($this, MirrorPhase::Approved, 2, target: $target);
    $identified = reviewMirrorEvent($this, MirrorPhase::Approved, 2, target: $target, decision: 'decision-2');
    expect($this->port->project($approved, $this->edit))->toBe(MirrorResult::Projected)
        ->and($this->port->project($identified, $this->edit))->toBe(MirrorResult::AlreadyApplied)
        ->and($this->port->project(reviewMirrorEvent(
            $this, MirrorPhase::Committed, 3, (string) Str::uuid7(), $target, decision: 'another',
        ), $this->edit))->toBe(MirrorResult::IdentityMismatch);
    $item = $this->review->list($this->node->id)[0];
    expect($item->state)->toBe('open')->and($item->officeEvidence['decision_id'])->toBe('decision-2');
});

it('accepts retries from older workers without erasing evidence or blocking a later commit', function (): void {
    $target = new MirrorTextTarget('p42', 3, 5, '15', '30');
    $approved = reviewMirrorEvent($this, MirrorPhase::Approved, 2, target: $target, decision: 'external-review');
    $older = reviewMirrorEvent($this, MirrorPhase::Approved, 2, target: $target);
    $receipt = (string) Str::uuid7();
    $committed = reviewMirrorEvent(
        $this, MirrorPhase::Committed, 3, $receipt, $target,
        executor: 'user/1', decision: 'external-review', command: 'owner-command',
    );
    expect($this->port->project($approved, $this->edit))->toBe(MirrorResult::Projected)
        ->and($this->port->project($older, $this->edit))->toBe(MirrorResult::AlreadyApplied)
        ->and($this->review->list($this->node->id)[0]->officeEvidence['decision_id'])->toBe('external-review')
        ->and($this->port->project($committed, $this->edit))->toBe(MirrorResult::Projected)
        ->and($this->port->project(reviewMirrorEvent($this, MirrorPhase::Committed, 3, $receipt), null))
        ->toBe(MirrorResult::AlreadyApplied);
    $rows = $this->review->list($this->node->id);
    expect($rows)->toHaveCount(1)
        ->and($rows[0]->receiptId)->toBe($receipt)
        ->and($rows[0]->officeEvidence['command_id'])->toBe('owner-command');
});

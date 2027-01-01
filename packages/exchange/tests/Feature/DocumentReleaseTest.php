<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\Data\Snapshots\DocumentRevisionSnapshot;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Enums\Access\GrantScope;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Contracts\ContentProtectionPolicy;
use Vaulter\EditorPro\Contracts\DocumentPdfExporter;
use Vaulter\EditorPro\Contracts\EmbeddedSourceAccessPolicy;
use Vaulter\EditorPro\Contracts\EmbeddedSourceResolver;
use Vaulter\EditorPro\Contracts\PdfExportRequest;
use Vaulter\EditorPro\Contracts\PdfExportResult;
use Vaulter\EditorPro\Contracts\ResolvedEmbeddedSource;
use Vaulter\EditorPro\Contracts\VerifiedDocumentPdfExporter;
use Vaulter\EditorPro\Exchange\Configuration\ExchangeOptions;
use Vaulter\EditorPro\Exchange\Data\CreateReleaseInput;
use Vaulter\EditorPro\Exchange\Data\RegisterExchangeJobInput;
use Vaulter\EditorPro\Exchange\Enums\ExchangeFormat;
use Vaulter\EditorPro\Exchange\Enums\ExchangeJobKind;
use Vaulter\EditorPro\Exchange\Enums\ExchangeJobState;
use Vaulter\EditorPro\Exchange\Events\ReleaseSourceDenied;
use Vaulter\EditorPro\Exchange\Exceptions\ExchangeException;
use Vaulter\EditorPro\Exchange\ExchangeManager;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeJobRepository;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeLookup;
use Vaulter\EditorPro\Exchange\Tests\TestCase;
use Vaulter\EditorPro\Review\Data\BindRevisionApprovalInput;
use Vaulter\EditorPro\Review\Data\RecordApprovalOutcomeInput;
use Vaulter\EditorPro\Review\Enums\ApprovalState;
use Vaulter\EditorPro\Review\ReviewManager;
use Vaulter\Media\Contracts\Cas\BlobStore;
use Vaulter\ValueObjects\Access\Actor;

uses(TestCase::class, DatabaseMigrations::class);

/** @return array<string, mixed> */
function releaseDocWithWorkbookRef(): array
{
    return [
        'type' => 'doc',
        'content' => [
            [
                'type' => 'paragraph',
                'attrs' => ['blockId' => 'blk_rel_1'],
                'content' => [
                    ['type' => 'text', 'text' => 'Q4 Revenue: '],
                    [
                        'type' => 'text',
                        'text' => 'Loading...',
                        'marks' => [
                            ['type' => 'link', 'attrs' => ['href' => 'https://office.vaulter.test/sheets/src_wb?cell=Summary!B4']],
                        ],
                    ],
                ],
            ],
        ],
    ];
}

it('allows exactly the approved revision while the assignment is held and keeps the separate release afterwards', function (): void {
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);
    $drive = app(Vaulter::class)->drive($storage)->actingAs(AccessTestHelpers::user(1));
    $docs = app(DocumentsManager::class)->in($drive);
    $text = $docs->create('Approval');
    $first = $docs->snapshot($text, 'First');
    $next = $docs->snapshot($text, 'Next');
    $review = app(ReviewManager::class);
    $approval = $review->approvals($drive)->bind($text, $first, new BindRevisionApprovalInput('workflows', 'report', 'user:1'));
    $releases = app(ExchangeManager::class)->releases($drive);
    $input = new CreateReleaseInput(approvalId: $approval->id);
    expect(fn () => $releases->create($text, $first, $input))->toThrow(ExchangeException::class);
    $review->approvals(app(Vaulter::class)->drive($storage)->asSystem('workflow'))->recordOutcome($text, $approval->id, new RecordApprovalOutcomeInput(
        ApprovalState::Approved, 2, hash('sha256', 'approved'),
    ));
    expect(fn () => $releases->create($text, $next, $input))->toThrow(ExchangeException::class)
        ->and(fn () => $releases->create($text, $first, new CreateReleaseInput(
            approvalId: $approval->id, options: ['resolved_sources' => ['x' => ['displayText' => '44']]],
        )))->toThrow(ExchangeException::class);
    $release = $releases->create($text, $first, $input);
    expect($release->holdId)->toBe($approval->holdId);
    $review->holds(app(Vaulter::class)->drive($storage)->asSystem('workflow'))->release($text, $approval->holdId, true);
    expect(fn () => $releases->create($text, $first, $input))->toThrow(ExchangeException::class);
    $download = $releases->download($text, $release->id);
    fclose($download->stream);
    expect($download->sha256)->toBe($release->artifactSha256);
});

final class ReleaseTestPdfExporter implements VerifiedDocumentPdfExporter
{
    public ?int $level = null;

    public function __construct(private readonly Closure $duringExport) {}

    public function converterVersion(): string
    {
        return 'test-pdf/1';
    }

    public function templateVersion(): string
    {
        return 'test-template/1';
    }

    public function export(PdfExportRequest $request): PdfExportResult
    {
        $this->level = DB::transactionLevel();
        ($this->duringExport)();
        $bytes = "%PDF-1.4\n%%EOF\n";

        return new PdfExportResult($bytes, hash('sha256', $bytes));
    }
}

it('recovers stale leases and purges expired jobs with optional release cleanup', function (array $options, int $purged): void {
    config()->set('vaulter-editor-pro-exchange.auto_dispatch', false);
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);
    $drive = app(Vaulter::class)->drive($storage)->actingAs(AccessTestHelpers::user(1));
    $node = app(DocumentsManager::class)->in($drive)->create('Recovery');
    $exchange = app(ExchangeManager::class);
    $releases = $exchange->releases($drive);
    $releases->create($node, null, new CreateReleaseInput(expiresAt: new DateTimeImmutable('+10 minutes')));
    $releases->create($node, null, new CreateReleaseInput(expiresAt: new DateTimeImmutable('+20 minutes')));

    $jobs = $exchange->forDrive($drive);
    $completed = $jobs->register($node, new RegisterExchangeJobInput('completed', ExchangeJobKind::Export))['job'];
    $jobs->process($completed->id);
    $running = $jobs->register($node, new RegisterExchangeJobInput('running', ExchangeJobKind::Export))['job'];
    $repo = app(ExchangeJobRepository::class);
    expect($repo->claimLease($running->id, 5))->toBeString();

    Carbon::setTestNow(Carbon::now()->addDays(8));
    try {
        $this->artisan('vaulter-editor-pro-exchange:recover', ['--limit' => 1] + $options)
            ->expectsOutputToContain("{$purged} expired release(s)")
            ->assertSuccessful();

        expect($repo->findById($running->id)?->state)->toBe(ExchangeJobState::Queued)
            ->and($repo->findById($completed->id))->toBeNull()
            ->and(DB::table(app(DatabaseOptions::class)->table('document_releases'))->count())->toBe(2 - $purged);
    } finally {
        Carbon::setTestNow();
    }
})->with([
    'purge up to the phase limit' => [[], 1],
    'retain expired releases' => [['--skip-releases' => true], 0],
]);

it('stores all 255 Cyrillic characters of a release revocation reason', function (): void {
    config()->set('vaulter-editor-pro-exchange.formats', ['docx', 'pdf']);
    app()->instance(DocumentPdfExporter::class, new ReleaseTestPdfExporter(static function (): void {}));
    $storage = AccessTestHelpers::storage();
    $owner = AccessTestHelpers::user(1);
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);
    $drive = app(Vaulter::class)->drive($storage)->actingAs($owner);
    $node = app(DocumentsManager::class)->in($drive)->create('Revocation');
    $release = app(ExchangeManager::class)->releases($drive)->create($node, null, new CreateReleaseInput(format: ExchangeFormat::Pdf));
    $reason = str_repeat('Я', 255);

    $this->actingAs($owner)->withHeaders(['Idempotency-Key' => 'revoke-cyrillic'])
        ->postJson("api/vaulter/v1/documents/{$node->id}/releases/{$release->id}/revoke", ['reason' => $reason])
        ->assertOk()
        ->assertJsonPath('data.revoke_reason', $reason);

    $stored = DB::table(app(DatabaseOptions::class)->table('document_releases'))->where('id', $release->id)->value('revoke_reason');
    expect($stored)->toBe($reason);
});

it('keeps effective subjects valid UTF-8 at the byte limit', function (): void {
    $user = AccessTestHelpers::user(1);
    $prefix = $user->getMorphClass().':';
    $id = str_repeat('a', 254 - strlen($prefix));
    $user->setKeyType('string')->forceFill(['id' => $id.'Я']);
    $context = DriveContext::for(AccessTestHelpers::storage(), Actor::user($user), 'exchange-subject');

    expect(ExchangeLookup::effectiveSubject($context))->toBe($prefix.$id);
});

it('preserves revision history when implicit release rendering fails at the retention limit', function (): void {
    config()->set('vaulter-documents.revisions.limit', 1);
    config()->set('vaulter-editor-pro-exchange.formats', ['docx', 'pdf']);
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);
    $drive = app(Vaulter::class)->drive($storage)->actingAs(AccessTestHelpers::user(1));
    $docs = app(DocumentsManager::class)->in($drive);
    $text = $docs->create('Retention');
    $previous = $docs->snapshot($text, 'Keep me');
    $docs->update($text, ['type' => 'doc', 'content' => [[
        'type' => 'paragraph', 'attrs' => ['blockId' => 'draft'], 'content' => [['type' => 'text', 'text' => 'Draft']],
    ]]], $previous->stateVersion);
    $history = static fn () => collect($docs->revisions($text)->items)->pluck('id')->all();
    $before = $history();
    expect($before)->toContain($previous->id);

    app()->instance(DocumentPdfExporter::class, new ReleaseTestPdfExporter(
        static fn (): never => throw ExchangeException::profileBlocked('render_failed'),
    ));
    $releases = app(ExchangeManager::class)->releases($drive);
    expect(fn () => $releases->create($text, null, new CreateReleaseInput(format: ExchangeFormat::Pdf)))
        ->toThrow(ExchangeException::class, 'render_failed')
        ->and($history())->toBe($before);
});

it('rejects a working document changed during release rendering', function (): void {
    config()->set('vaulter-editor-pro-exchange.formats', ['docx', 'pdf']);
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);
    $drive = app(Vaulter::class)->drive($storage)->actingAs(AccessTestHelpers::user(1));
    $docs = app(DocumentsManager::class)->in($drive);
    $text = $docs->create('Head race');
    $version = $docs->content($text)->stateVersion;
    app()->instance(DocumentPdfExporter::class, new ReleaseTestPdfExporter(static fn () => $docs->update($text, [
        'type' => 'doc', 'content' => [[
            'type' => 'paragraph', 'attrs' => ['blockId' => 'edited'], 'content' => [['type' => 'text', 'text' => 'Edited']],
        ]],
    ], $version)));
    $releases = app(ExchangeManager::class)->releases($drive);
    expect(fn () => $releases->create($text, null, new CreateReleaseInput(format: ExchangeFormat::Pdf)))
        ->toThrow(ExchangeException::class, 'release_head_changed')
        ->and(DB::table(app(DatabaseOptions::class)->table('document_releases'))->count())->toBe(0);
});

it('creates only the winning snapshot when the same key publishes during rendering', function (): void {
    config()->set('vaulter-editor-pro-exchange.formats', ['docx', 'pdf']);
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);
    $drive = app(Vaulter::class)->drive($storage)->actingAs(AccessTestHelpers::user(1));
    $docs = app(DocumentsManager::class)->in($drive);
    $text = $docs->create('Receipt race');
    $before = count($docs->revisions($text)->items);
    $releases = app(ExchangeManager::class)->releases($drive->withIdempotencyKey('release-race'));
    $create = static fn () => $releases->create($text, null, new CreateReleaseInput(format: ExchangeFormat::Pdf));
    $winner = null;
    $calls = 0;
    app()->instance(DocumentPdfExporter::class, new ReleaseTestPdfExporter(static function () use (&$calls, &$winner, $create): void {
        if (++$calls === 1) {
            $winner = $create();
        }
    }));

    $release = $create();
    expect($release->id)->toBe($winner->id)
        ->and($create()->id)->toBe($release->id)
        ->and($calls)->toBe(2)
        ->and($docs->revisions($text)->items)->toHaveCount($before + 1);
});

it('converts outside a transaction and refuses publication when the approval hold ends during conversion', function (): void {
    config()->set('vaulter-editor-pro-exchange.formats', ['docx', 'pdf']);
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);
    $drive = app(Vaulter::class)->drive($storage)->actingAs(AccessTestHelpers::user(1));
    $docs = app(DocumentsManager::class)->in($drive);
    $text = $docs->create('Approval race');
    $revision = $docs->snapshot($text, 'Approved');
    $review = app(ReviewManager::class);
    $approval = $review->approvals($drive)->bind($text, $revision, new BindRevisionApprovalInput('workflows', 'report', 'user:1'));
    $workflow = app(Vaulter::class)->drive($storage)->asSystem('workflow');
    $review->approvals($workflow)->recordOutcome($text, $approval->id, new RecordApprovalOutcomeInput(
        ApprovalState::Approved, 2, hash('sha256', 'approved'),
    ));

    $revoke = static fn () => $review->holds($workflow)->release($text, $approval->holdId, true);
    $renderer = new ReleaseTestPdfExporter($revoke);
    app()->instance(DocumentPdfExporter::class, $renderer);
    $releases = app(ExchangeManager::class)->releases($drive);
    $input = new CreateReleaseInput(format: ExchangeFormat::Pdf, approvalId: $approval->id);
    expect(fn () => $releases->create($text, $revision, $input))->toThrow(ExchangeException::class, 'approval_unavailable')
        ->and($renderer->level)->toBe(0)
        ->and(DB::table(app(DatabaseOptions::class)->table('document_releases'))->count())->toBe(0)
        ->and(DB::table(app(DatabaseOptions::class)->table('blob_references'))
            ->where('owner_type', 'editor_pro.release_artifact')->exists())->toBeFalse();
});

it('creates verifiable DOCX releases with frozen workbook sources, multi-user ACLs, independent pins, prune protection, and revoke', function (): void {
    config()->set('vaulter-documents.revisions.limit', 1);
    config()->set('vaulter-editor-pro-exchange.auto_dispatch', false);
    config()->set('vaulter-editor-pro-exchange.job_retention_seconds', 60);

    $owner = AccessTestHelpers::user(1);
    $reader = AccessTestHelpers::user(2);
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);

    $ownerDrive = app(Vaulter::class)->drive($storage)->actingAs($owner);
    $docs = app(DocumentsManager::class)->in($ownerDrive);
    $exchange = app(ExchangeManager::class);

    $reportNode = $docs->create('annual-report', 'vaulter/rich-text', releaseDocWithWorkbookRef());
    $rev1 = $docs->snapshot($reportNode, 'Release Candidate 1', keepForever: false);
    $sheetNode = $ownerDrive->folders()->create('workbook-source-sheet');

    AccessTestHelpers::grant($reportNode, RoleRegistry::READER, scope: GrantScope::Item, subjectId: 2);
    $sheetGrant = AccessTestHelpers::grant($sheetNode, RoleRegistry::READER, scope: GrantScope::Item, subjectId: 2);

    $valueSha = hash('sha256', '$99,500');
    app()->instance(EmbeddedSourceResolver::class, new class($sheetNode->id, $valueSha) implements EmbeddedSourceResolver
    {
        public function __construct(
            private readonly string $sheetNodeId,
            private readonly string $valueSha,
        ) {}

        public function resolveForDocument(DriveContext $context, array $document, int|string $nodeId): array
        {
            return [
                new ResolvedEmbeddedSource(
                    sourceKey: 'https://office.vaulter.test/sheets/src_wb?cell=Summary!B4',
                    sourceKind: 'sheets.workbook_ref',
                    sourceNodeId: $this->sheetNodeId,
                    sourceRevisionId: 'wb-rev-1',
                    sourceSelector: ['sheet' => 'Summary', 'cell' => 'B4'],
                    displayText: '$99,500',
                    resolvedPayload: ['formatted' => '$99,500', 'raw' => 99500],
                    valueSha256: $this->valueSha,
                ),
            ];
        }
    });

    // Owner creates release via HTTP behind Idempotency-Key.
    $this->actingAs($owner);
    $payload = [
        'revision_id' => $rev1->id,
        'format' => 'docx',
        'title' => 'Board Report Q4',
    ];
    $createdRes = $this->withHeaders(['Idempotency-Key' => 'rel-create-1'])
        ->postJson("api/vaulter/v1/documents/{$reportNode->id}/releases", $payload)
        ->assertCreated()
        ->assertJsonPath('data.revision_id', $rev1->id)
        ->assertJsonPath('data.sources.0.source_node_id', $sheetNode->id)
        ->assertJsonPath('data.sources.0.display_text', '$99,500');

    $releaseId = (string) $createdRes->json('data.id');
    $artifactBlobId = (string) $createdRes->json('data.artifact_blob_id');
    $artifactSha = (string) $createdRes->json('data.artifact_sha256');
    expect($releaseId)->not->toBe('')
        ->and($artifactSha)->toHaveLength(64);

    // Idempotent replay returns identical release without recreating artifact.
    $this->withHeaders(['Idempotency-Key' => 'rel-create-1'])
        ->postJson("api/vaulter/v1/documents/{$reportNode->id}/releases", $payload)
        ->assertCreated()
        ->assertJsonPath('data.id', $releaseId);

    // Multi-user download: a different user with Download access on BOTH report and source downloads exact frozen bytes.
    $this->actingAs($reader);
    $dl = $this->get("api/vaulter/v1/documents/{$reportNode->id}/releases/{$releaseId}/file");
    $dl->assertOk();
    expect($dl->headers->get('ETag'))->toBe('"'.$artifactSha.'"');
    $bytes = $dl->streamedContent();
    expect(hash('sha256', $bytes))->toBe($artifactSha);

    // Verify real @vaulter/editor-pro-docx runtime froze the workbook ref inside word/document.xml!
    $tmpDocx = tempnam(sys_get_temp_dir(), 'vedx-rel-');
    file_put_contents((string) $tmpDocx, $bytes);
    $zip = new ZipArchive;
    expect($zip->open((string) $tmpDocx))->toBeTrue();
    $docXml = (string) $zip->getFromName('word/document.xml');
    $zip->close();
    @unlink((string) $tmpDocx);
    expect($docXml)->toContain('$99,500')
        ->and($docXml)->not->toContain('Loading...');

    // Revoke reader access on the embedded source sheet -> download denied with 403.
    $ownerDrive->access()->revoke($sheetNode->id, $sheetGrant->id);
    $this->actingAs($reader);
    Event::fake([ReleaseSourceDenied::class]);
    $this->getJson("api/vaulter/v1/documents/{$reportNode->id}/releases/{$releaseId}/file")
        ->assertStatus(403)
        ->assertJsonPath('code', 'exchange_source_access_denied');
    Event::assertDispatched(ReleaseSourceDenied::class, static fn (ReleaseSourceDenied $event): bool => get_object_vars($event) === [
        'releaseId' => $releaseId, 'operation' => 'download',
    ]);
    $this->getJson("api/vaulter/v1/documents/{$reportNode->id}/releases")
        ->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("api/vaulter/v1/documents/{$reportNode->id}/releases/{$releaseId}")
        ->assertForbidden()->assertDontSee('$99,500');

    // Re-grant reader -> resumes 200.
    AccessTestHelpers::grant($sheetNode, RoleRegistry::READER, scope: GrantScope::Item, subjectId: 2);
    $this->actingAs($reader);
    $this->get("api/vaulter/v1/documents/{$reportNode->id}/releases/{$releaseId}/file")->assertOk();

    // Trashing the embedded source suspends downloads (403); restoring resumes them cleanly!
    $ownerDrive->nodes()->trash($sheetNode->id);
    $this->actingAs($owner);
    $this->getJson("api/vaulter/v1/documents/{$reportNode->id}/releases/{$releaseId}/file")
        ->assertStatus(403)
        ->assertJsonPath('code', 'exchange_source_access_denied');
    $ownerDrive->trash()->restore($sheetNode->id);
    $this->get("api/vaulter/v1/documents/{$reportNode->id}/releases/{$releaseId}/file")->assertOk();

    // Register & complete a normal exchange job, advance clock and purge jobs: release artifact pin & row MUST survive!
    $job = $exchange->forDrive($ownerDrive)->register($reportNode, new RegisterExchangeJobInput(
        requestKey: 'job-before-purge',
        kind: ExchangeJobKind::Export,
        format: ExchangeFormat::Docx,
    ))['job'];
    $exchange->forDrive($ownerDrive)->process($job->id);

    Carbon::setTestNow(Carbon::now()->addMinutes(5));
    try {
        expect($exchange->purgeExpiredJobs(60))->toBeGreaterThanOrEqual(1);
    } finally {
        Carbon::setTestNow();
    }

    // Release blob still pinned under editor_pro.release_artifact and readable.
    $refs = DB::table(app(DatabaseOptions::class)->table('blob_references'))
        ->where('owner_type', 'editor_pro.release_artifact')
        ->where('reference_key', $releaseId)
        ->count();
    expect($refs)->toBe(1)
        ->and(app(BlobStore::class)->read($artifactBlobId))->toBeResource();

    // ExchangeReleaseRevisionProtection protects rev1 across document pruning past limit=1.
    for ($i = 1; $i <= 3; $i++) {
        $head = $docs->content($reportNode);
        $docs->update($reportNode, [
            'type' => 'doc',
            'content' => [['type' => 'paragraph', 'attrs' => ['blockId' => 'blk_rel_1'], 'content' => [['type' => 'text', 'text' => 'Update '.$i]]]],
        ], expectedStateVersion: $head->stateVersion);
        $docs->snapshot($reportNode, 'Auto '.$i, keepForever: false);
    }
    $revIds = array_map(static fn (DocumentRevisionSnapshot $r): string => $r->id, $docs->revisions($reportNode)->items);
    expect($revIds)->toContain($rev1->id);

    // Revoking release blocks file download with 409 exchange_release_revoked.
    $this->actingAs($owner);
    $this->withHeaders(['Idempotency-Key' => 'rel-revoke-1'])
        ->postJson("api/vaulter/v1/documents/{$reportNode->id}/releases/{$releaseId}/revoke", ['reason' => 'Superseded'])
        ->assertOk()
        ->assertJsonPath('data.revoke_reason', 'Superseded');

    $this->getJson("api/vaulter/v1/documents/{$reportNode->id}/releases/{$releaseId}/file")
        ->assertConflict()
        ->assertJsonPath('code', 'exchange_release_revoked');

    $this->withHeaders(['Idempotency-Key' => 'rel-revoke-again'])
        ->postJson("api/vaulter/v1/documents/{$reportNode->id}/releases/{$releaseId}/revoke")
        ->assertOk()->assertJsonPath('data.revoke_reason', 'Superseded');
    $docs->snapshot($reportNode, 'After withdrawal');
    expect(collect($docs->revisions($reportNode)->items)->pluck('id')->all())->not->toContain($rev1->id);
});

it('limits a named delivery to one identity and one release even with equivalent document grants', function (): void {
    $storage = AccessTestHelpers::storage();
    $owner = AccessTestHelpers::user(1);
    $recipient = AccessTestHelpers::user(2);
    $other = AccessTestHelpers::user(3);
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);
    $drive = app(Vaulter::class)->drive($storage)->actingAs($owner);
    $docs = app(DocumentsManager::class)->in($drive);
    $node = $docs->create('Delivery');
    $revision = $docs->snapshot($node, 'Approved');
    foreach ([2, 3] as $user) {
        AccessTestHelpers::grant($node, RoleRegistry::READER, scope: GrantScope::Item, subjectId: $user);
    }
    $deadline = new DateTimeImmutable('+10 minutes');
    $url = "api/vaulter/v1/documents/{$node->id}/releases";
    $issue = function ($user, DocumentRevisionSnapshot $revision, string $key) use ($owner, $url, $deadline): string {
        $ref = Actor::user($user)->ref();

        return $this->actingAs($owner)->postJson($url, [
            'revision_id' => $revision->id,
            'recipient_subject' => $ref->type.':'.$ref->id,
            'expires_at' => $deadline->format(DateTimeImmutable::ATOM),
        ], ['Idempotency-Key' => $key])->assertCreated()->json('data.id');
    };
    $docs->update($node, ['type' => 'doc', 'content' => [[
        'type' => 'paragraph', 'attrs' => ['blockId' => 'replacement'], 'content' => [['type' => 'text', 'text' => 'New offer']],
    ]]], $revision->stateVersion);
    $later = $docs->snapshot($node, 'Second offer');
    // Both versions share an epoch. Loading sections or discussions by epoch
    // alone could attach private draft B metadata to the delivery of A.
    DB::enableQueryLog();
    try {
        $first = $issue($recipient, $revision, 'recipient-a');
        expect(implode("\n", array_column(DB::getQueryLog(), 'query')))->not->toContain('document_sections', 'document_comments');
    } finally {
        DB::disableQueryLog();
    }
    $second = $issue($other, $later, 'recipient-b');
    $this->actingAs($recipient);
    $this->getJson($url)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $first)
        ->assertJsonPath('data.0.revision_id', $revision->id);
    $this->get($url.'/'.$first.'/file')->assertOk()->streamedContent();
    $this->getJson($url.'/'.$second.'/file')->assertNotFound();
    $this->actingAs($other)->getJson($url.'/'.$first)->assertNotFound();
    $this->getJson($url.'/'.$first.'/file')->assertNotFound();
    try {
        Carbon::setTestNow(Carbon::instance($deadline));
        $this->actingAs($recipient)->getJson($url.'/'.$first.'/file')->assertNotFound();
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data');
    } finally {
        Carbon::setTestNow();
        $this->actingAs($owner)
            ->withHeaders(['Idempotency-Key' => 'rel-cleanup-1'])
            ->postJson("{$url}/{$first}/revoke", ['reason' => 'Test cleanup'])
            ->assertOk();
        $this->actingAs($owner)
            ->withHeaders(['Idempotency-Key' => 'rel-cleanup-2'])
            ->postJson("{$url}/{$second}/revoke", ['reason' => 'Test cleanup'])
            ->assertOk();
    }
});

it('supports ExchangeFormat::Pdf via a verified DocumentPdfExporter SPI and fails cleanly when unbound', function (): void {
    config()->set('vaulter-editor-pro-exchange.auto_dispatch', false);
    config()->set('vaulter-editor-pro-exchange.formats', ['docx', 'pdf']);

    $owner = AccessTestHelpers::user(1);
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);

    $ownerDrive = app(Vaulter::class)->drive($storage)->actingAs($owner);
    $docs = app(DocumentsManager::class)->in($ownerDrive);
    $exchange = app(ExchangeManager::class);
    $doc = $docs->create('pdf-report', 'vaulter/rich-text', [
        'type' => 'doc',
        'content' => [['type' => 'paragraph', 'attrs' => ['blockId' => 'blk_pdf'], 'content' => [['type' => 'text', 'text' => 'PDF body']]]],
    ]);
    $rev = $docs->snapshot($doc, 'PDF v1', keepForever: false);

    // Without DocumentPdfExporter bound, both PDF job registration and PDF release creation fail cleanly.
    $this->actingAs($owner);
    $this->withHeaders(['Idempotency-Key' => 'pdf-disabled-1'])
        ->postJson("api/vaulter/v1/documents/{$doc->id}/releases", [
            'revision_id' => $rev->id,
            'format' => 'pdf',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'exchange_format_disabled');

    expect(fn () => $exchange->forDrive($ownerDrive)->register($doc, new RegisterExchangeJobInput(
        requestKey: 'pdf-job-disabled',
        kind: ExchangeJobKind::Export,
        format: ExchangeFormat::Pdf,
    )))->toThrow(ExchangeException::class);

    $releases = $exchange->releases($ownerDrive);
    expect($releases->availableFormats())->toBe(['docx']);
    app()->instance(DocumentPdfExporter::class, new class implements DocumentPdfExporter
    {
        public function export(PdfExportRequest $request): PdfExportResult
        {
            throw new LogicException('An unqualified adapter must never run.');
        }
    });
    expect($releases->availableFormats())->toBe(['docx']);

    // Bind a qualified test adapter.
    $pdfBytes = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
    $pdfSha = hash('sha256', $pdfBytes);
    $adapter = new class($pdfBytes, $pdfSha) implements VerifiedDocumentPdfExporter
    {
        public bool $truncate = false;

        public function __construct(
            private readonly string $pdfBytes,
            private readonly string $pdfSha,
        ) {}

        public function converterVersion(): string
        {
            return 'test-pdf/1';
        }

        public function templateVersion(): string
        {
            return 'test-template/2';
        }

        public function export(PdfExportRequest $request): PdfExportResult
        {
            expect($request->sourceFormat)->toBe('docx')
                ->and(hash('sha256', $request->sourceBytes))->toBe($request->sourceSha256);

            if ($this->truncate) {
                return new PdfExportResult('%PDF-1.4', hash('sha256', '%PDF-1.4'));
            }

            return new PdfExportResult($this->pdfBytes, $this->pdfSha, pageCount: 1, diagnostics: ['engine' => 'test-pdf']);
        }
    };
    app()->instance(DocumentPdfExporter::class, $adapter);

    expect($releases->availableFormats())->toBe(['docx', 'pdf']);
    // PDF exchange job succeeds and downloads with application/pdf.
    $job = $exchange->forDrive($ownerDrive)->register($doc, new RegisterExchangeJobInput(
        requestKey: 'pdf-job-ok',
        kind: ExchangeJobKind::Export,
        format: ExchangeFormat::Pdf,
    ))['job'];
    $doneJob = $exchange->forDrive($ownerDrive)->process($job->id);
    expect($doneJob?->diagnosticsReport['pdf']['engine'] ?? null)->toBe('test-pdf');

    $dlJob = $this->get("api/vaulter/v1/documents/{$doc->id}/exchange-jobs/{$job->id}/file")->assertOk();
    expect($dlJob->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($dlJob->streamedContent())->toBe($pdfBytes);
    app()->instance(ContentProtectionPolicy::class, new class implements ContentProtectionPolicy
    {
        private int $downloadChecks = 0;

        public function allowsWrite(DriveContext $context, string $nodeId, string $operation): bool
        {
            return true;
        }

        public function allowsExport(DriveContext $context, string $nodeId, string $format): bool
        {
            return ++$this->downloadChecks !== 2;
        }
    });
    $this->getJson("api/vaulter/v1/documents/{$doc->id}/exchange-jobs/{$job->id}/file")->assertForbidden();

    // PDF release creation + expiry purge also work end-to-end.
    $expiresAt = new DateTimeImmutable('+10 minutes');
    $relRes = $this->withHeaders(['Idempotency-Key' => 'pdf-rel-ok'])
        ->postJson("api/vaulter/v1/documents/{$doc->id}/releases", [
            'revision_id' => $rev->id,
            'format' => 'pdf',
            'expires_at' => $expiresAt->format(DateTimeImmutable::ATOM),
        ])
        ->assertCreated()
        ->assertJsonPath('data.format', 'pdf')
        ->assertJsonPath('data.converter_version', 'test-pdf/1')
        ->assertJsonPath('data.template_version', 'test-template/2')
        ->assertJsonPath('data.docx_sha256', static fn ($value) => is_string($value) && strlen($value) === 64)
        ->assertJsonPath('data.artifact_sha256', $pdfSha);

    $dlRel = $this->get("api/vaulter/v1/documents/{$doc->id}/releases/{$relRes->json('data.id')}/file")->assertOk();
    expect($dlRel->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($dlRel->headers->get('ETag'))->toBe('"'.$pdfSha.'"')
        ->and($dlRel->streamedContent())->toBe($pdfBytes);

    $adapter->truncate = true;
    expect(fn () => $releases->create($doc, $rev, new CreateReleaseInput(format: ExchangeFormat::Pdf)))
        ->toThrow(ExchangeException::class)
        ->and($releases->list($doc))->toHaveCount(1);

    // Changing templateVersion mid-conversion must abort the release with no new artifact.
    $adapter->truncate = false;
    $changing = new class($pdfBytes, $pdfSha) implements VerifiedDocumentPdfExporter
    {
        private string $tplVersion = 'test-template/2';

        public function __construct(
            private readonly string $pdfBytes,
            private readonly string $pdfSha,
        ) {}

        public function converterVersion(): string
        {
            return 'test-pdf/1';
        }

        public function templateVersion(): string
        {
            return $this->tplVersion;
        }

        public function export(PdfExportRequest $request): PdfExportResult
        {
            $this->tplVersion = 'test-template/3';

            return new PdfExportResult($this->pdfBytes, $this->pdfSha, pageCount: 1, diagnostics: ['engine' => 'test-pdf']);
        }
    };
    app()->instance(DocumentPdfExporter::class, $changing);
    expect(fn () => $releases->create($doc, $rev, new CreateReleaseInput(format: ExchangeFormat::Pdf)))
        ->toThrow(ExchangeException::class)
        ->and($releases->list($doc))->toHaveCount(1);

    Carbon::setTestNow(Carbon::instance($expiresAt)->addMinutes(2));
    try {
        expect($exchange->purgeExpiredReleases())->toBe(1);
    } finally {
        Carbon::setTestNow();
    }
});

it('batch-loads release sources and evaluates source ACLs without N+1 queries across a listing page', function (): void {
    $owner = AccessTestHelpers::user(1);
    $reader = AccessTestHelpers::user(2);
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);

    $ownerDrive = app(Vaulter::class)->drive($storage)->actingAs($owner);
    $readerDrive = app(Vaulter::class)->drive($storage)->actingAs($reader);
    $docs = app(DocumentsManager::class)->in($ownerDrive);

    $reportNode = $docs->create('batch-report', 'vaulter/rich-text', releaseDocWithWorkbookRef());
    $rev = $docs->snapshot($reportNode, 'Snapshot 1');
    $sheetA = $ownerDrive->folders()->create('sheet-a');
    $sheetB = $ownerDrive->folders()->create('sheet-b');

    AccessTestHelpers::grant($reportNode, RoleRegistry::READER, scope: GrantScope::Item, subjectId: 2);
    AccessTestHelpers::grant($sheetA, RoleRegistry::READER, scope: GrantScope::Item, subjectId: 2);
    $grantB = AccessTestHelpers::grant($sheetB, RoleRegistry::READER, scope: GrantScope::Item, subjectId: 2);

    $currentSourceNode = $sheetA->id;
    app()->instance(EmbeddedSourceResolver::class, new class($currentSourceNode) implements EmbeddedSourceResolver
    {
        public function __construct(public string $sourceNodeId) {}

        public function resolveForDocument(DriveContext $context, array $document, int|string $nodeId): array
        {
            return [
                new ResolvedEmbeddedSource(
                    sourceKey: 'https://office.vaulter.test/sheets/src_wb?cell=Summary!B4',
                    sourceKind: 'sheets.workbook_ref',
                    sourceNodeId: $this->sourceNodeId,
                    sourceRevisionId: 'rev-1',
                    sourceSelector: ['sheet' => 'Summary', 'cell' => 'B4'],
                    displayText: '$100',
                    resolvedPayload: ['formatted' => '$100'],
                    valueSha256: hash('sha256', '$100'),
                ),
            ];
        }
    });

    $ownerReleases = app(ExchangeManager::class)->releases($ownerDrive);
    $readerReleases = app(ExchangeManager::class)->releases($readerDrive);

    $ownerReleases->create($reportNode, $rev, new CreateReleaseInput(title: 'Release 1'));

    $conn = app(VaulterDatabase::class)->connection();
    $conn->flushQueryLog();
    $conn->enableQueryLog();
    try {
        expect($readerReleases->list($reportNode))->toHaveCount(1);
        $queriesForOne = count($conn->getQueryLog());

        // Create 5 more releases across two distinct source nodes (6 total).
        for ($i = 2; $i <= 4; $i++) {
            $ownerReleases->create($reportNode, $rev, new CreateReleaseInput(title: 'Release '.$i));
        }
        $resolver = app(EmbeddedSourceResolver::class);
        $resolver->sourceNodeId = $sheetB->id;
        for ($i = 5; $i <= 6; $i++) {
            $ownerReleases->create($reportNode, $rev, new CreateReleaseInput(title: 'Release '.$i));
        }

        $conn->flushQueryLog();
        expect($readerReleases->list($reportNode))->toHaveCount(6);
        $queriesForSix = count($conn->getQueryLog());

        // Constant query count (no N+1 per release or per source).
        expect($queriesForSix)->toBe($queriesForOne);
    } finally {
        $conn->disableQueryLog();
    }

    // Revoking sheetB hides only the 2 releases referencing sheetB while keeping the 4 sheetA releases visible.
    $ownerDrive->access()->revoke($sheetB->id, $grantB->id);
    expect($readerReleases->list($reportNode))->toHaveCount(4);

    // Trashing sheetA hides the remaining 4 releases even for the owner.
    $ownerDrive->nodes()->trash($sheetA->id);
    expect($ownerReleases->list($reportNode))->toHaveCount(2);
    $ownerDrive->trash()->restore($sheetA->id);

    // Non-batch custom EmbeddedSourceAccessPolicy is still deduplicated across repeated sources on the page.
    $calls = 0;
    app()->forgetScopedInstances();
    app()->instance(EmbeddedSourceAccessPolicy::class, new class($calls) implements EmbeddedSourceAccessPolicy
    {
        public function __construct(public int &$calls) {}

        public function allowsSource(DriveContext $context, string $sourceKind, string $sourceNodeId, ?string $sourceRevisionId, array $sourceSelector): bool
        {
            $this->calls++;

            return true;
        }
    });
    expect(app(ExchangeManager::class)->releases($ownerDrive)->list($reportNode))->toHaveCount(6)
        ->and($calls)->toBe(2);
});

it('exposes persistent_worker in the shipped exchange configuration file', function (): void {
    /** @var array<string, mixed> $config */
    $config = require dirname(__DIR__, 2).'/config/vaulter-editor-pro-exchange.php';

    expect($config)->toHaveKey('persistent_worker')
        ->and($config['persistent_worker'])->toBeFalse()
        ->and(ExchangeOptions::fromArray($config)->persistentWorker)->toBeFalse()
        ->and(ExchangeOptions::fromArray([...$config, 'persistent_worker' => true])->persistentWorker)->toBeTrue();
});

<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Documents\Exceptions\DocumentRevisionNotFoundException;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Contracts\DocumentPdfExporter;
use Vaulter\EditorPro\Contracts\EmbeddedSourceAccessPolicy;
use Vaulter\EditorPro\Contracts\EmbeddedSourceResolver;
use Vaulter\EditorPro\Contracts\PdfExportRequest;
use Vaulter\EditorPro\Contracts\PdfExportResult;
use Vaulter\EditorPro\Contracts\VerifiedDocumentPdfExporter;
use Vaulter\EditorPro\Exchange\Data\CreateReleaseInput;
use Vaulter\EditorPro\Exchange\Enums\ExchangeFormat;
use Vaulter\EditorPro\Exchange\Events\ReleaseSourceDenied;
use Vaulter\EditorPro\Exchange\Exceptions\ExchangeException;
use Vaulter\EditorPro\Exchange\ExchangeManager;
use Vaulter\EditorPro\Exchange\Policies\WorkbookReleaseSources;
use Vaulter\EditorPro\Exchange\Tests\TestCase;
use Vaulter\EditorPro\Review\Data\ApprovalSourceInput;
use Vaulter\EditorPro\Review\Data\BindRevisionApprovalInput;
use Vaulter\EditorPro\Review\Data\RecordApprovalOutcomeInput;
use Vaulter\EditorPro\Review\Enums\ApprovalState;
use Vaulter\EditorPro\Review\Exceptions\RevisionApprovalConflictException;
use Vaulter\EditorPro\Review\ReviewManager;
use Vaulter\Sheets\Content\WorkbookCodec;
use Vaulter\Sheets\Operations\DriveWorkbookReviewSource;
use Vaulter\Sheets\Operations\WorkbookReviewSource;
use Vaulter\Testing\Concurrency\ForkRace;

uses(TestCase::class, DatabaseMigrations::class);

// This extra integration profile needs the optional Sheets module and both real runtimes.
if (! class_exists(WorkbookReviewSource::class)) {
    return;
}

beforeEach(function (): void {
    config()->set('vaulter-editor-pro-exchange.formats', ['docx', 'pdf']);
    config()->set('vaulter-documents.revisions.limit', 1);
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);
    $user = AccessTestHelpers::user(1);
    $this->actingAs($user);
    $drive = app(Vaulter::class)->drive($storage)->actingAs($user);
    $this->docs = app(DocumentsManager::class)->in($drive);
    $workbook = WorkbookCodec::blank()->toArray();
    $sheet = $workbook['native']['sheetOrder'][0];
    $workbook['native']['sheets'][$sheet]['cellData'] = [
        ['0' => ['v' => 'Amount', 't' => 1]],
        ['0' => ['v' => 41, 't' => 2]],
    ];
    $workbook['tables'] = [[
        'table_id' => 'budget', 'sheet_id' => $sheet, 'header_row' => 1,
        'columns' => [['column_id' => 'amount', 'column' => 1]],
        'rows' => [['row_id' => 'total', 'row' => 2]],
    ]];
    $this->sheet = $sheet;
    $this->book = $this->docs->create('Budget', 'vaulter/spreadsheet', $workbook);
    $this->checkpoint = $this->docs->snapshot($this->book, 'Total 41');
    $this->frozen = $drive->extension(DriveWorkbookReviewSource::class)->freeze(
        $this->book->id, $this->checkpoint->id, $sheet, 'budget', ['total'], ['amount'],
    );
    $href = "https://office.example/office/workbooks/{$this->book->id}/tables/budget?rows=total&cols=amount&sheet={$sheet}&rev={$this->checkpoint->id}";
    $this->text = $this->docs->create('Budget report', 'vaulter/rich-text', [
        'type' => 'doc', 'content' => [[
            'type' => 'paragraph', 'attrs' => ['blockId' => 'budget'],
            'content' => [['type' => 'text', 'text' => 'Pending', 'marks' => [['type' => 'link', 'attrs' => ['href' => $href]]]]],
        ]],
    ]);
    $this->revision = $this->docs->snapshot($this->text, 'For approval');
    $this->workflow = app(ReviewManager::class)->approvals(app(Vaulter::class)->drive($storage)->asSystem('workflow'));
    $this->approvals = app(ReviewManager::class)->approvals($drive);
    $this->holds = app(ReviewManager::class)->holds($drive);
    $this->assignment = new BindRevisionApprovalInput(
        'workflow', 'budget', 'user:1', sources: [new ApprovalSourceInput(...$this->frozen)], retainUntil: new DateTimeImmutable('+1 day'),
    );
    app()->instance(EmbeddedSourceResolver::class, new WorkbookReleaseSources(
        app(WorkbookReviewSource::class)->freeze(...), 'https://office.example',
    ));
    $this->drive = $drive;
});

it('audits a workbook permission lost during conversion and publishes no artifact', function (): void {
    Event::fake([ReleaseSourceDenied::class]);
    app()->instance(EmbeddedSourceAccessPolicy::class, new class implements EmbeddedSourceAccessPolicy
    {
        private int $calls = 0;

        public function allowsSource(DriveContext $context, string $sourceKind, string $sourceNodeId, ?string $sourceRevisionId, array $sourceSelector): bool
        {
            return ++$this->calls === 1;
        }
    });
    $releases = app(ExchangeManager::class)->releases($this->drive);
    expect(fn () => $releases->create($this->text, $this->revision))->toThrow(ExchangeException::class)
        ->and(DB::table(app(DatabaseOptions::class)->table('document_releases'))->count())->toBe(0);
    Event::assertDispatched(ReleaseSourceDenied::class, static fn (ReleaseSourceDenied $event): bool => get_object_vars($event) === [
        'releaseId' => null, 'operation' => 'create',
    ]);
})->group('office-sheets');

it('keeps the approved 41 through new text and a live 44 until both retention reasons end', function (bool $releaseFirst): void {
    $this->releases = app(ExchangeManager::class)->releases($this->drive);
    $changed = $this->frozen;
    $changed['resolvedValue']['calculated_position']++;
    expect(fn () => $this->approvals->bind($this->text, $this->revision, new BindRevisionApprovalInput(
        'workflow', 'tampered', 'user:1', sources: [new ApprovalSourceInput(...$changed)],
    )))->toThrow(RevisionApprovalConflictException::class);
    $binding = $this->approvals->bind($this->text, $this->revision, $this->assignment);
    $this->workflow->recordOutcome($this->text, $binding->id, new RecordApprovalOutcomeInput(
        ApprovalState::Approved, 2, hash('sha256', 'budget:2'),
    ));
    $input = new CreateReleaseInput(approvalId: $binding->id);
    $release = $this->releases->create($this->text, $this->revision, $input);
    $download = function () use ($release): string {
        $file = $this->releases->download($this->text, $release->id);
        try {
            return stream_get_contents($file->stream);
        } finally {
            fclose($file->stream);
        }
    };
    $original = $download();
    expect(hash('sha256', $original))->toBe($release->artifactSha256)
        ->and($release->sources[0]->displayText)->toBe('41')
        ->and($release->sources[0]->valueSha256)->toBe($this->frozen['valueSha256']);

    $url = '/api/vaulter-sheets/v1/workbooks/'.$this->book->id;
    $head = $this->getJson($url)->assertOk();
    $this->postJson($url.'/commands', [
        'command_id' => 'edit-total', 'expected_generation' => $head->json('data.marker.generation'), 'policy' => 'exact_base',
        'commands' => [['kind' => 'set_number', 'sheet_id' => $this->sheet, 'row' => 2, 'column' => 1, 'expected' => ['number' => 41], 'value' => 44]],
    ], ['If-Match' => $head->headers->get('ETag')])->assertOk();
    $this->getJson($url)->assertOk()->assertJsonPath("data.workbook.native.sheets.{$this->sheet}.cellData.1.0.v", 44);
    $this->docs->update($this->text, ['type' => 'doc', 'content' => [[
        'type' => 'paragraph', 'attrs' => ['blockId' => 'budget'], 'content' => [['type' => 'text', 'text' => 'Later draft']],
    ]]], $this->revision->stateVersion);
    expect($download())->toBe($original)
        ->and($this->releases->find($this->text, $release->id)->createdAt)->toEqual($release->createdAt);
    $second = $this->releases->create($this->text, $this->revision, $input);
    $file = $this->releases->download($this->text, $second->id);
    $path = tempnam(sys_get_temp_dir(), 'budget-');
    try {
        file_put_contents($path, $file->stream);
        $zip = new ZipArchive;
        expect($zip->open($path))->toBeTrue();
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();
        expect($xml)->toContain('>41<')->not->toContain('>44<', 'Later draft', 'Pending');
    } finally {
        fclose($file->stream);
        unlink($path);
    }
    $this->releases->revoke($this->text, $second->id);

    // Verify the exact input delivered to the host converter, independently of its PDF engine.
    expect($this->releases->availableFormats())->toBe(['docx']);
    $renderer = new class implements VerifiedDocumentPdfExporter
    {
        public string $inputDigest = '';

        public function converterVersion(): string
        {
            return 'test-pdf/1';
        }

        public function templateVersion(): string
        {
            return 'budget/1';
        }

        public function export(PdfExportRequest $request): PdfExportResult
        {
            $path = tempnam(sys_get_temp_dir(), 'budget-pdf-');
            try {
                file_put_contents($path, $request->sourceBytes);
                $this->inputDigest = hash('sha256', $request->sourceBytes);
                $zip = new ZipArchive;
                expect($zip->open($path))->toBeTrue();
                $xml = $zip->getFromName('word/document.xml');
                $zip->close();
                expect($xml)->toContain('>41<')->not->toContain('>44<', 'Later draft', 'Pending');
            } finally {
                unlink($path);
            }
            $bytes = "%PDF-1.4\n% Budget: 41\n%%EOF\n";

            return new PdfExportResult($bytes, hash('sha256', $bytes));
        }
    };
    app()->instance(DocumentPdfExporter::class, $renderer);
    $pdf = $this->releases->create($this->text, $this->revision, new CreateReleaseInput(
        format: ExchangeFormat::Pdf, approvalId: $binding->id,
    ));
    expect($pdf->revisionId)->toBe($release->revisionId)
        ->and($pdf->sources[0]->valueSha256)->toBe($release->sources[0]->valueSha256)
        ->and($pdf->docxSha256)->toBe($renderer->inputDigest);
    $this->releases->revoke($this->text, $pdf->id);
    expect(fn () => $this->releases->download($this->text, $pdf->id))->toThrow(ExchangeException::class);

    $prune = function (): void {
        $this->docs->snapshot($this->book, 'Another revision');
        $this->docs->snapshot($this->book, 'New head');
    };
    $withdraw = fn () => $this->releases->revoke($this->text, $release->id);
    $finish = fn () => $this->workflow->releaseRetention($this->text, $binding->id);
    $prune();
    expect($this->docs->content($this->book, $this->checkpoint)->revision->id)->toBe($this->checkpoint->id);
    $releaseFirst ? $withdraw() : $finish();
    $prune();
    expect($this->docs->content($this->book, $this->checkpoint)->revision->id)->toBe($this->checkpoint->id);
    $releaseFirst ? $finish() : $withdraw();
    $prune();
    expect(fn () => $this->docs->content($this->book, $this->checkpoint))->toThrow(DocumentRevisionNotFoundException::class);
})->with([true, false])->group('office-sheets');

it('serializes a workbook prune against a reference from another document', function (string $owner): void {
    ForkRace::skipUnlessSupported($this);
    $this->releases = app(ExchangeManager::class)->releases($this->drive);
    $this->docs->snapshot($this->book, 'Head');
    $results = ForkRace::run([
        function () use ($owner): string {
            try {
                return $owner === 'assignment'
                    ? $this->approvals->bind($this->text, $this->revision, $this->assignment)->id
                    : $this->releases->create($this->text, $this->revision)->id;
            } catch (RevisionApprovalConflictException|ExchangeException|DocumentRevisionNotFoundException) {
                return 'pruned';
            }
        },
        fn (): string => $this->docs->snapshot($this->book, 'Triggers prune')->id,
    ]);
    expect(array_column($results, 'message'))->toBe([null, null]);
    $rows = $owner === 'assignment' ? $this->approvals->list($this->text) : $this->releases->list($this->text);
    if ($results[0]->value === 'pruned') {
        expect($rows)->toBe([])
            ->and(fn () => $this->docs->content($this->book, $this->checkpoint))->toThrow(DocumentRevisionNotFoundException::class);

        return;
    }
    expect($rows[0]->id)->toBe($results[0]->value)
        ->and($this->docs->content($this->book, $this->checkpoint)->revision->id)->toBe($this->checkpoint->id);
})->with(['assignment', 'release'])->group('office-sheets', 'engine:pgsql');

it('suspends PDF release when renderer qualification returns empty version on Cyrillic act', function (): void {
    $releases = app(ExchangeManager::class)->releases($this->drive);
    app()->instance(DocumentPdfExporter::class, new class implements VerifiedDocumentPdfExporter
    {
        public function converterVersion(): string
        {
            return '';
        }

        public function templateVersion(): string
        {
            return 'act-template/1';
        }

        public function export(PdfExportRequest $request): PdfExportResult
        {
            throw new LogicException('Suspended renderer must not execute on Итого 12 345,67 ₽.');
        }
    });

    expect($releases->availableFormats())->toBe(['docx'])
        ->and(fn () => $releases->create($this->text, $this->revision, new CreateReleaseInput(format: ExchangeFormat::Pdf)))
        ->toThrow(ExchangeException::class)
        ->and(DB::table(app(DatabaseOptions::class)->table('document_releases'))->count())->toBe(0);
})->group('office-sheets');

<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Vaulter\Documents\Content\TipTap\TipTapCodec;
use Vaulter\Documents\Content\TipTap\TipTapContent;
use Vaulter\Documents\Content\TipTap\TipTapSchema;
use Vaulter\Documents\Contracts\DocumentCodec;
use Vaulter\Documents\Contracts\DocumentContent;
use Vaulter\Documents\Contracts\DocumentType;
use Vaulter\Documents\Data\Types\DocumentFeatures;
use Vaulter\Documents\Data\Types\DocumentViewer;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Documents\Types\DocumentTypeRegistry;
use Vaulter\Documents\Types\MarkdownDocumentType;
use Vaulter\Documents\Types\RichTextDocumentType;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Contracts\ReleaseArtifactRenderer;
use Vaulter\EditorPro\Contracts\ReleaseArtifactRenderRequest;
use Vaulter\EditorPro\Contracts\ReleaseArtifactRenderResult;
use Vaulter\EditorPro\Exchange\Data\CreateReleaseInput;
use Vaulter\EditorPro\Exchange\Enums\ExchangeFormat;
use Vaulter\EditorPro\Exchange\Exceptions\ExchangeException;
use Vaulter\EditorPro\Exchange\ExchangeManager;
use Vaulter\EditorPro\Exchange\Runtime\ReleaseArtifactRendererRegistry;
use Vaulter\EditorPro\Exchange\Tests\TestCase;
use Vaulter\EditorPro\Review\Data\BindRevisionApprovalInput;
use Vaulter\EditorPro\Review\Data\RecordApprovalOutcomeInput;
use Vaulter\EditorPro\Review\Enums\ApprovalState;
use Vaulter\EditorPro\Review\ReviewManager;

uses(TestCase::class, DatabaseMigrations::class);

final readonly class TestOfficeDocType implements DocumentType
{
    public function __construct(private string $typeKey) {}

    public function key(): string
    {
        return $this->typeKey;
    }

    public function label(): string
    {
        return $this->typeKey;
    }

    public function schemaVersion(): int
    {
        return 1;
    }

    public function codec(): DocumentCodec
    {
        return new TipTapCodec(TipTapSchema::markdown());
    }

    public function defaultContent(): DocumentContent
    {
        return TipTapContent::empty();
    }

    public function viewer(): DocumentViewer
    {
        return new DocumentViewer(key: $this->typeKey);
    }

    public function features(): DocumentFeatures
    {
        return new DocumentFeatures(editable: true, previewable: true, thumbnailable: false, downloadable: true);
    }
}

final readonly class TestOfficeReleaseRenderer implements ReleaseArtifactRenderer
{
    public function __construct(
        private string $docType,
        private string $targetFormat,
        private string $mime,
        private string $ext,
        private string $payloadPrefix,
        private ?string $forceSha256 = null,
    ) {}

    public function documentType(): string
    {
        return $this->docType;
    }

    public function format(): string
    {
        return $this->targetFormat;
    }

    public function mimeType(): string
    {
        return $this->mime;
    }

    public function extension(): string
    {
        return $this->ext;
    }

    public function render(ReleaseArtifactRenderRequest $request): ReleaseArtifactRenderResult
    {
        $bytes = $this->payloadPrefix.':'.$request->documentType.':'.$request->format.':'.($request->title ?? 'untitled');
        $sha = $this->forceSha256 ?? hash('sha256', $bytes);

        return new ReleaseArtifactRenderResult(
            bytes: $bytes,
            sha256: $sha,
            mimeType: $this->mime,
            extension: $this->ext,
            converterVersion: $this->docType.'-renderer/1.0',
            templateVersion: 'profile:'.$request->profileId,
        );
    }
}

function registerOfficeTestDocumentTypes(): void
{
    $registry = new DocumentTypeRegistry(app());
    $registry->register(RichTextDocumentType::class);
    $registry->register(MarkdownDocumentType::class);
    foreach (['office/slides', 'office/board', 'office/html', 'office/pdf'] as $key) {
        $registry->register(new TestOfficeDocType($key));
    }
    $registry->freeze();
    app()->instance(DocumentTypeRegistry::class, $registry);
}

it('resolves ReleaseArtifactRenderer keyed by (documentType, format) for Vaulter Office types', function (): void {
    $registry = new ReleaseArtifactRendererRegistry([
        new TestOfficeReleaseRenderer('vaulter/slides', 'pptx', 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'pptx', 'PPTX'),
        new TestOfficeReleaseRenderer('vaulter/board', 'svg', 'image/svg+xml', 'svg', '<svg/>'),
        new TestOfficeReleaseRenderer('vaulter/html', 'html', 'text/html; charset=utf-8', 'html', '<html/>'),
        new TestOfficeReleaseRenderer('vaulter/pdf', 'pdf', 'application/pdf', 'pdf', '%PDF-1.7'),
    ]);

    expect($registry->has('vaulter/slides', 'pptx'))->toBeTrue()
        ->and($registry->has('vaulter/board', 'svg'))->toBeTrue()
        ->and($registry->has('vaulter/html', 'html'))->toBeTrue()
        ->and($registry->has('vaulter/pdf', 'pdf'))->toBeTrue()
        ->and($registry->has('vaulter/slides', 'svg'))->toBeFalse()
        ->and($registry->formats('vaulter/slides'))->toBe(['pptx'])
        ->and($registry->mimeTypeForFormat('pptx', 'vaulter/slides'))->toBe('application/vnd.openxmlformats-officedocument.presentationml.presentation')
        ->and($registry->extensionForFormat('svg', 'vaulter/board'))->toBe('svg');
});

it('emits governed releases for Slides, Board, HTML, and PDF via ReleaseArtifactRenderer SPI while keeping rich-text default', function (): void {
    app()->forgetScopedInstances();
    registerOfficeTestDocumentTypes();

    $renderers = [
        'slides_pptx' => new TestOfficeReleaseRenderer(
            'office/slides',
            'pptx',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'pptx',
            'PPTX-BYTES',
        ),
        'board_svg' => new TestOfficeReleaseRenderer(
            'office/board',
            'svg',
            'image/svg+xml',
            'svg',
            '<svg>board</svg>',
        ),
        'html_html' => new TestOfficeReleaseRenderer(
            'office/html',
            'html',
            'text/html; charset=utf-8',
            'html',
            '<!doctype html><p>ok</p>',
        ),
        'pdf_pdf' => new TestOfficeReleaseRenderer(
            'office/pdf',
            'pdf',
            'application/pdf',
            'pdf',
            "%PDF-1.7\n%%EOF\n",
        ),
    ];
    foreach ($renderers as $name => $renderer) {
        $serviceId = 'test.release_renderer.'.$name;
        app()->instance($serviceId, $renderer);
        app()->tag($serviceId, ReleaseArtifactRendererRegistry::TAG);
    }

    $owner = AccessTestHelpers::user(1);
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);
    $drive = app(Vaulter::class)->drive($storage)->actingAs($owner);
    $docs = app(DocumentsManager::class)->in($drive);
    $releases = app(ExchangeManager::class)->releases($drive);

    expect($releases->availableFormats())->toContain('docx', 'pptx', 'svg', 'html', 'pdf')
        ->and($releases->availableFormats('office/slides'))->toBe(['pptx'])
        ->and($releases->availableFormats('office/board'))->toBe(['svg'])
        ->and($releases->availableFormats('vaulter/rich-text'))->toBe(['docx']);

    // 1. Slides PPTX release via HTTP POST + idempotent replay + custom MIME/extension download.
    $deck = $docs->create('Q4-Deck', 'office/slides');
    $deckRev = $docs->snapshot($deck, 'Deck v1');

    $this->actingAs($owner);
    $httpRes = $this->withHeaders(['Idempotency-Key' => 'slides-release-1'])
        ->postJson("api/vaulter/v1/documents/{$deck->id}/releases", [
            'revision_id' => $deckRev->id,
            'format' => 'pptx',
            'title' => 'Board Deck Q4',
        ])
        ->assertCreated()
        ->assertJsonPath('data.format', 'pptx')
        ->assertJsonPath('data.converter_version', 'office/slides-renderer/1.0');

    $slidesReleaseId = (string) $httpRes->json('data.id');
    $replayRes = $this->withHeaders(['Idempotency-Key' => 'slides-release-1'])
        ->postJson("api/vaulter/v1/documents/{$deck->id}/releases", [
            'revision_id' => $deckRev->id,
            'format' => 'pptx',
            'title' => 'Board Deck Q4',
        ])
        ->assertCreated();
    expect($replayRes->headers->get('Idempotent-Replayed'))->toBe('true')
        ->and($replayRes->json('data.id'))->toBe($slidesReleaseId);

    $slidesDownload = $releases->download($deck, $slidesReleaseId);
    $slidesBytes = stream_get_contents($slidesDownload->stream);
    fclose($slidesDownload->stream);
    expect($slidesDownload->mimeType)->toBe('application/vnd.openxmlformats-officedocument.presentationml.presentation')
        ->and($slidesDownload->filename)->toBe('Board-Deck-Q4.pptx')
        ->and($slidesBytes)->toBe('PPTX-BYTES:office/slides:pptx:Board Deck Q4');

    // 2. Board SVG and HTML releases via PHP API.
    $board = $docs->create('Architecture-Board', 'office/board');
    $boardRelease = $releases->create($board, null, new CreateReleaseInput(format: 'svg', title: 'Diagram v1'));
    $boardDownload = $releases->download($board, $boardRelease->id);
    fclose($boardDownload->stream);
    expect($boardRelease->format)->toBe('svg')
        ->and($boardDownload->mimeType)->toBe('image/svg+xml')
        ->and($boardDownload->filename)->toBe('Diagram-v1.svg');

    $html = $docs->create('Handbook', 'office/html');
    $htmlRelease = $releases->create($html, null, new CreateReleaseInput(format: 'html', title: 'Handbook'));
    $htmlDownload = $releases->download($html, $htmlRelease->id);
    fclose($htmlDownload->stream);
    expect($htmlRelease->formatName())->toBe('html')
        ->and($htmlDownload->mimeType)->toBe('text/html; charset=utf-8')
        ->and($htmlDownload->filename)->toBe('Handbook.html');

    // 3. PDF document release bound to an approved revision hold!
    $pdfDoc = $docs->create('Signed-Contract', 'office/pdf');
    $pdfRev = $docs->snapshot($pdfDoc, 'Contract v1');
    $review = app(ReviewManager::class);
    $approval = $review->approvals($drive)->bind($pdfDoc, $pdfRev, new BindRevisionApprovalInput('workflows', 'pdf-signoff', 'user:1'));
    $review->approvals(app(Vaulter::class)->drive($storage)->asSystem('workflow'))->recordOutcome($pdfDoc, $approval->id, new RecordApprovalOutcomeInput(
        ApprovalState::Approved, 2, hash('sha256', 'pdf-approved'),
    ));
    $pdfRelease = $releases->create($pdfDoc, $pdfRev, new CreateReleaseInput(format: ExchangeFormat::Pdf, approvalId: $approval->id));
    expect($pdfRelease->format)->toBe(ExchangeFormat::Pdf)
        ->and($pdfRelease->holdId)->toBe($approval->holdId);

    // 4. Unregistered (documentType, format) pair fails cleanly (e.g. Slides asked for 'svg' -> unsupported_document_type).
    expect(fn () => $releases->create($deck, $deckRev, new CreateReleaseInput(format: 'svg')))
        ->toThrow(ExchangeException::class);

    // 5. Default vaulter/rich-text still routes through DocxExchangeRuntime cleanly and rejects disabled 'pdf'.
    $richDoc = $docs->create('Rich-Memo', 'vaulter/rich-text', [
        'type' => 'doc',
        'content' => [['type' => 'paragraph', 'attrs' => ['blockId' => 'blk_1'], 'content' => [['type' => 'text', 'text' => 'Memo']]]],
    ]);
    $richRelease = $releases->create($richDoc, null, new CreateReleaseInput(format: ExchangeFormat::Docx, title: 'Memo'));
    $richDownload = $releases->download($richDoc, $richRelease->id);
    fclose($richDownload->stream);
    expect($richRelease->format)->toBe(ExchangeFormat::Docx)
        ->and($richDownload->mimeType)->toBe('application/vnd.openxmlformats-officedocument.wordprocessingml.document')
        ->and($richDownload->filename)->toBe('Memo.docx');

    // Rich-text PDF remains disabled because neither config 'pdf' nor a ('vaulter/rich-text', 'pdf') renderer is registered.
    expect(fn () => $releases->create($richDoc, null, new CreateReleaseInput(format: ExchangeFormat::Pdf)))
        ->toThrow(ExchangeException::class);
});

it('rejects ReleaseArtifactRenderer output with a digest mismatch or size over max_export_bytes', function (): void {
    config()->set('vaulter-editor-pro-exchange.max_export_bytes', 64);
    app()->forgetScopedInstances();
    registerOfficeTestDocumentTypes();

    app()->instance('test.bad_sha_renderer', new TestOfficeReleaseRenderer(
        'office/slides',
        'pptx',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'pptx',
        'tiny',
        forceSha256: str_repeat('0', 64),
    ));
    app()->tag('test.bad_sha_renderer', ReleaseArtifactRendererRegistry::TAG);

    app()->instance('test.oversized_renderer', new TestOfficeReleaseRenderer(
        'office/board',
        'svg',
        'image/svg+xml',
        'svg',
        str_repeat('X', 128),
    ));
    app()->tag('test.oversized_renderer', ReleaseArtifactRendererRegistry::TAG);

    $owner = AccessTestHelpers::user(1);
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);
    $drive = app(Vaulter::class)->drive($storage)->actingAs($owner);
    $docs = app(DocumentsManager::class)->in($drive);
    $releases = app(ExchangeManager::class)->releases($drive);

    $deck = $docs->create('Bad-Sha-Deck', 'office/slides');
    expect(fn () => $releases->create($deck, null, new CreateReleaseInput(format: 'pptx')))
        ->toThrow(ExchangeException::class, 'artifact_digest_mismatch');

    $board = $docs->create('Oversized-Board', 'office/board');
    expect(fn () => $releases->create($board, null, new CreateReleaseInput(format: 'svg')))
        ->toThrow(ExchangeException::class, 'export_size_limit');
});

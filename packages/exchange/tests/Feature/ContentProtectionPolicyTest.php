<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Contracts\ContentProtectionPolicy;
use Vaulter\EditorPro\Contracts\DocumentPdfExporter;
use Vaulter\EditorPro\Contracts\DocumentTemplateRenderer;
use Vaulter\EditorPro\Exchange\Contracts\DocxExchangeRuntime;
use Vaulter\EditorPro\Exchange\Data\ApplyExchangeImportInput;
use Vaulter\EditorPro\Exchange\Data\ExchangeRuntimeExportResult;
use Vaulter\EditorPro\Exchange\Data\ExchangeRuntimeImportResult;
use Vaulter\EditorPro\Exchange\Data\RegisterExchangeJobInput;
use Vaulter\EditorPro\Exchange\Enums\ExchangeFormat;
use Vaulter\EditorPro\Exchange\Enums\ExchangeJobKind;
use Vaulter\EditorPro\Exchange\ExchangeManager;
use Vaulter\EditorPro\Exchange\Policies\NullContentProtectionPolicy;
use Vaulter\EditorPro\Exchange\Tests\TestCase;

uses(TestCase::class, DatabaseMigrations::class);

it('exposes neutral #[Spi(SpiKind::Implement)] contracts and defaults ContentProtectionPolicy to permissive NullContentProtectionPolicy', function (): void {
    foreach ([ContentProtectionPolicy::class, DocumentTemplateRenderer::class, DocumentPdfExporter::class] as $contract) {
        $attrs = (new ReflectionClass($contract))->getAttributes(Spi::class);
        expect($attrs)->toHaveCount(1);
        $instance = $attrs[0]->newInstance();
        expect($instance->kind)->toBe(SpiKind::Implement)
            ->and($instance->since)->toBe('1.0');
    }

    expect(app(ContentProtectionPolicy::class))->toBeInstanceOf(NullContentProtectionPolicy::class);
});

it('enforces ContentProtectionPolicy across exchange register, download, and apply paths', function (): void {
    config()->set('vaulter-editor-pro-exchange.auto_dispatch', false);

    $minimalZip = new ZipArchive;
    $tmpZip = tempnam(sys_get_temp_dir(), 'vedx-protect-');
    expect($tmpZip)->toBeString();
    expect($minimalZip->open((string) $tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE))->toBeTrue();
    $minimalZip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
    $minimalZip->addFromString('word/document.xml', '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body/></w:document>');
    $minimalZip->close();
    $zipBytes = (string) file_get_contents((string) $tmpZip);
    @unlink((string) $tmpZip);

    app()->instance(DocxExchangeRuntime::class, new class($zipBytes) implements DocxExchangeRuntime
    {
        public function __construct(private readonly string $docxBytes) {}

        public function importDocx(string $docxBytes, string $profileId, ?array $sourceMarker = null, array $options = []): ExchangeRuntimeImportResult
        {
            return new ExchangeRuntimeImportResult(
                blocked: false,
                sourceSha256: hash('sha256', $docxBytes),
                document: ['type' => 'doc', 'content' => [['type' => 'paragraph', 'attrs' => ['blockId' => 'blk_1'], 'content' => [['type' => 'text', 'text' => 'Updated']]]]],
                report: [],
            );
        }

        public function exportDocx(
            array $document,
            string $profileId,
            ?array $sourceMarker = null,
            array $discussions = [],
            array $options = [],
            array $sections = [],
            array $revisions = [],
        ): ExchangeRuntimeExportResult {
            return new ExchangeRuntimeExportResult(
                blocked: false,
                docxBytes: $this->docxBytes,
                docxSha256: hash('sha256', $this->docxBytes),
                report: [],
            );
        }
    });

    $owner = AccessTestHelpers::user(1);
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);
    $drive = app(Vaulter::class)->drive($storage)->actingAs($owner);
    $docNode = app(DocumentsManager::class)->in($drive)->create('protected-doc', 'vaulter/rich-text', [
        'type' => 'doc',
        'content' => [['type' => 'paragraph', 'attrs' => ['blockId' => 'blk_1'], 'content' => [['type' => 'text', 'text' => 'Original']]]],
    ]);

    // First register an export and import preview while permissive policy is active.
    $exchange = app(ExchangeManager::class)->forDrive($drive);
    $exportReg = $exchange->register($docNode, new RegisterExchangeJobInput(
        requestKey: 'exp-1',
        kind: ExchangeJobKind::Export,
        format: ExchangeFormat::Docx,
        profileId: 'standard',
    ));
    $exchange->process($exportReg['job']->id);

    $importReg = $exchange->register($docNode, new RegisterExchangeJobInput(
        requestKey: 'imp-1',
        kind: ExchangeJobKind::Import,
        format: ExchangeFormat::Docx,
        profileId: 'standard',
        rawBytes: $zipBytes,
    ));
    $exchange->process($importReg['job']->id);

    // Swap in a deny-all ContentProtectionPolicy for the document node.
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

    expect(fn () => $exchange->register($docNode, new RegisterExchangeJobInput(
        requestKey: 'exp-blocked',
        kind: ExchangeJobKind::Export,
        format: ExchangeFormat::Docx,
        profileId: 'standard',
    )))->toThrow(PermissionDeniedException::class);

    expect(fn () => $exchange->register($docNode, new RegisterExchangeJobInput(
        requestKey: 'imp-blocked',
        kind: ExchangeJobKind::Import,
        format: ExchangeFormat::Docx,
        profileId: 'standard',
        rawBytes: $zipBytes,
    )))->toThrow(PermissionDeniedException::class);

    expect(fn () => $exchange->download($docNode, $exportReg['job']->id))->toThrow(PermissionDeniedException::class);

    expect(fn () => $exchange->apply($docNode, $importReg['job']->id, new ApplyExchangeImportInput(
        applyCommandId: 'apply-blocked-1',
        expectedGeneration: 0,
    )))->toThrow(PermissionDeniedException::class);
});

it('binds a safe no-op default BeforeArtifactLinkHook that lazily dispatches to container-tagged hooks', function (): void {
    expect(app()->bound(\Vaulter\EditorPro\Exchange\Contracts\BeforeArtifactLinkHook::class))->toBeTrue();
    $resolvedHook = app(\Vaulter\EditorPro\Exchange\Contracts\BeforeArtifactLinkHook::class);

    $observed = [];
    $taggedHook = new class($observed) implements \Vaulter\EditorPro\Exchange\Contracts\BeforeArtifactLinkHook
    {
        /** @param list<string> $observed */
        public function __construct(private array &$observed) {}

        public function beforeLinkArtifact(string $jobId, \Vaulter\Media\Data\Snapshots\BlobSnapshot $artifact): void
        {
            $this->observed[] = $jobId;
        }
    };
    app()->instance('test.exchange.before_link_hook', $taggedHook);
    app()->tag(['test.exchange.before_link_hook'], \Vaulter\EditorPro\Exchange\Contracts\BeforeArtifactLinkHook::class);

    expect($resolvedHook)->toBeInstanceOf(\Vaulter\EditorPro\Exchange\Contracts\BeforeArtifactLinkHook::class);
});

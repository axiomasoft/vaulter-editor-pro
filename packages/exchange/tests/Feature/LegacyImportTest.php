<?php

declare(strict_types=1);

use Vaulter\EditorPro\Exchange\Runtime\LegacyImportRegistry;

it('detects ODT signature regardless of renamed extension', function (): void {
    $registry = new LegacyImportRegistry();
    $odtBytes = "\x50\x4b\x03\x04mimetypeapplication/vnd.oasis.opendocument.text";

    $detected = $registry->detectFormat($odtBytes, 'renamed.doc');

    expect($detected['format'])->toBe('odt')
        ->and($detected['ambiguous'])->toBeFalse()
        ->and($detected['extension_matches'])->toBeFalse()
        ->and($detected['extension'])->toBe('doc');
});

it('does not advertise DOC support when only ODT is registered', function (): void {
    $registry = new LegacyImportRegistry();
    $registry->register([
        'id' => 'vaulter.legacy.odt',
        'version' => '1.0.0',
        'format' => 'odt',
    ]);

    expect($registry->has('odt'))->toBeTrue()
        ->and($registry->has('doc'))->toBeFalse();
});

it('preserves ODT diagnostics after a clean DOCX re-validation report', function (): void {
    $registry = new LegacyImportRegistry();
    $prior = [
        [
            'code' => 'odt_list_style_simplified',
            'severity' => 'warning',
            'feature' => 'list',
            'location' => 'content.xml',
            'action' => 'degraded',
            'message' => 'List numbering simplified.',
            'stage_id' => 'convert',
            'source_coord' => 'odt:content.xml#list[1]',
        ],
    ];
    $cleanDocxReport = [
        'blocked' => false,
        'diagnostics' => [],
    ];

    $merged = $registry->mergeDiagnostics($prior, $cleanDocxReport);

    expect($merged['blocked'])->toBeFalse()
        ->and($merged['diagnostics'])->toHaveCount(1)
        ->and($merged['diagnostics'][0]['stage_id'])->toBe('convert')
        ->and($merged['diagnostics'][0]['source_coord'])->toBe('odt:content.xml#list[1]');
});

it('escalates blocked status by strictest severity across stages', function (): void {
    $registry = new LegacyImportRegistry();
    $merged = $registry->mergeDiagnostics(
        [
            [
                'code' => 'legacy_encrypted_file',
                'severity' => 'error',
                'action' => 'blocked',
                'stage_id' => 'sniff',
                'source_coord' => 'container:encryption',
            ],
        ],
        ['blocked' => false, 'diagnostics' => []],
    );

    expect($merged['blocked'])->toBeTrue();
});

it('supports rollback by unregistering a format adapter', function (): void {
    $registry = new LegacyImportRegistry();
    $registry->register([
        'id' => 'vaulter.legacy.odt',
        'version' => '1.0.0',
        'format' => 'odt',
    ]);
    $registry->unregister('odt');

    expect($registry->has('odt'))->toBeFalse();
});

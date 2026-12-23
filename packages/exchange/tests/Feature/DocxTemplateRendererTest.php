<?php

declare(strict_types=1);

use Vaulter\EditorPro\Contracts\TemplateRenderRequest;
use Vaulter\EditorPro\Exchange\Exceptions\ExchangeException;
use Vaulter\EditorPro\Exchange\Runtime\CanonicalJson;
use Vaulter\EditorPro\Exchange\Runtime\DocxTemplateRenderer;

it('rejects mismatched dataSnapshotSha256 without producing output', function (): void {
    $renderer = new DocxTemplateRenderer;
    $request = new TemplateRenderRequest(
        templateBytes: '<w:p><w:r><w:t>Акт №{number} на {total}</w:t></w:r></w:p>',
        templateFormat: 'xml',
        data: ['number' => '007', 'total' => '12 500,00 ₽'],
        dataSnapshotSha256: str_repeat('0', 64),
    );

    expect(fn () => $renderer->render($request))
        ->toThrow(ExchangeException::class);
});

it('rejects missing or empty required field without producing output', function (): void {
    $renderer = new DocxTemplateRenderer;
    $data = ['number' => '007', 'total' => ''];
    $request = new TemplateRenderRequest(
        templateBytes: '<w:p><w:r><w:t>Акт №{number} на {total}</w:t></w:r></w:p>',
        templateFormat: 'xml',
        data: $data,
        dataSnapshotSha256: CanonicalJson::sha256Hex($data),
        options: [
            'manifest' => [
                'version' => '1.0',
                'fields' => [
                    ['name' => 'number', 'type' => 'text', 'required' => true],
                    ['name' => 'total', 'type' => 'money', 'required' => true],
                ],
            ],
        ],
    );

    expect(fn () => $renderer->render($request))
        ->toThrow(ExchangeException::class);
});

it('renders XML template preserving leading zeros and escaping angle brackets', function (): void {
    $renderer = new DocxTemplateRenderer;
    $data = ['number' => '007', 'total' => '12 500,00 ₽', 'client' => '<Corp & Co>'];
    $request = new TemplateRenderRequest(
        templateBytes: '<w:p><w:r><w:t>Акт №{number} на {total} для {client}</w:t></w:r></w:p>',
        templateFormat: 'xml',
        data: $data,
        dataSnapshotSha256: CanonicalJson::sha256Hex($data),
    );

    $result = $renderer->render($request);

    expect($result->mimeType)->toBe('application/xml')
        ->and($result->extension)->toBe('xml')
        ->and($result->sha256)->toBe(hash('sha256', $result->bytes))
        ->and($result->bytes)->toContain('Акт №007 на 12 500,00 ₽ для &lt;Corp &amp; Co&gt;')
        ->and($result->bytes)->not->toContain('<Corp');
});

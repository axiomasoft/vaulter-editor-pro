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

/** @param array<string, string> $parts */
function docxTemplateRequest(array $parts, string $contentTypes = ''): TemplateRenderRequest
{
    $path = tempnam(sys_get_temp_dir(), 'template-test-');
    try {
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'.$contentTypes.'</Types>');
        foreach ($parts + ['word/document.xml' => '<w:t>{number}</w:t>'] as $name => $fields) {
            $root = match ($name) {
                'word/header1.xml', 'custom/header1.xml', 'custom/header1.part' => 'hdr',
                'word/footer1.xml' => 'ftr',
                default => 'document',
            };
            $zip->addFromString($name, '<w:'.$root.' xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'.$fields.'</w:'.$root.'>');
        }
        $zip->close();
        $data = ['number' => '007'];

        return new TemplateRenderRequest(file_get_contents($path), 'docx', $data, CanonicalJson::sha256Hex($data));
    } finally {
        unlink($path);
    }
}

it('rejects template ZIP traversal before rendering', function (): void {
    $request = docxTemplateRequest(['../evil.xml' => '']);
    expect(fn () => app(DocxTemplateRenderer::class)->render($request))
        ->toThrow(ExchangeException::class, 'zip_slip');
});

it('rejects forbidden Word field commands in template parts', function (string $part, string $field, string $command): void {
    $request = docxTemplateRequest(['word/'.$part => $field]);
    expect(fn () => app(DocxTemplateRenderer::class)->render($request))
        ->toThrow(ExchangeException::class, 'Forbidden field command "'.$command.'"');
})->with([
    ['document.xml', '<w:fldSimple w:instr="  include&#80;icture &quot;file&quot;"/>', 'INCLUDEPICTURE'],
    ['document.xml', "<w:fldSimple w:instr='&#x44;de app'/>", 'DDE'],
    ['header1.xml', '<w:fldSimple w:instr="DDE app"/>', 'DDE'],
    ['footer1.xml', '<w:fldChar w:fldCharType="begin"/><w:instrText>Include</w:instrText><w:instrText>Pic&#116;ure file</w:instrText><w:fldChar w:fldCharType="end"/>', 'INCLUDEPICTURE'],
    ['footnotes.xml', '<w:fldSimple w:instr="DDEAUTO app"/>', 'DDEAUTO'],
    ['endnotes.xml', '<w:fldSimple w:instr="LINK app"/>', 'LINK'],
    ['comments.xml', '<w:fldSimple w:instr="IMPORT file"/>', 'IMPORT'],
]);

it('rejects forbidden fields in XML parts outside word', function (string $name, string $contentTypes): void {
    $request = docxTemplateRequest([$name => '<w:fldSimple w:instr="DDE app"/>'], $contentTypes);

    expect(fn () => (new DocxTemplateRenderer)->render($request))
        ->toThrow(ExchangeException::class, 'Forbidden field command "DDE"');
})->with([
    ['custom/header1.xml', ''],
    ['custom/header1.part', '<Override PartName="/custom/header1.part" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.header+xml"/>'],
    ['custom/header1.part', '<Default Extension="part" ContentType="application/xml"/>'],
]);

it('ignores field names in unrelated namespaces', function (): void {
    $fields = '<x:data xmlns:x="urn:custom"><x:fldChar x:fldCharType="end"/><x:fldSimple x:instr="DDE"/>'
        .'<w:fldChar w:fldCharType="begin"/><x:instrText>DDE</x:instrText><w:fldChar w:fldCharType="end"/></x:data>';
    $request = docxTemplateRequest(['word/document.xml' => $fields.'<w:t>{number}</w:t>']);

    expect((new DocxTemplateRenderer)->render($request)->extension)->toBe('docx');
});

it('recognizes strict WordprocessingML fields with another prefix', function (): void {
    $field = '<s:fldSimple xmlns:s="http://purl.oclc.org/ooxml/wordprocessingml/main" s:instr="DDE"/>';
    $request = docxTemplateRequest(['word/document.xml' => $field]);

    expect(fn () => (new DocxTemplateRenderer)->render($request))
        ->toThrow(ExchangeException::class, 'Forbidden field command "DDE"');
});

it('counts simple and complex fields against the same depth budget', function (string $inner): void {
    $xml = '<w:fldSimple w:instr="PAGE">'.$inner.'</w:fldSimple><w:fldSimple w:instr="PAGE"/>';
    $render = fn (int $depth) => (new DocxTemplateRenderer)->render(
        new TemplateRenderRequest($xml, 'xml', [], CanonicalJson::sha256Hex([]), options: ['max_depth' => $depth]),
    );

    expect(fn () => $render(1))->toThrow(ExchangeException::class, 'Field nesting depth exceeded')
        ->and($render(2)->bytes)->toBe($xml);
})->with([
    '<w:fldSimple w:instr="PAGE"/>',
    '<w:fldSimple w:instr="PAGE"></w:fldSimple>',
    '<w:fldChar w:fldCharType="begin"/><w:fldChar w:fldCharType="end"/>',
]);

it('renders document placeholders and preserves safe merge fields in headers and footers', function (): void {
    $simple = '<w:fldSimple w:instr="MERGEFIELD number"/>';
    $complex = '<w:fldChar w:fldCharType="begin"/><w:instrText> MERGEFIELD number </w:instrText><w:fldChar w:fldCharType="end"/>';
    $request = docxTemplateRequest([
        'word/document.xml' => $complex.'<w:t>{number}</w:t>',
        'word/header1.xml' => $simple,
        'word/footer1.xml' => $complex,
    ]);
    $result = app(DocxTemplateRenderer::class)->render($request);

    $path = tempnam(sys_get_temp_dir(), 'rendered-test-');
    try {
        file_put_contents($path, $result->bytes);
        $zip = new ZipArchive;
        expect($zip->open($path))->toBeTrue();
        expect($zip->getFromName('word/document.xml'))->toContain($complex.'<w:t>007</w:t>')
            ->and($zip->getFromName('word/header1.xml'))->toContain($simple)
            ->and($zip->getFromName('word/footer1.xml'))->toContain($complex);
        $zip->close();
    } finally {
        unlink($path);
    }
});

it('fails closed on a template substitution PCRE error', function (): void {
    $request = new TemplateRenderRequest('<w:t>{number}</w:t>', 'xml', [], CanonicalJson::sha256Hex([]));
    $previous = ini_set('pcre.backtrack_limit', '1');
    try {
        (new DocxTemplateRenderer)->render($request);
    } finally {
        ini_set('pcre.backtrack_limit', $previous);
    }
})->throws(ExchangeException::class, 'template_pcre_error');

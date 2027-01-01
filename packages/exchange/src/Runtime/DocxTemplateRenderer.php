<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Runtime;

use Packman\Attributes\Internal;
use Vaulter\EditorPro\Contracts\DocumentTemplateRenderer;
use Vaulter\EditorPro\Contracts\RenderedDocumentResult;
use Vaulter\EditorPro\Contracts\TemplateRenderRequest;
use Vaulter\EditorPro\Exchange\Configuration\ExchangeOptions;
use Vaulter\EditorPro\Exchange\Exceptions\ExchangeException;
use Vaulter\EditorPro\Exchange\Security\DocxZipArchiveGuard;
use XMLReader;
use ZipArchive;

/**
 * Default safe DOCX/XML template renderer implementing DocumentTemplateRenderer.
 *
 * Verifies canonical snapshot SHA-256 before substitution, preserves leading zeros,
 * escapes XML text strictly, and rejects missing required fields or malformed/unsafe
 * OOXML fields without emitting any artifact.
 */
#[Internal]
final class DocxTemplateRenderer implements DocumentTemplateRenderer
{
    private const DOCX_MIME = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    private const XML_MIME = 'application/xml';

    private const DEFAULT_MAX_DEPTH = 16;

    private const WORD_NAMESPACES = [
        'http://schemas.openxmlformats.org/wordprocessingml/2006/main',
        'http://purl.oclc.org/ooxml/wordprocessingml/main',
    ];

    /** @var list<string> */
    private const FORBIDDEN_COMMANDS = [
        'DDE',
        'DDEAUTO',
        'INCLUDEPICTURE',
        'INCLUDETEXT',
        'LINK',
        'RD',
        'IMPORT',
        'DATABASE',
        'AUTOTEXT',
        'AUTOTEXTLIST',
        'GOTOBUTTON',
        'MACROBUTTON',
    ];

    public function __construct(
        private readonly DocxZipArchiveGuard $zipGuard = new DocxZipArchiveGuard(new ExchangeOptions),
    ) {}

    public function render(TemplateRenderRequest $request): RenderedDocumentResult
    {
        $expectedSha = CanonicalJson::sha256Hex($request->data);
        if (! hash_equals($expectedSha, strtolower($request->dataSnapshotSha256))) {
            throw ExchangeException::invalidCommand(
                'Template data snapshot SHA-256 does not match canonical payload.',
                'snapshot_mismatch',
            );
        }

        $requiredFields = $this->extractRequiredFields($request->options);
        foreach ($requiredFields as $field) {
            if (! array_key_exists($field, $request->data)) {
                throw ExchangeException::invalidCommand(
                    sprintf('Required template field "%s" is missing.', $field),
                    'required_field_missing',
                );
            }
            $val = $request->data[$field];
            if ($val === null || (is_string($val) && trim($val) === '')) {
                throw ExchangeException::invalidCommand(
                    sprintf('Required template field "%s" is empty.', $field),
                    'required_field_missing',
                );
            }
        }

        $maxDepth = is_int($request->options['max_depth'] ?? null)
            ? max(1, $request->options['max_depth'])
            : self::DEFAULT_MAX_DEPTH;

        $diagnostics = [];
        $replacedFields = [];

        if (strtolower($request->templateFormat) === 'xml') {
            $this->validateFields($request->templateBytes, $maxDepth, standalone: true);
            $renderedBytes = $this->renderXmlContent(
                $request->templateBytes,
                $request->data,
                $requiredFields,
                $diagnostics,
                $replacedFields,
            );

            return new RenderedDocumentResult(
                bytes: $renderedBytes,
                mimeType: self::XML_MIME,
                extension: 'xml',
                sha256: hash('sha256', $renderedBytes),
                diagnostics: [
                    'replaced_fields' => $replacedFields,
                    'warnings' => $diagnostics,
                    'snapshot_sha256' => $expectedSha,
                ],
            );
        }

        $renderedBytes = $this->renderDocxBytes(
            $request->templateBytes,
            $request->data,
            $requiredFields,
            $maxDepth,
            $diagnostics,
            $replacedFields,
        );

        return new RenderedDocumentResult(
            bytes: $renderedBytes,
            mimeType: self::DOCX_MIME,
            extension: 'docx',
            sha256: hash('sha256', $renderedBytes),
            diagnostics: [
                'replaced_fields' => $replacedFields,
                'warnings' => $diagnostics,
                'snapshot_sha256' => $expectedSha,
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $options
     * @return list<string>
     */
    private function extractRequiredFields(array $options): array
    {
        $out = [];
        $manifest = $options['manifest'] ?? null;
        if (is_array($manifest) && is_array($manifest['fields'] ?? null)) {
            foreach ($manifest['fields'] as $field) {
                if (is_array($field) && ($field['required'] ?? false) === true && is_string($field['name'] ?? null)) {
                    $out[] = $field['name'];
                }
            }
        }
        $explicit = $options['required_fields'] ?? null;
        if (is_array($explicit)) {
            foreach ($explicit as $name) {
                if (is_string($name) && $name !== '') {
                    $out[] = $name;
                }
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $requiredFields
     * @param  list<array<string, string>>  $diagnostics
     * @param  list<string>  $replacedFields
     */
    private function renderDocxBytes(
        string $templateBytes,
        array $data,
        array $requiredFields,
        int $maxDepth,
        array &$diagnostics,
        array &$replacedFields,
    ): string {
        $this->zipGuard->assertSafe($templateBytes);

        $tmpPath = tempnam(sys_get_temp_dir(), 'vedx-tpl-');
        if ($tmpPath === false) {
            throw ExchangeException::runtimeFailed('temp_file_failed', 'Unable to allocate temporary template file.');
        }

        try {
            if (file_put_contents($tmpPath, $templateBytes) === false) {
                throw ExchangeException::runtimeFailed('temp_file_failed', 'Unable to write temporary template file.');
            }

            $zip = new ZipArchive;
            if ($zip->open($tmpPath) !== true) {
                throw ExchangeException::unsafeArchive('zip_invalid_archive', detailMessage: 'Template is not a valid DOCX archive.');
            }

            try {
                [$xmlParts, $xmlExtensions] = $this->xmlContentTypes($zip);
                $docXml = null;
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $name = $zip->getNameIndex($i);
                    if ($name === false) {
                        throw ExchangeException::unsafeArchive('invalid_entry_header');
                    }
                    $lower = strtolower($name);
                    if ($lower === '[content_types].xml' || str_ends_with($lower, '.rels')) {
                        continue;
                    }
                    if (! isset($xmlParts[$lower]) && ! isset($xmlExtensions[pathinfo($lower, PATHINFO_EXTENSION)])) {
                        continue;
                    }
                    $part = $zip->getFromIndex($i);
                    if ($part === false) {
                        throw ExchangeException::unsafeArchive('unreadable_entry', $name);
                    }
                    $this->validateFields($part, $maxDepth);
                    if ($name === 'word/document.xml') {
                        $docXml = $part;
                    }
                }

                if ($docXml === null) {
                    throw ExchangeException::invalidCommand('DOCX template is missing word/document.xml.', 'template_missing_document');
                }

                $updatedXml = $this->renderXmlContent(
                    $docXml,
                    $data,
                    $requiredFields,
                    $diagnostics,
                    $replacedFields,
                );

                $zip->addFromString('word/document.xml', $updatedXml);
            } finally {
                $zip->close();
            }

            $result = file_get_contents($tmpPath);
            if (! is_string($result) || $result === '') {
                throw ExchangeException::runtimeFailed('template_render_failed', 'Rendered DOCX output is empty.');
            }

            return $result;
        } finally {
            @unlink($tmpPath);
        }
    }

    /** @return array{array<string, true>, array<string, true>} */
    private function xmlContentTypes(ZipArchive $zip): array
    {
        $manifest = $zip->getFromName('[Content_Types].xml', 0, ZipArchive::FL_NOCASE);
        if ($manifest === false) {
            throw ExchangeException::unsafeArchive('unreadable_entry', '[Content_Types].xml');
        }

        $parts = [];
        $extensions = ['xml' => true];
        $reader = XMLReader::fromString($manifest, null, LIBXML_NONET);
        while ($reader->read()) {
            if ($reader->nodeType !== XMLReader::ELEMENT) {
                continue;
            }
            $type = strtolower(trim(explode(';', $reader->getAttribute('ContentType') ?? '', 2)[0]));
            if (! str_ends_with($type, '+xml') && ! str_ends_with($type, '/xml')) {
                continue;
            }
            if ($reader->localName === 'Override' && ($name = $reader->getAttribute('PartName')) !== null) {
                $parts[strtolower(ltrim($name, '/'))] = true;
            } elseif ($reader->localName === 'Default' && ($extension = $reader->getAttribute('Extension')) !== null) {
                $extensions[strtolower($extension)] = true;
            }
        }

        return [$parts, $extensions];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $requiredFields
     * @param  list<array<string, string>>  $diagnostics
     * @param  list<string>  $replacedFields
     */
    private function renderXmlContent(
        string $xml,
        array $data,
        array $requiredFields,
        array &$diagnostics,
        array &$replacedFields,
    ): string {
        $result = preg_replace_callback(
            '/<w:t(\s[^>]*)?>([\s\S]*?)<\/w:t>/',
            function (array $matches) use ($data, $requiredFields, &$diagnostics, &$replacedFields): string {
                $attrs = $matches[1];
                $content = $matches[2];
                if (! str_contains($content, '{')) {
                    return $matches[0];
                }

                $updated = preg_replace_callback(
                    '/\{([a-zA-Z0-9_.-]+)\}/',
                    function (array $m) use ($data, $requiredFields, &$diagnostics, &$replacedFields): string {
                        $name = $m[1];
                        if (! array_key_exists($name, $data) || $data[$name] === null || $data[$name] === '') {
                            if (in_array($name, $requiredFields, true)) {
                                throw ExchangeException::invalidCommand(
                                    sprintf('Required template field "%s" is missing or empty.', $name),
                                    'required_field_missing',
                                );
                            }
                            $diagnostics[] = [
                                'code' => 'UNKNOWN_FIELD_PRESERVED',
                                'field' => $name,
                            ];

                            return $m[0];
                        }

                        $val = $data[$name];
                        $str = is_string($val) ? $val : (is_scalar($val) ? (string) $val : '');
                        $replacedFields[] = $name;

                        return htmlspecialchars($str, ENT_XML1 | ENT_QUOTES, 'UTF-8');
                    },
                    $content,
                );

                return '<w:t'.$attrs.'>'.($updated ?? throw ExchangeException::runtimeFailed('template_pcre_error')).'</w:t>';
            },
            $xml,
        );

        return $result ?? throw ExchangeException::runtimeFailed('template_pcre_error');
    }

    private function validateFields(string $xml, int $maxDepth, bool $standalone = false): void
    {
        if (! str_contains($xml, 'fldChar') && ! str_contains($xml, 'fldSimple')) {
            return;
        }

        // Standalone XML templates may be fragments with an implicit w prefix.
        if ($standalone && ! str_starts_with($xml, '<?xml') && ! str_starts_with($xml, "\xEF\xBB\xBF")) {
            $xml = '<root xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'.$xml.'</root>';
        }

        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $reader = XMLReader::fromString($xml, 'UTF-8', LIBXML_NONET);
            $this->readFields($reader, $maxDepth);
            if (libxml_get_last_error() !== false) {
                throw ExchangeException::invalidCommand('Malformed template XML.', 'malformed_xml');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function readFields(XMLReader $reader, int $maxDepth): void
    {
        /** @var list<array{separate: bool, instruction: string}> $stack */
        $stack = [];
        $depth = 0;
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::DOC_TYPE) {
                throw ExchangeException::invalidCommand('Template XML contains a DOCTYPE.', 'xxe_doctype');
            }
            if (! in_array($reader->namespaceURI, self::WORD_NAMESPACES, true)) {
                continue;
            }
            if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'fldSimple') {
                $depth--;

                continue;
            }
            if ($reader->nodeType !== XMLReader::ELEMENT) {
                continue;
            }
            if ($reader->localName === 'fldSimple') {
                $this->assertFieldDepth($depth + 1, $maxDepth);
                $this->validateCommand($reader->getAttributeNs('instr', $reader->namespaceURI) ?? '');
                if (! $reader->isEmptyElement) {
                    $depth++;
                }

                continue;
            }
            if ($reader->localName === 'instrText' && $stack !== []) {
                $last = count($stack) - 1;
                if (! $stack[$last]['separate']) {
                    $stack[$last]['instruction'] .= $reader->readString();
                }

                continue;
            }
            if ($reader->localName !== 'fldChar') {
                continue;
            }
            $type = $reader->getAttributeNs('fldCharType', $reader->namespaceURI);
            if ($type === 'begin') {
                $depth++;
                $this->assertFieldDepth($depth, $maxDepth);
                $stack[] = ['separate' => false, 'instruction' => ''];
            } elseif ($type === 'separate') {
                if ($stack === []) {
                    throw ExchangeException::invalidCommand('Encountered fldChar separate outside open field.', 'unexpected_separate');
                }
                $last = count($stack) - 1;
                if ($stack[$last]['separate']) {
                    throw ExchangeException::invalidCommand('Encountered duplicate fldChar separate inside field.', 'duplicate_separate');
                }
                $stack[$last]['separate'] = true;
            } elseif ($type === 'end') {
                $frame = array_pop($stack);
                if ($frame === null) {
                    throw ExchangeException::invalidCommand('Encountered fldChar end without matching begin.', 'unexpected_field_end');
                }
                $depth--;
                $this->validateCommand($frame['instruction']);
            }
        }

        if ($stack !== []) {
            throw ExchangeException::invalidCommand('Template contains unclosed field marker.', 'unclosed_field');
        }
    }

    private function assertFieldDepth(int $depth, int $maxDepth): void
    {
        if ($depth > $maxDepth) {
            throw ExchangeException::invalidCommand(
                sprintf('Field nesting depth exceeded budget of %d.', $maxDepth),
                'field_depth_exceeded',
            );
        }
    }

    private function validateCommand(string $instruction): void
    {
        $matched = preg_match('/^\s*([A-Z]+)\b/i', $instruction, $matches);
        if ($matched === false) {
            throw ExchangeException::runtimeFailed('template_pcre_error');
        }
        if ($matched === 0) {
            return;
        }

        $command = strtoupper($matches[1]);
        if (in_array($command, self::FORBIDDEN_COMMANDS, true)) {
            throw ExchangeException::invalidCommand(
                sprintf('Forbidden field command "%s" is rejected.', $command),
                'forbidden_field_command',
            );
        }
    }
}

<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Runtime;

use Packman\Attributes\Internal;
use Vaulter\EditorPro\Contracts\DocumentTemplateRenderer;
use Vaulter\EditorPro\Contracts\RenderedDocumentResult;
use Vaulter\EditorPro\Contracts\TemplateRenderRequest;
use Vaulter\EditorPro\Exchange\Exceptions\ExchangeException;
use ZipArchive;

/**
 * Default safe DOCX/XML template renderer implementing DocumentTemplateRenderer.
 *
 * Verifies canonical snapshot SHA-256 before substitution, preserves leading zeros,
 * escapes XML text strictly, and rejects missing required fields or malformed/unsafe
 * OOXML complex field markers without emitting any artifact.
 */
#[Internal]
final class DocxTemplateRenderer implements DocumentTemplateRenderer
{
    private const DOCX_MIME = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    private const XML_MIME = 'application/xml';

    private const DEFAULT_MAX_DEPTH = 16;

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
            $renderedBytes = $this->renderXmlContent(
                $request->templateBytes,
                $request->data,
                $requiredFields,
                $maxDepth,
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
                $docXml = $zip->getFromName('word/document.xml');
                if (! is_string($docXml)) {
                    throw ExchangeException::invalidCommand('DOCX template is missing word/document.xml.', 'template_missing_document');
                }

                $updatedXml = $this->renderXmlContent(
                    $docXml,
                    $data,
                    $requiredFields,
                    $maxDepth,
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
        int $maxDepth,
        array &$diagnostics,
        array &$replacedFields,
    ): string {
        $this->validateComplexFields($xml, $maxDepth);

        $result = preg_replace_callback(
            '/<w:t(\s[^>]*)?>([\s\S]*?)<\/w:t>/',
            function (array $matches) use ($data, $requiredFields, &$diagnostics, &$replacedFields): string {
                $attrs = $matches[1] ?? '';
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

                return '<w:t'.$attrs.'>'.($updated ?? $content).'</w:t>';
            },
            $xml,
        );

        return $result ?? $xml;
    }

    private function validateComplexFields(string $xml, int $maxDepth): void
    {
        if (preg_match_all('/<w:fldChar\b[^>]*\bw:fldCharType="(begin|separate|end)"[^>]*\/?>/', $xml, $matches, PREG_OFFSET_CAPTURE) === 0) {
            return;
        }

        /** @var list<array{separate: bool, begin_end: int}> $stack */
        $stack = [];
        foreach ($matches[1] as $idx => [$type, $offset]) {
            $tokenEnd = $matches[0][$idx][1] + strlen($matches[0][$idx][0]);
            if ($type === 'begin') {
                if (count($stack) + 1 > $maxDepth) {
                    throw ExchangeException::invalidCommand(
                        sprintf('Field nesting depth exceeded budget of %d.', $maxDepth),
                        'field_depth_exceeded',
                    );
                }
                $stack[] = ['separate' => false, 'begin_end' => $tokenEnd];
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
                $slice = substr($xml, $frame['begin_end'], $offset - $frame['begin_end']);
                if (preg_match('/<w:instrText(?:\s[^>]*)?>\s*([A-Z]+)\b/i', $slice, $cmdMatch) === 1) {
                    $cmd = strtoupper($cmdMatch[1]);
                    if (in_array($cmd, self::FORBIDDEN_COMMANDS, true)) {
                        throw ExchangeException::invalidCommand(
                            sprintf('Forbidden field command "%s" is rejected.', $cmd),
                            'forbidden_field_command',
                        );
                    }
                }
            }
        }

        if ($stack !== []) {
            throw ExchangeException::invalidCommand('Template contains unclosed field marker.', 'unclosed_field');
        }
    }
}

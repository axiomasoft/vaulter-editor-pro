<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Runtime;

use Packman\Attributes\Internal;

/**
 * Optional registry of legacy document converters (ODT, DOC, HWP, HWPX) with signature sniffing,
 * extension mismatch detection, shared-stage budget metadata, and diagnostic merging.
 * The editor does not depend on any converter being registered.
 */
#[Internal]
final class LegacyImportRegistry
{
    /** @var array<string, array{id: string, version: string, format: string, directions: list<string>, max_input_bytes: int, max_uncompressed_bytes: int, max_duration_ms: int, enabled: bool}> */
    private array $adapters = [];

    /**
     * @param  array{id: string, version: string, format: string, directions?: list<string>, max_input_bytes?: int, max_uncompressed_bytes?: int, max_duration_ms?: int, enabled?: bool}  $adapter
     */
    public function register(array $adapter): void
    {
        $format = strtolower($adapter['format']);
        $this->adapters[$format] = [
            'id' => $adapter['id'],
            'version' => $adapter['version'],
            'format' => $format,
            'directions' => $adapter['directions'] ?? ['import'],
            'max_input_bytes' => $adapter['max_input_bytes'] ?? 64 * 1024 * 1024,
            'max_uncompressed_bytes' => $adapter['max_uncompressed_bytes'] ?? 150 * 1024 * 1024,
            'max_duration_ms' => $adapter['max_duration_ms'] ?? 30_000,
            'enabled' => $adapter['enabled'] ?? true,
        ];
    }

    public function unregister(string $format): void
    {
        unset($this->adapters[strtolower($format)]);
    }

    public function has(string $format): bool
    {
        $key = strtolower($format);

        return isset($this->adapters[$key]) && $this->adapters[$key]['enabled'] === true;
    }

    /**
     * @return array{id: string, version: string, format: string, directions: list<string>, max_input_bytes: int, max_uncompressed_bytes: int, max_duration_ms: int, enabled: bool}|null
     */
    public function get(string $format): ?array
    {
        $key = strtolower($format);

        return ($this->adapters[$key] ?? null) ?: null;
    }

    /**
     * @return list<array{id: string, version: string, format: string, directions: list<string>, max_input_bytes: int, max_uncompressed_bytes: int, max_duration_ms: int, enabled: bool}>
     */
    public function all(): array
    {
        return array_values($this->adapters);
    }

    /**
     * Detect container format strictly from content signature; never trusts extension alone.
     *
     * @return array{format: string, ambiguous: bool, extension: ?string, extension_matches: bool, encrypted: bool, reason: ?string}
     */
    public function detectFormat(string $bytes, ?string $filename = null): array
    {
        $ext = null;
        if ($filename !== null && str_contains($filename, '.')) {
            $candidate = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            $ext = $candidate !== '' ? $candidate : null;
        }

        $zipMagic = "\x50\x4b\x03\x04";
        $ole2Magic = "\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1";
        $snippet = substr($bytes, 0, 65536);

        if (str_starts_with($bytes, $zipMagic)) {
            $isOdt = str_contains($snippet, 'application/vnd.oasis.opendocument.text') || str_contains($snippet, 'content.xml');
            $isDocx = str_contains($snippet, 'word/document.xml') || str_contains($snippet, '[Content_Types].xml');
            $isHwpx = str_contains($snippet, 'Contents/content.hpf');
            $encrypted = str_contains($snippet, 'encryption-data') || str_contains($snippet, 'EncryptedPackage');

            $matches = array_values(array_filter([
                $isOdt ? 'odt' : null,
                $isDocx ? 'docx' : null,
                $isHwpx ? 'hwpx' : null,
            ]));

            if (count($matches) > 1) {
                return [
                    'format' => $matches[0],
                    'ambiguous' => true,
                    'extension' => $ext,
                    'extension_matches' => $ext === null || in_array($ext, $matches, true),
                    'encrypted' => $encrypted,
                    'reason' => 'Multiple ZIP container signatures matched: '.implode(', ', $matches).'.',
                ];
            }

            if (count($matches) === 1) {
                $format = $matches[0];

                return [
                    'format' => $format,
                    'ambiguous' => false,
                    'extension' => $ext,
                    'extension_matches' => $ext === null || $ext === $format,
                    'encrypted' => $encrypted,
                    'reason' => ($ext !== null && $ext !== $format)
                        ? sprintf('Extension ".%s" does not match detected format "%s".', $ext, $format)
                        : null,
                ];
            }

            return [
                'format' => 'unknown',
                'ambiguous' => true,
                'extension' => $ext,
                'extension_matches' => false,
                'encrypted' => $encrypted,
                'reason' => 'Unrecognized ZIP container signature.',
            ];
        }

        if (str_starts_with($bytes, $ole2Magic)) {
            $encrypted = str_contains($snippet, 'EncryptedPackage') || str_contains($snippet, 'EncryptionInfo');
            $isDoc = str_contains($snippet, 'WordDocument') || str_contains($snippet, '1Table') || str_contains($snippet, '0Table');
            $isHwp = str_contains($snippet, 'FileHeader') && str_contains($snippet, 'BodyText');

            if ($isDoc && $isHwp) {
                return [
                    'format' => 'doc',
                    'ambiguous' => true,
                    'extension' => $ext,
                    'extension_matches' => $ext === null || $ext === 'doc' || $ext === 'hwp',
                    'encrypted' => $encrypted,
                    'reason' => 'OLE2 container contains both DOC and HWP markers.',
                ];
            }

            $format = $isHwp ? 'hwp' : 'doc';

            return [
                'format' => $format,
                'ambiguous' => ! $isDoc && ! $isHwp,
                'extension' => $ext,
                'extension_matches' => $ext === null || $ext === $format,
                'encrypted' => $encrypted,
                'reason' => ($ext !== null && $ext !== $format)
                    ? sprintf('Extension ".%s" does not match detected format "%s".', $ext, $format)
                    : null,
            ];
        }

        return [
            'format' => 'unknown',
            'ambiguous' => false,
            'extension' => $ext,
            'extension_matches' => false,
            'encrypted' => false,
            'reason' => 'Unrecognized binary signature.',
        ];
    }

    /**
     * Merge diagnostics from a prior legacy conversion stage with the subsequent DOCX report,
     * preserving stage_id and source_coord and escalating blocked by strictest severity.
     *
     * @param  list<array<string, mixed>>  $priorDiagnostics
     * @param  array<string, mixed>  $docxReport
     * @return array<string, mixed>
     */
    public function mergeDiagnostics(array $priorDiagnostics, array $docxReport): array
    {
        $existing = is_array($docxReport['diagnostics'] ?? null) ? $docxReport['diagnostics'] : [];
        $blocked = ($docxReport['blocked'] ?? false) === true;

        foreach ($priorDiagnostics as $diag) {
            if (! is_array($diag)) {
                continue;
            }
            $existing[] = $diag;
            if (($diag['severity'] ?? null) === 'error'
                || ($diag['action'] ?? null) === 'blocked'
                || ($diag['approval_impact'] ?? null) === 'blocked') {
                $blocked = true;
            }
        }

        $docxReport['diagnostics'] = $existing;
        $docxReport['blocked'] = $blocked;

        return $docxReport;
    }
}

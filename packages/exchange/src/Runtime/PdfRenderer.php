<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Runtime;

use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Internal;
use Vaulter\EditorPro\Contracts\DocumentPdfExporter;
use Vaulter\EditorPro\Contracts\PdfExportRequest;
use Vaulter\EditorPro\Contracts\PdfExportResult;
use Vaulter\EditorPro\Contracts\VerifiedDocumentPdfExporter;
use Vaulter\EditorPro\Exchange\Configuration\ExchangeOptions;
use Vaulter\EditorPro\Exchange\Exceptions\ExchangeException;

/** Shared capability and artifact checks for synchronous releases and queued exports. */
#[Internal]
final readonly class PdfRenderer
{
    private function __construct(
        private VerifiedDocumentPdfExporter $exporter,
        public string $converterVersion,
        public string $templateVersion,
        private int $limit,
    ) {}

    /** @phpstan-impure The container binding can change during conversion. */
    public static function resolve(Container $container, ExchangeOptions $options): ?self
    {
        if (! in_array('pdf', $options->formats, true) || ! $container->bound(DocumentPdfExporter::class)) {
            return null;
        }
        $exporter = $container->make(DocumentPdfExporter::class);
        if (! $exporter instanceof VerifiedDocumentPdfExporter) {
            return null;
        }
        $converter = trim($exporter->converterVersion());
        $template = trim($exporter->templateVersion());
        foreach ([$converter, $template] as $version) {
            if ($version === '' || strlen($version) > 128 || preg_match('/[\x00-\x1f]/', $version) !== 0) {
                return null;
            }
        }

        return new self($exporter, $converter, $template, $options->maxExportBytes);
    }

    /** @param array<string, mixed> $options */
    public function convert(string $docx, string $sha256, array $options): PdfExportResult
    {
        if (! hash_equals(hash('sha256', $docx), $sha256)) {
            throw ExchangeException::sourceUnavailable('artifact_digest_mismatch');
        }
        $result = $this->exporter->export(new PdfExportRequest($docx, 'docx', $sha256, $options));
        if (strlen($result->bytes) > $this->limit || ! str_starts_with($result->bytes, '%PDF-')
            || ! str_ends_with(rtrim($result->bytes), '%%EOF')
            || ! hash_equals(hash('sha256', $result->bytes), $result->sha256)
            || $this->converterVersion !== trim($this->exporter->converterVersion())
            || $this->templateVersion !== trim($this->exporter->templateVersion())) {
            throw ExchangeException::profileBlocked('invalid_pdf_output');
        }

        return $result;
    }
}

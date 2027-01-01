<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Converts a document payload into a PDF artifact via an external or embedded renderer.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface DocumentPdfExporter
{
    public function export(PdfExportRequest $request): PdfExportResult;
}

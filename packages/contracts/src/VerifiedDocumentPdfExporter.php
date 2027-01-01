<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Implement after qualifying this renderer and template against the host's document corpus. */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface VerifiedDocumentPdfExporter extends DocumentPdfExporter
{
    /** Return an empty version to suspend this renderer. */
    public function converterVersion(): string;

    public function templateVersion(): string;
}

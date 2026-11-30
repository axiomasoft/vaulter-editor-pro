<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Renders structured data snapshots into OOXML/rich document artifacts.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface DocumentTemplateRenderer
{
    public function render(TemplateRenderRequest $request): RenderedDocumentResult;
}

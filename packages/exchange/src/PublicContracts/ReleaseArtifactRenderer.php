<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * SPI for rendering governed immutable release artifacts for a specific `(documentType, format)` pair
 * (e.g. `vaulter/slides` -> `pptx`/`pdf`, `vaulter/board` -> `svg`/`vsdx`/`pdf`,
 * `vaulter/html-source` -> `html`/`pdf`, `vaulter/pdf` -> `pdf`).
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ReleaseArtifactRenderer
{
    /** Document type key handled by this renderer (e.g. `vaulter/slides`, `vaulter/board`). */
    public function documentType(): string;

    /** Lowercase release format identifier (e.g. `pptx`, `svg`, `html`, `pdf`). */
    public function format(): string;

    /** Content-Type header value served when downloading artifacts rendered in this format. */
    public function mimeType(): string;

    /** File extension (without leading dot) appended to downloaded filenames. */
    public function extension(): string;

    /** Render the immutable release artifact bytes for the given frozen document revision. */
    public function render(ReleaseArtifactRenderRequest $request): ReleaseArtifactRenderResult;
}

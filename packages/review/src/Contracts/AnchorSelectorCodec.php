<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Vaulter\EditorPro\Review\Exceptions\InvalidAnchorSelectorException;

/**
 * SPI for validating and canonicalizing comment anchor selector payloads for a specific selector kind
 * (built-in `snapshot_utf16` and `yjs_relative`, or Office module selectors such as `slide_element`,
 * `board_region`, `pdf_page_quad`, and `html_section_bytes`).
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface AnchorSelectorCodec
{
    /** Unique selector kind identifier (1..64 lowercase ASCII identifier bytes). */
    public function selectorKind(): string;

    /**
     * Validate and return the canonical selector payload map stored in `v_document_comment_anchors`.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws InvalidAnchorSelectorException
     */
    public function validateAndNormalize(array $payload, string $blockId): array;
}

<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Anchors;

use Override;
use Packman\Attributes\Internal;
use Vaulter\EditorPro\Review\Contracts\AnchorSelectorCodec;
use Vaulter\EditorPro\Review\Enums\SelectorKind;
use Vaulter\EditorPro\Review\Exceptions\InvalidAnchorSelectorException;

/** Built-in codec for `snapshot_utf16` rich-text range selectors. */
#[Internal]
final readonly class SnapshotUtf16SelectorCodec implements AnchorSelectorCodec
{
    #[Override]
    public function selectorKind(): string
    {
        return SelectorKind::SnapshotUtf16->value;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    #[Override]
    public function validateAndNormalize(array $payload, string $blockId): array
    {
        $from = $payload['from_utf16'] ?? null;
        $to = $payload['to_utf16'] ?? null;
        if (! is_int($from) || ! is_int($to) || $from < 0 || $to <= $from) {
            throw InvalidAnchorSelectorException::because(
                'snapshot_utf16 requires integers from_utf16 >= 0 and to_utf16 > from_utf16.',
                'invalid_utf16_bounds',
            );
        }

        $prefix = $payload['prefix'] ?? '';
        $suffix = $payload['suffix'] ?? '';
        if (! is_string($prefix) || ! is_string($suffix)) {
            throw InvalidAnchorSelectorException::because('prefix and suffix must be strings when provided.', 'invalid_context');
        }
        if (strlen($prefix) > 512 || strlen($suffix) > 512) {
            throw InvalidAnchorSelectorException::because('prefix and suffix must each be at most 512 bytes.', 'context_too_large');
        }

        return [
            'schema' => 1,
            'block_id' => $blockId,
            'from_utf16' => $from,
            'to_utf16' => $to,
            'prefix' => $prefix,
            'suffix' => $suffix,
        ];
    }
}

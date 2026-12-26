<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Anchors;

use Override;
use Packman\Attributes\Internal;
use Vaulter\EditorPro\Review\Contracts\AnchorSelectorCodec;
use Vaulter\EditorPro\Review\Enums\SelectorKind;
use Vaulter\EditorPro\Review\Exceptions\InvalidAnchorSelectorException;

/** Built-in codec for `yjs_relative` live-collaboration range selectors. */
#[Internal]
final readonly class YjsRelativeSelectorCodec implements AnchorSelectorCodec
{
    #[Override]
    public function selectorKind(): string
    {
        return SelectorKind::YjsRelative->value;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    #[Override]
    public function validateAndNormalize(array $payload, string $blockId): array
    {
        $start = $payload['start'] ?? null;
        $end = $payload['end'] ?? null;
        if (! is_array($start) || ! is_array($end)) {
            throw InvalidAnchorSelectorException::because('yjs_relative requires start and end relative position objects.', 'missing_yjs_bounds');
        }

        $startRel = $start['rel'] ?? null;
        $endRel = $end['rel'] ?? null;
        if (! is_string($startRel) || $startRel === '' || ! is_string($endRel) || $endRel === '') {
            throw InvalidAnchorSelectorException::because('start.rel and end.rel must be non-empty base64 strings.', 'invalid_yjs_rel');
        }
        if (base64_decode($startRel, true) === false || base64_decode($endRel, true) === false) {
            throw InvalidAnchorSelectorException::because('start.rel and end.rel must be valid base64.', 'invalid_base64');
        }

        // The start boundary sticks to the character after it (assoc 0) and the end boundary to the character
        // before it (assoc -1), so text typed at either edge of the range does not widen the comment.
        if (($start['assoc'] ?? null) !== 0 || ($end['assoc'] ?? null) !== -1) {
            throw InvalidAnchorSelectorException::because(
                'yjs_relative requires start.assoc === 0 and end.assoc === -1 to prevent boundary expansion.',
                'invalid_yjs_assoc',
            );
        }

        return [
            'schema' => 1,
            'block_id' => $blockId,
            'start' => [
                'rel' => $startRel,
                'assoc' => 0,
            ],
            'end' => [
                'rel' => $endRel,
                'assoc' => -1,
            ],
        ];
    }
}

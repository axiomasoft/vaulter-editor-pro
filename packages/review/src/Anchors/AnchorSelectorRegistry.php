<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Anchors;

use InvalidArgumentException;
use Packman\Attributes\Api;
use Vaulter\EditorPro\Review\Contracts\AnchorSelectorCodec;
use Vaulter\EditorPro\Review\Enums\SelectorKind;

/**
 * Registry of {@see AnchorSelectorCodec} implementations keyed by selector kind string.
 */
#[Api(since: '1.0')]
final class AnchorSelectorRegistry
{
    public const string TAG = 'vaulter.review.anchor_selector_codecs';

    /** @var array<string, AnchorSelectorCodec> */
    private array $codecs = [];

    /** @param iterable<AnchorSelectorCodec> $codecs */
    public function __construct(iterable $codecs = [])
    {
        foreach ($codecs as $codec) {
            $this->register($codec);
        }
    }

    public static function withBuiltins(): self
    {
        return new self([
            new SnapshotUtf16SelectorCodec,
            new YjsRelativeSelectorCodec,
        ]);
    }

    public function register(AnchorSelectorCodec $codec): void
    {
        $kind = trim($codec->selectorKind());
        if (preg_match('/^[a-z0-9][a-z0-9_.:-]{0,63}$/D', $kind) !== 1) {
            throw new InvalidArgumentException(sprintf(
                '[Vaulter Review] Anchor selector kind "%s" must be 1..64 lowercase ASCII identifier bytes.',
                $codec->selectorKind(),
            ));
        }

        $this->codecs[$kind] = $codec;
    }

    public function forKind(SelectorKind|string $kind): ?AnchorSelectorCodec
    {
        $name = $kind instanceof SelectorKind ? $kind->value : $kind;

        return $this->codecs[$name] ?? null;
    }

    public function has(SelectorKind|string $kind): bool
    {
        return $this->forKind($kind) !== null;
    }

    /** @return list<string> */
    public function kinds(): array
    {
        return array_keys($this->codecs);
    }

    /** @return array<string, AnchorSelectorCodec> */
    public function all(): array
    {
        return $this->codecs;
    }
}

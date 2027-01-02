<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Support;

use JsonException;
use Packman\Attributes\Internal;

/** Shared array/JSON normalization and deterministic UUID helpers for `vaulter-editor-pro-exchange`. */
#[Internal]
final class Payload
{
    /**
     * @param  array<array-key, mixed>  $raw
     * @return array<string, mixed>
     */
    public static function stringMap(array $raw): array
    {
        $out = [];
        foreach ($raw as $k => $v) {
            $out[(string) $k] = $v;
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public static function decodeJsonMap(mixed $raw): array
    {
        if (is_array($raw)) {
            return self::stringMap($raw);
        }
        if (! is_string($raw) || $raw === '') {
            return [];
        }
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

            return is_array($decoded) ? self::stringMap($decoded) : [];
        } catch (JsonException) {
            return [];
        }
    }

    /** @return list<array<string, mixed>> */
    public static function listOfStringMaps(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $item) {
            if (is_array($item)) {
                $out[] = self::stringMap($item);
            }
        }

        return $out;
    }

    public static function deterministicUuid(string $seed): string
    {
        $b = substr(hash('sha256', $seed), 0, 32);

        return sprintf(
            '%s-%s-%04x-%04x-%s',
            substr($b, 0, 8),
            substr($b, 8, 4),
            (hexdec(substr($b, 12, 4)) & 0x0FFF) | 0x4000,
            (hexdec(substr($b, 16, 4)) & 0x3FFF) | 0x8000,
            substr($b, 20, 12),
        );
    }
}

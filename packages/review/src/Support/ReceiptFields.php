<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Support;

use DateTimeImmutable;
use LogicException;
use Packman\Attributes\Internal;

/** Shared field readers and timestamp formatting for review idempotency receipt codecs. */
#[Internal]
final class ReceiptFields
{
    public const string TIME_FORMAT = 'Y-m-d\TH:i:s.uP';

    public static function assertVersion(int $version, string $kind, int $expected = 1): void
    {
        if ($version !== $expected) {
            throw new LogicException(sprintf('[Vaulter Review] Unknown receipt version %d for %s.', $version, $kind));
        }
    }

    /** @param array<array-key, mixed> $fields */
    public static function requireString(array $fields, string $key, bool $nonEmpty = false): string
    {
        $val = $fields[$key] ?? null;
        if (! is_string($val) || ($nonEmpty && $val === '')) {
            throw new LogicException(sprintf('[Vaulter Review] Receipt missing string "%s".', $key));
        }

        return $val;
    }

    /** @param array<array-key, mixed> $fields */
    public static function requireInt(array $fields, string $key): int
    {
        $val = $fields[$key] ?? null;
        if (! is_int($val)) {
            throw new LogicException(sprintf('[Vaulter Review] Receipt missing int "%s".', $key));
        }

        return $val;
    }

    public static function optionalString(mixed $raw): ?string
    {
        return is_string($raw) ? $raw : null;
    }

    public static function parseTime(string $iso): DateTimeImmutable
    {
        $dt = DateTimeImmutable::createFromFormat(self::TIME_FORMAT, $iso);
        if ($dt === false) {
            $dt = DateTimeImmutable::createFromFormat(DateTimeImmutable::ATOM, $iso);
        }

        return $dt !== false ? $dt : throw new LogicException(sprintf('[Vaulter Review] Invalid timestamp [%s] in receipt.', $iso));
    }

    public static function requiredTime(mixed $raw): DateTimeImmutable
    {
        return self::nullableTime($raw) ?? throw new LogicException('[Vaulter Review] Receipt missing valid timestamp.');
    }

    public static function nullableTime(mixed $raw): ?DateTimeImmutable
    {
        return is_string($raw) && $raw !== '' ? self::parseTime($raw) : null;
    }
}

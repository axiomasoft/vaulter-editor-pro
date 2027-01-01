<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Policies;

use Packman\Attributes\Internal;
use Vaulter\EditorPro\Exchange\Exceptions\ExchangeException;

#[Internal]
final class ExportJobOptions
{
    private const array ALLOWED = [
        'projection', 'title', 'creator',
        'enableDiscussions', 'enableRevisions', 'requireFormattingRevisions',
    ];

    /** @param array<string, mixed> $options */
    public static function assertAllowed(array $options): void
    {
        if (array_key_exists('resolved_sources', $options) || array_key_exists('resolvedSources', $options)) {
            throw ExchangeException::invalidCommand('Only the server can resolve source values.', 'reserved_source_options');
        }

        if (array_diff(array_keys($options), self::ALLOWED) !== []) {
            throw ExchangeException::invalidCommand('Unsupported export option.', 'invalid_export_options');
        }
    }
}

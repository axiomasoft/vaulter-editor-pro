<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Policies;

use Packman\Attributes\Api;
use Vaulter\EditorPro\Exchange\Exceptions\ExchangeException;

/**
 * Host opt-in policy restricting DOCX import registration and application to `snapshot` write mode.
 */
#[Api(since: '1.0')]
final readonly class PilotDocxSnapshotPolicy
{
    public function __construct(
        public bool $snapshotOnlyImports = false,
    ) {}

    public function allowsImportInWriteMode(string $writeMode): bool
    {
        return ! $this->snapshotOnlyImports || $writeMode === 'snapshot';
    }

    public function assertImportWriteMode(string $writeMode): void
    {
        if (! $this->allowsImportInWriteMode($writeMode)) {
            throw ExchangeException::pilotDocxSnapshotRequired($writeMode);
        }
    }
}

<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Contracts;

final readonly class LegacyMirrorKey
{
    public function __construct(
        public string $tenantId,
        public string $documentId,
        public string $proposalId,
        public string $suggestionId,
    ) {}
}

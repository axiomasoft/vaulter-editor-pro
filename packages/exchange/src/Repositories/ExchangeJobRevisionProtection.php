<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Repositories;

use Packman\Attributes\Internal;
use Vaulter\Documents\Contracts\RevisionPruneProtection;
use Vaulter\Support\Identity;

/**
 * Protects revision IDs referenced by `v_document_exchange_jobs.source_revision_id` (`ON DELETE RESTRICT`).
 */
#[Internal]
final readonly class ExchangeJobRevisionProtection implements RevisionPruneProtection
{
    public function __construct(private ExchangeLookup $lookup) {}

    /** @return list<string> */
    public function protectedRevisionIds(string $documentId): array
    {
        $conn = $this->lookup->connection();

        return array_values(array_map(
            Identity::stringify(...),
            $conn->table($this->lookup->table('document_exchange_jobs'))
                ->where('document_id', $documentId)
                ->whereNotNull('source_revision_id')
                ->distinct()
                ->pluck('source_revision_id')
                ->all(),
        ));
    }
}

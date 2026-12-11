<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Repositories;

use Illuminate\Database\Query\Builder;
use Packman\Attributes\Internal;
use Vaulter\Documents\Contracts\RevisionPruneProtection;
use Vaulter\Support\Identity;

/**
 * Protects revision IDs referenced by active (non-revoked, non-expired) document releases.
 */
#[Internal]
final readonly class ExchangeReleaseRevisionProtection implements RevisionPruneProtection
{
    public function __construct(private ExchangeLookup $lookup) {}

    /** @return list<string> */
    public function protectedRevisionIds(string $documentId): array
    {
        $conn = $this->lookup->connection();
        $now = $this->lookup->dbNow($conn);

        return array_values(array_map(
            Identity::stringify(...),
            $conn->table($this->lookup->table('document_releases'))
                ->where('document_id', $documentId)
                ->whereNull('revoked_at')
                ->where(static fn (Builder $q): Builder => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now))
                ->distinct()
                ->pluck('revision_id')
                ->all(),
        ));
    }
}

<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Jobs;

use Packman\Attributes\Internal;
use Vaulter\Drive\Contracts\Deletion\DriveContext;
use Vaulter\Drive\Contracts\Deletion\NodeDeletionGuard;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeLookup;
use Vaulter\EditorPro\Exchange\Repositories\ExchangePinRepository;
use Vaulter\Support\Identity;

/**
 * Drive calls tagged guards inside the locked purge transaction. By NodePurged,
 * the document and revision cascades have already erased the pin owner IDs.
 */
#[Internal]
final readonly class ReleaseExchangePinsOnPurge implements NodeDeletionGuard
{
    public function __construct(
        private ExchangeLookup $lookup,
        private ExchangePinRepository $pins,
    ) {}

    public function assertCanDelete(DriveContext $context): void
    {
        if ($context->operation !== 'node.purge') {
            return;
        }

        foreach (array_chunk($context->nodeIds, 500) as $nodeIds) {
            // Lock the parents before collecting owners so no new FK references can appear.
            $documents = $this->lookup->connection()->table($this->lookup->table('documents'))
                ->where('tenant_id', $context->tenantId)
                ->whereIn('node_id', $nodeIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id');

            if ($documents->isNotEmpty()) {
                $this->pins->releaseForDocuments(array_values($documents->map(Identity::stringify(...))->all()));
            }
        }
    }
}

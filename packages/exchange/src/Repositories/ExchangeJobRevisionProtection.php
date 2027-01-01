<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Repositories;

use Packman\Attributes\Internal;
use Vaulter\Documents\Contracts\RevisionPruneProtection;
use Vaulter\EditorPro\Exchange\Enums\ExchangeJobKind;
use Vaulter\EditorPro\Exchange\Enums\ExchangeJobState;
use Vaulter\Support\Identity;

/** Protects source revisions and restore evidence needed by unsettled journal imports. */
#[Internal]
final readonly class ExchangeJobRevisionProtection implements RevisionPruneProtection
{
    public function __construct(private ExchangeLookup $lookup) {}

    /** @return list<string> */
    public function protectedRevisionIds(string $documentId): array
    {
        $conn = $this->lookup->connection();

        $jobs = $conn->table($this->lookup->table('document_exchange_jobs'))->where('document_id', $documentId);
        $ids = (clone $jobs)->whereNotNull('source_revision_id')->distinct()->pluck('source_revision_id')->all();

        // Deleting either side erases the restore marker. Only the first transition matters.
        $epochs = $jobs->where('kind', ExchangeJobKind::Import->value)
            ->where('state', ExchangeJobState::PreviewReady->value)->whereNotNull('apply_command_id')
            ->selectRaw('source_generation + 1');
        $restores = $conn->table($this->lookup->table('document_revisions'))
            ->where('document_id', $documentId)->whereIn('collab_epoch', $epochs)
            ->whereNotNull('restored_from_revision_id')->get(['id', 'restored_from_revision_id']);
        foreach ($restores as $restore) {
            $ids[] = $restore->id;
            $ids[] = $restore->restored_from_revision_id;
        }

        return array_values(array_unique(array_map(Identity::stringify(...), $ids)));
    }
}

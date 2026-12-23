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
    public const string WORKBOOK = 'sheets.workbook_revision';

    public function __construct(private ExchangeLookup $lookup) {}

    /** @return list<string> */
    public function protectedRevisionIds(string $documentId): array
    {
        $conn = $this->lookup->connection();
        $now = $this->lookup->dbNow($conn);

        $active = $conn->table($this->lookup->table('document_releases').' as h')
            ->whereNull('h.revoked_at')
            ->where(static fn (Builder $q): Builder => $q->whereNull('h.expires_at')->orWhere('h.expires_at', '>', $now));
        // A prune can have read its first snapshot before it waited for the document lock.
        if (in_array($conn->getDriverName(), ['mysql', 'mariadb'], true)) {
            $active->sharedLock();
        }
        $ids = (clone $active)->where('h.document_id', $documentId)->pluck('h.revision_id')->all();
        $node = $conn->table($this->lookup->table('documents'))
            ->where('id', $documentId)->where('type', 'vaulter/spreadsheet')->value('node_id');
        if ($node !== null) {
            $sources = $active
                ->join($this->lookup->table('document_release_sources').' as s', 's.release_id', '=', 'h.id')
                ->where('s.source_kind', self::WORKBOOK)
                ->where('s.source_node_id', Identity::stringify($node))
                ->whereNotNull('s.source_revision_id')
                ->pluck('s.source_revision_id');
            $ids = [...$ids, ...$sources];
        }

        $layoutIds = [];
        $schema = $conn->getSchemaBuilder();
        $layoutTable = $this->lookup->table('approved_layout_snapshots');
        if ($schema->hasTable($layoutTable)) {
            $layoutIds = $conn->table($layoutTable)
                ->where('document_id', $documentId)
                ->pluck('revision_id')
                ->all();
        }

        return array_values(array_unique(array_map(Identity::stringify(...), [...$ids, ...$layoutIds])));
    }
}

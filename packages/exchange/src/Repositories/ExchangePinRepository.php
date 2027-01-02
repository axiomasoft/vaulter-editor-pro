<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Repositories;

use Illuminate\Database\Connection;
use Illuminate\Support\Collection;
use Packman\Attributes\Internal;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Media\Contracts\Cas\BlobPins;
use Vaulter\Support\Identity;

#[Internal]
final readonly class ExchangePinRepository
{
    private const array OWNERS = [
        'document_exchange_jobs' => [ExchangeJobRepository::SOURCE_PIN_OWNER, ExchangeJobRepository::OUTPUT_PIN_OWNER],
        'document_releases' => [DocumentReleaseRepository::RELEASE_PIN_OWNER],
    ];

    public function __construct(
        private VaulterDatabase $database,
        private ExchangeLookup $lookup,
        private BlobPins $pins,
    ) {}

    /** @param list<int|string> $documentIds */
    public function releaseForDocuments(array $documentIds): void
    {
        foreach (self::OWNERS as $table => $owners) {
            // A worker must lock its job before pinning output. Hold that lock until the cascade.
            $this->lookup->connection()->table($this->lookup->table($table))
                ->whereIn('document_id', $documentIds)
                ->select('id')
                ->lockForUpdate()
                ->chunkById(500, function (Collection $rows) use ($owners): void {
                    $keys = $rows->pluck('id')->map(Identity::stringify(...));
                    foreach ($owners as $owner) {
                        $this->pins->releaseOwner($owner, static fn (): iterable => $keys);
                    }
                });
        }
    }

    /** Only the recovery command scans for missing owners, up to the phase limit per pin type. */
    public function recover(int $limit, bool $skipReleases): int
    {
        $released = 0;
        foreach (self::OWNERS as $table => $owners) {
            if ($skipReleases && $table === 'document_releases') {
                continue;
            }

            foreach ($owners as $owner) {
                $released += $this->releaseOrphans($table, $owner, $limit);
            }
        }

        return $released;
    }

    private function releaseOrphans(string $table, string $owner, int $limit): int
    {
        return $this->database->transaction(function (Connection $conn) use ($table, $owner, $limit): int {
            // Exchange reference keys are UUIDs. Cast the outer key to keep the owner PK indexed.
            $existing = $conn->table($this->lookup->table($table))
                ->whereRaw(match ($conn->getDriverName()) {
                    'pgsql' => 'id = CAST(reference_key AS uuid)',
                    'mysql', 'mariadb' => 'id = CAST(reference_key AS CHAR(36))',
                    default => 'id = reference_key',
                });
            $keys = $conn->table($this->lookup->table('blob_references'))
                ->where('owner_type', $owner)
                ->whereNotExists($existing)
                ->distinct()
                ->orderBy('reference_key')
                ->limit($limit)
                ->pluck('reference_key')
                ->map(Identity::stringify(...));

            return $this->pins->releaseOwner($owner, static fn (): iterable => $keys);
        });
    }
}

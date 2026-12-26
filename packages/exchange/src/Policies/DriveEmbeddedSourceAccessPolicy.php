<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Policies;

use Packman\Attributes\Api;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Exceptions\Profiles\ProfileRestrictionException;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Contracts\BatchEmbeddedSourceAccessPolicy;
use Vaulter\EditorPro\Exchange\Http\Support\ExchangeDriveHandle;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeLookup;
use Vaulter\Support\Identity;

/**
 * Default live ACL gate requiring View + Download + non-trashed status on every source node
 * referenced by an immutable document release.
 */
#[Api(since: '1.0')]
final readonly class DriveEmbeddedSourceAccessPolicy implements BatchEmbeddedSourceAccessPolicy
{
    public function __construct(
        private Vaulter $vaulter,
        private ?ExchangeLookup $lookup = null,
    ) {}

    /** @param array<string, mixed> $sourceSelector */
    public function allowsSource(
        DriveContext $context,
        string $sourceKind,
        string $sourceNodeId,
        ?string $sourceRevisionId,
        array $sourceSelector,
    ): bool {
        try {
            $drive = ExchangeDriveHandle::fromContext($this->vaulter, $context);
            $node = $drive->nodes()->find($sourceNodeId);
            if ($node->trashedAt !== null) {
                return false;
            }
            $abilities = $drive->nodes()->abilities($node->id)->flags;

            return ($abilities[Ability::View->value] ?? false) === true
                && ($abilities[Ability::Download->value] ?? false) === true;
        } catch (NodeNotFoundException|PermissionDeniedException|ProfileRestrictionException) {
            return false;
        }
    }

    /**
     * @param  array<string, array{sourceKind: string, sourceNodeId: string, sourceRevisionId: ?string, sourceSelector: array<string, mixed>}>  $sources
     * @return array<string, bool>
     */
    public function allowsSources(DriveContext $context, array $sources): array
    {
        if ($sources === []) {
            return [];
        }

        $nodeAllowed = [];
        $uniqueNodeIds = [];
        foreach ($sources as $source) {
            $nodeId = $source['sourceNodeId'];
            if (! array_key_exists($nodeId, $nodeAllowed)) {
                $nodeAllowed[$nodeId] = false;
                $uniqueNodeIds[] = $nodeId;
            }
        }

        if ($this->lookup === null) {
            foreach ($uniqueNodeIds as $nodeId) {
                $nodeAllowed[$nodeId] = $this->allowsSource($context, '', $nodeId, null, []);
            }
        } else {
            try {
                $drive = ExchangeDriveHandle::fromContext($this->vaulter, $context);
                $driveSnap = $drive->snapshot();
                $candidateIds = array_values(array_filter(
                    $uniqueNodeIds,
                    fn (string $id): bool => $this->lookup->fitsKey($id),
                ));

                $activeNodeIds = [];
                if ($candidateIds !== []) {
                    $conn = $this->lookup->connection();
                    $nodesTable = $this->lookup->table('nodes');
                    foreach (array_chunk($candidateIds, 500) as $chunk) {
                        $rows = $conn->table($nodesTable)
                            ->where('drive_id', $driveSnap->id)
                            ->whereNull('trashed_at')
                            ->whereIn('id', $chunk)
                            ->pluck('id');
                        foreach ($rows as $rowId) {
                            $activeNodeIds[] = Identity::stringify($rowId);
                        }
                    }
                }

                if ($activeNodeIds !== []) {
                    $abilitiesByNode = $drive->nodes()->abilitiesMany($activeNodeIds);
                    foreach ($activeNodeIds as $activeId) {
                        $flags = isset($abilitiesByNode[$activeId]) ? $abilitiesByNode[$activeId]->flags : [];
                        $nodeAllowed[$activeId] = ($flags[Ability::View->value] ?? false) === true
                            && ($flags[Ability::Download->value] ?? false) === true;
                    }
                }
            } catch (NodeNotFoundException|PermissionDeniedException|ProfileRestrictionException) {
                // Fail closed: all nodes remain false.
            }
        }

        $results = [];
        foreach ($sources as $key => $source) {
            $results[$key] = $nodeAllowed[$source['sourceNodeId']] ?? false;
        }

        return $results;
    }
}

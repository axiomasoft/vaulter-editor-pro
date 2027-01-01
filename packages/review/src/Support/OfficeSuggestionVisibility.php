<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Support;

use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Query\Builder;
use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\EditorPro\Review\Contracts\BatchProposalVisibilityPolicy;
use Vaulter\EditorPro\Review\Contracts\ProposalVisibilityPolicy;
use Vaulter\EditorPro\Review\Repositories\ReviewLookup;

/** Applies the host's current Office visibility policy before hydrating suggestion payloads. */
#[Api(since: '1.0')]
final readonly class OfficeSuggestionVisibility
{
    #[Internal]
    public function __construct(private Container $container, private ReviewLookup $lookup) {}

    public function apply(Builder $query, ?DriveContext $viewer): Builder
    {
        $policy = $this->policy($viewer);
        if ($policy === null || $viewer === null) {
            return $query->whereNull('proposal_id');
        }
        $tenant = (string) $this->lookup->normalizeTenantId($viewer->operation->tenant->id);
        $mirrorTable = $this->lookup->table('review_proposal_mirrors');
        $suggestionTable = $this->lookup->table('document_suggestions');
        /** @var iterable<\stdClass&object{id:string, document_id:int|string, proposal_id:string, target_block_id:string}> $candidates */
        $candidates = (clone $query)->reorder()->whereNotNull('proposal_id')->whereExists(
            static fn (Builder $mirrors) => $mirrors->selectRaw('1')->from($mirrorTable)
                ->where('tenant_id', $tenant)->whereColumn('suggestion_id', $suggestionTable.'.id')
                ->whereColumn('proposal_id', $suggestionTable.'.proposal_id'),
        )->get(['id', 'document_id', 'proposal_id', 'target_block_id']);
        $visible = [];
        foreach ($candidates as $row) {
            if ($policy->canRead($viewer, (string) $row->document_id, $row->proposal_id, $row->target_block_id)) {
                $visible[] = $row->id;
            }
        }

        return $query->where(static fn (Builder $rows) => $rows->whereNull('proposal_id')->orWhereIn('id', $visible));
    }

    public function withPhase(Builder $query): Builder
    {
        $table = $this->lookup->table('document_suggestions');

        return $query->select($table.'.*')->selectSub(
            $this->lookup->connection()->table($this->lookup->table('review_proposal_mirrors'))
                ->whereColumn('suggestion_id', $table.'.id')->select('phase'),
            'office_phase',
        );
    }

    public function canRead(?DriveContext $viewer, string $document, string $proposal, string $block): bool
    {
        return $viewer !== null && $this->policy($viewer)?->canRead($viewer, $document, $proposal, $block) === true;
    }

    /** @param list<array{office_proposal_id:string,target_block_id:string}> $targets */
    public function canReadAll(DriveContext $viewer, string $document, array $targets): bool
    {
        $policy = $this->policy($viewer);
        if ($policy === null) {
            return false;
        }
        if ($policy instanceof BatchProposalVisibilityPolicy) {
            return $policy->canReadAll($viewer, $document, $targets);
        }

        // Older hosts expose only a scalar authorization decision.
        return array_all($targets, static fn (array $target): bool => $policy->canRead(
            $viewer, $document, $target['office_proposal_id'], $target['target_block_id'],
        ));
    }

    private function policy(?DriveContext $viewer): ?ProposalVisibilityPolicy
    {
        return $viewer !== null && $this->container->bound(ProposalVisibilityPolicy::class)
            ? $this->container->make(ProposalVisibilityPolicy::class) : null;
    }
}

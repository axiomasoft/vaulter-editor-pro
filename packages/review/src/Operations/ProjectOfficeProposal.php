<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Operations;

use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;
use stdClass;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\Content\TipTap\TipTapContent;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Documents\Exceptions\DocumentContentDegradedException;
use Vaulter\Documents\Exceptions\DocumentTypeUnavailableException;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Exceptions\DriveArchivedException;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Review\Anchors\SnapshotAnchorResolver;
use Vaulter\EditorPro\Review\Contracts\LegacyAttachResult;
use Vaulter\EditorPro\Review\Contracts\LegacyMirrorKey;
use Vaulter\EditorPro\Review\Contracts\LegacyMirrorPage;
use Vaulter\EditorPro\Review\Contracts\MirrorPhase;
use Vaulter\EditorPro\Review\Contracts\MirrorResult;
use Vaulter\EditorPro\Review\Contracts\OfficeMirrorState;
use Vaulter\EditorPro\Review\Contracts\PendingSuggestionReservations;
use Vaulter\EditorPro\Review\Contracts\ProposalMirrorPort;
use Vaulter\EditorPro\Review\Contracts\ProposalVisibilityPolicy;
use Vaulter\EditorPro\Review\Data\TextSuggestionInput;
use Vaulter\EditorPro\Review\Exceptions\SuggestionConflictException;
use Vaulter\EditorPro\Review\Exceptions\UnsupportedSuggestionException;
use Vaulter\EditorPro\Review\Repositories\ReviewLookup;
use Vaulter\EditorPro\Review\Repositories\SuggestionRepository;
use Vaulter\EditorPro\Review\Suggestions\SnapshotTextEdit;
use Vaulter\EditorPro\Review\Support\OfficeEvidence;
use Vaulter\EditorPro\Review\Support\ReviewDriveHandle;

/**
 * Materializes the authenticated Office lifecycle on the Review connection.
 *
 * @phpstan-type BindingRow stdClass&object{
 *     project_scope: string, resource_id: string, document_id: int|string, plan_digest: string,
 *     identity_hash: string, event_hash: string, target_hash: ?string, phase: string,
 *     last_source_version: int|numeric-string, suggestion_id: ?string, result: string,
 *     legacy_status: ?string, receipt_id: ?string
 * }
 * @phpstan-type LegacyRow stdClass&object{
 *     tenant_id: int|string, document_id: int|string, proposal_id: string, id: string
 * }
 */
final readonly class ProjectOfficeProposal implements ProposalMirrorPort
{
    public function __construct(
        private VaulterDatabase $database,
        private ReviewLookup $lookup,
        private SuggestionRepository $suggestions,
        private Vaulter $vaulter,
        private DocumentsManager $documents,
        private Container $container,
    ) {}

    public function contractVersion(): int
    {
        return self::CONTRACT_VERSION;
    }

    public function project(OfficeMirrorState $event, ?DriveContext $editContext): MirrorResult
    {
        if (! $this->valid($event)) {
            return MirrorResult::IdentityMismatch;
        }

        return $this->database->transaction(function (Connection $conn) use ($event, $editContext): MirrorResult {
            if (! $this->lockDocument($conn, $event)) {
                return $this->binding($conn, $event)->exists()
                    ? MirrorResult::IdentityMismatch : MirrorResult::WorkspaceOnly;
            }

            $query = $this->binding($conn, $event);
            /** @var BindingRow|null $row */
            $row = $query->lockForUpdate()->first();
            if ($row === null) {
                // The unique tenant/proposal key also serializes attempts with a different document.
                $inserted = $this->insertBinding($conn, $event, null, MirrorResult::WorkspaceOnly);
                /** @var BindingRow|null $row */
                $row = $query->lockForUpdate()->first();
                if ($inserted) {
                    $legacy = $this->legacyCandidates($conn, $event)->exists();
                    $id = $legacy ? null : $this->materialize($conn, $event, $editContext);
                    if ($id !== null) {
                        $query->update(['suggestion_id' => $id, 'result' => MirrorResult::Projected->value]);
                    } elseif ($legacy) {
                        $query->update(['legacy_status' => 'pending']);
                    }

                    return $id !== null ? MirrorResult::Projected : MirrorResult::WorkspaceOnly;
                }
            }

            if ($row === null || ! $this->sameIdentity($row, $event)) {
                return MirrorResult::IdentityMismatch;
            }
            $previous = MirrorPhase::from($row->phase);
            if ($event->sourceVersion === (int) $row->last_source_version) {
                $exact = hash_equals($row->event_hash, $this->eventHash($event));
                if (! $exact && ! hash_equals($row->event_hash, $this->eventHash($event, false))) {
                    return MirrorResult::IdentityMismatch;
                }
                if ($row->suggestion_id === null) {
                    return $this->recoverHistory($conn, $query, $row, $event, $editContext)
                        ? MirrorResult::Projected : MirrorResult::AlreadyApplied;
                }
                if (! $exact) {
                    // An older adapter delivered the same decision before the
                    // worker learned its identifiers. Allow enrichment once.
                    if (! $this->advance($conn, $row->suggestion_id, $event)) {
                        return MirrorResult::IdentityMismatch;
                    }
                    $query->update(['event_hash' => $this->eventHash($event)]);
                }

                return MirrorResult::AlreadyApplied;
            }
            if ($event->sourceVersion < (int) $row->last_source_version) {
                return $event->phase->terminal() && ! hash_equals($row->event_hash, $this->eventHash($event))
                    ? MirrorResult::IdentityMismatch : MirrorResult::AlreadyApplied;
            }
            if ($previous->terminal() || $event->phase === MirrorPhase::Prepared || $event->phase === $previous) {
                return MirrorResult::IdentityMismatch;
            }

            if ($row->suggestion_id !== null) {
                if (! $this->advance($conn, $row->suggestion_id, $event)) {
                    return MirrorResult::IdentityMismatch;
                }
            } elseif ($this->recoverHistory($conn, $query, $row, $event, $editContext)) {
                return MirrorResult::Projected;
            }
            $query->update($this->version($event) + ['target_hash' => $row->target_hash ?? $this->targetHash($event)]);

            return MirrorResult::from($row->result);
        });
    }

    /**
     * A terminal record needs no open reservation. Never replay a document write,
     * reopen a closed decision or bypass the legacy attachment checks.
     *
     * @param BindingRow $row
     */
    private function recoverHistory(Connection $conn, Builder $binding, stdClass $row, OfficeMirrorState $event, ?DriveContext $context): bool
    {
        if ($context === null || $row->legacy_status !== null || $event->target === null
            || ! in_array($event->phase, [MirrorPhase::Committed, MirrorPhase::Declined], true)
            || $this->legacyCandidates($conn, $event)->exists()) {
            return false;
        }
        $id = $this->materialize($conn, $event, $context);
        if ($id === null) {
            return false;
        }
        $binding->update($this->version($event) + [
            'suggestion_id' => $id,
            'result' => MirrorResult::Projected->value,
            'target_hash' => $this->targetHash($event),
        ]);

        return true;
    }

    public function scanLegacyProposals(string $tenantId, ?string $cursor, int $limit): LegacyMirrorPage
    {
        if (! $this->lookup->fitsTenantKey($tenantId)) {
            return new LegacyMirrorPage([], null);
        }
        if ($cursor !== null && ! Str::isUuid($cursor)) {
            throw new InvalidArgumentException('Invalid suggestion cursor.');
        }
        $conn = $this->lookup->connection();
        $limit = max(1, min(200, $limit));
        /** @var list<LegacyRow> $rows */
        $rows = $this->suggestions->query($conn)->where('tenant_id', $tenantId)->whereNotNull('proposal_id')
            ->whereNotIn('id', $conn->table($this->lookup->table('review_proposal_mirrors'))->whereNotNull('suggestion_id')->select('suggestion_id'))
            ->when($cursor !== null, static fn (Builder $query) => $query->where('id', '>', $cursor))
            ->orderBy('id')->limit($limit + 1)->get(['tenant_id', 'document_id', 'proposal_id', 'id'])->all();
        $more = count($rows) > $limit;
        if ($more) {
            array_pop($rows);
        }

        $items = [];
        foreach ($rows as $row) {
            $items[] = new LegacyMirrorKey((string) $row->tenant_id, (string) $row->document_id, $row->proposal_id, $row->id);
        }

        return new LegacyMirrorPage($items, $more ? ($items[array_key_last($items)]->suggestionId ?? null) : null);
    }

    public function attachLegacySuggestion(LegacyMirrorKey $key, OfficeMirrorState $authoritative): LegacyAttachResult
    {
        $event = $authoritative;
        if (! $this->valid($event) || $event->tenantId !== $key->tenantId
            || $event->documentId !== $key->documentId || $event->proposalId !== $key->proposalId) {
            return LegacyAttachResult::ScopeMismatch;
        }

        return $this->database->transaction(function (Connection $conn) use ($event, $key): LegacyAttachResult {
            if (! $this->lockDocument($conn, $event)) {
                return LegacyAttachResult::ScopeMismatch;
            }

            $query = $this->binding($conn, $event);
            /** @var BindingRow|null $binding */
            $binding = (clone $query)->lockForUpdate()->first();
            if ($binding !== null && ! $this->sameIdentity($binding, $event)) {
                return LegacyAttachResult::ScopeMismatch;
            }
            $candidates = $this->legacyCandidates($conn, $event)->orderBy('id')->limit(2)->lockForUpdate()->get();
            if ($candidates->count() > 1) {
                if ($binding === null) {
                    $this->insertBinding($conn, $event, null, MirrorResult::WorkspaceOnly);
                }
                $query->update(['suggestion_id' => null, 'result' => MirrorResult::WorkspaceOnly->value, 'legacy_status' => 'blocked']);

                return LegacyAttachResult::Duplicate;
            }
            $candidate = $candidates->first();
            if ($candidate === null || $candidate->id !== $key->suggestionId) {
                return LegacyAttachResult::NotFound;
            }
            if ($binding !== null) {
                if ($binding->suggestion_id === $key->suggestionId) {
                    return LegacyAttachResult::Attached;
                }
                if ($binding->legacy_status !== 'pending' || (int) $binding->last_source_version !== $event->sourceVersion
                    || (! hash_equals($binding->event_hash, $this->eventHash($event))
                        && ! hash_equals($binding->event_hash, $this->eventHash($event, false)))) {
                    return LegacyAttachResult::ScopeMismatch;
                }
            }
            if (! $this->matchesLegacy($conn, $candidate, $event) || ! $this->container->bound(ProposalVisibilityPolicy::class)) {
                if ($binding === null) {
                    $this->insertBinding($conn, $event, null, MirrorResult::WorkspaceOnly);
                }
                $query->update(['legacy_status' => 'blocked']);

                return LegacyAttachResult::ScopeMismatch;
            }
            if ($binding !== null) {
                $query->update([
                    'suggestion_id' => $key->suggestionId,
                    'result' => MirrorResult::Projected->value,
                    'legacy_status' => null,
                    'event_hash' => $this->eventHash($event),
                    'target_hash' => $this->targetHash($event),
                ]);
            } elseif (! $this->insertBinding($conn, $event, $key->suggestionId, MirrorResult::Projected)) {
                return LegacyAttachResult::ScopeMismatch;
            }
            if (! $this->advance($conn, $key->suggestionId, $event)) {
                throw new SuggestionConflictException('A linked proposal changed during reconciliation.');
            }

            return LegacyAttachResult::Attached;
        });
    }

    private function lockDocument(Connection $conn, OfficeMirrorState $event): bool
    {
        return $conn->table($this->lookup->table('documents'))
            ->where('id', $event->documentId)->where('node_id', $event->resourceId)
            ->where(function (Builder $tenants) use ($event): void {
                $tenants->where('tenant_id', $event->tenantId);
                if ($event->tenantId === (string) $this->lookup->normalizeTenantId(null)) {
                    $tenants->orWhereNull('tenant_id');
                }
            })->lockForUpdate()->first(['id']) !== null;
    }

    private function binding(Connection $conn, OfficeMirrorState $event): Builder
    {
        return $conn->table($this->lookup->table('review_proposal_mirrors'))
            ->where('tenant_id', $event->tenantId)->where('proposal_id', $event->proposalId);
    }

    private function legacyCandidates(Connection $conn, OfficeMirrorState $event): Builder
    {
        return $this->suggestions->query($conn)->where('tenant_id', $event->tenantId)->where('proposal_id', $event->proposalId);
    }

    private function insertBinding(Connection $conn, OfficeMirrorState $event, ?string $id, MirrorResult $result): bool
    {
        return $conn->table($this->lookup->table('review_proposal_mirrors'))->insertOrIgnore($this->version($event) + [
            'id' => (string) Str::uuid7(),
            'tenant_id' => $event->tenantId,
            'project_scope' => $event->projectId,
            'resource_id' => $event->resourceId,
            'document_id' => $event->documentId,
            'proposal_id' => $event->proposalId,
            'plan_digest' => $event->planDigest,
            'identity_hash' => $this->identityHash($event),
            'suggestion_id' => $id,
            'result' => $result->value,
            'target_hash' => $this->targetHash($event),
        ]) === 1;
    }

    private function valid(OfficeMirrorState $event): bool
    {
        foreach ([$event->executorSubject, $event->decisionId, $event->commandId] as $identifier) {
            if ($identifier !== null && ! OfficeEvidence::validIdentifier($identifier)) {
                return false;
            }
        }

        return $event->sourceVersion > 0 && Str::isUuid($event->proposalId) && $this->lookup->fitsTenantKey($event->tenantId)
            && $this->lookup->fitsKey($event->documentId) && $this->lookup->fitsKey($event->resourceId)
            && preg_match('/\A[0-9a-f]{64}\z/', $event->planDigest) === 1
            && ($event->phase === MirrorPhase::Committed ? Str::isUuid($event->receiptId ?? '') : $event->receiptId === null)
            && (! in_array($event->phase, [MirrorPhase::Approved, MirrorPhase::Committed, MirrorPhase::Declined], true)
                || ($event->decidedBySubject !== null && $event->decidedAt !== null));
    }

    /** @param BindingRow $row */
    private function sameIdentity(stdClass $row, OfficeMirrorState $event): bool
    {
        $targetHash = $this->targetHash($event);

        return $row->project_scope === $event->projectId && $row->resource_id === $event->resourceId
            && (string) $row->document_id === $event->documentId && hash_equals($row->plan_digest, $event->planDigest)
            && hash_equals($row->identity_hash, $this->identityHash($event))
            && ($row->target_hash === null || $targetHash === null || hash_equals($row->target_hash, $targetHash))
            && ($row->receipt_id === null || $event->phase !== MirrorPhase::Committed || $row->receipt_id === $event->receiptId);
    }

    /** @return array<string, int|string|null> */
    private function version(OfficeMirrorState $event): array
    {
        return [
            'last_source_version' => $event->sourceVersion,
            'phase' => $event->phase->value,
            'event_hash' => $this->eventHash($event),
            'receipt_id' => $event->receiptId,
            'reason' => $event->reason,
            'occurred_at' => $event->occurredAt->format('Y-m-d H:i:sP'),
        ];
    }

    private function identityHash(OfficeMirrorState $event): string
    {
        return hash('sha256', json_encode([
            $event->initiatorSubject, $event->generation, $event->basePosition, $event->schemaVersion,
        ], JSON_THROW_ON_ERROR));
    }

    private function eventHash(OfficeMirrorState $event, bool $includeEvidence = true): string
    {
        // Preserve the v1 hash byte for byte for deliveries from existing adapters.
        $extended = $includeEvidence && ($event->executorSubject !== null || $event->decisionId !== null || $event->commandId !== null);

        return hash('sha256', json_encode([
            $event->phase->value, $event->initiatorSubject, $event->decidedBySubject,
            $event->decidedAt?->getTimestamp(), $event->occurredAt->getTimestamp(), $event->receiptId,
            $event->generation, $event->basePosition, $event->schemaVersion, $event->reason,
            ...($extended ? [$event->executorSubject, $event->decisionId, $event->commandId] : []),
        ], JSON_THROW_ON_ERROR));
    }

    private function targetHash(OfficeMirrorState $event): ?string
    {
        return $event->target === null ? null : hash('sha256', json_encode($event->target, JSON_THROW_ON_ERROR));
    }

    private function materialize(Connection $conn, OfficeMirrorState $event, ?DriveContext $context): ?string
    {
        $target = $event->target;
        if ($context === null || $target === null || $context->actor->authorizable() === null
            || (string) $this->lookup->normalizeTenantId($context->operation->tenant->id) !== $event->tenantId
            || ! $this->container->bound(ProposalVisibilityPolicy::class)) {
            return null;
        }
        $policy = $this->container->make(ProposalVisibilityPolicy::class);
        try {
            $drive = ReviewDriveHandle::fromContext($this->vaulter, $context);
            $node = $drive->nodes()->find($event->resourceId);
            if (($drive->nodes()->abilities($node)->flags[Ability::Edit->value] ?? false) !== true
                || ! $policy->canRead($context, $event->documentId, $event->proposalId, $target->blockId)) {
                return null;
            }
            $docs = $this->documents->in($drive);
            $meta = $docs->metadata($node);
            if ($meta->documentId !== $event->documentId || $meta->type !== 'vaulter/rich-text'
                || $meta->generation !== $event->generation || $meta->schemaVersion !== $event->schemaVersion
                || $target->toUtf16 - $target->fromUtf16 !== SnapshotAnchorResolver::utf16Length($target->before)) {
                return null;
            }

            $id = (string) Str::uuid7();
            $input = new TextSuggestionInput(
                $id, $id, $event->generation, $event->basePosition, $event->schemaVersion,
                $target->blockId, $target->fromUtf16, $target->toUtf16, $target->before, $target->after, $event->proposalId,
            );
            if (! $event->phase->terminal()) {
                $content = $docs->content($node)->content;
                if (! $content instanceof TipTapContent) {
                    return null;
                }
                (new SnapshotTextEdit($target->blockId, $input->from, $input->to, $input->before, $input->after))->apply($content->toArray());
                $reservations = $this->container->bound(PendingSuggestionReservations::class)
                    ? $this->container->make(PendingSuggestionReservations::class) : null;
                $this->suggestions->assertOpenCapacity($conn, $event->documentId, $event->generation, $reservations);
            }
        } catch (NodeNotFoundException|PermissionDeniedException|DriveArchivedException|DocumentContentDegradedException|DocumentTypeUnavailableException
            |SuggestionConflictException|UnsupportedSuggestionException|InvalidArgumentException) {
                return null;
            }

        $this->suggestions->query($conn)->insert($this->decision($event) + [
            'id' => $id,
            'group_id' => $id,
            'tenant_id' => $event->tenantId,
            'document_id' => $event->documentId,
            'proposal_id' => $event->proposalId,
            'generation' => $event->generation,
            'schema_version' => $event->schemaVersion,
            'base_position' => $event->basePosition,
            'author_subject' => $event->initiatorSubject,
            'provenance_json' => SuggestionRepository::encodeProvenance(['office' => OfficeEvidence::fromEvent($event)]),
            'kind' => $input->kind,
            'target_block_id' => $target->blockId,
            'target_selector' => SuggestionRepository::selector($input->from, $input->to, null, false),
            'payload' => json_encode(['before' => $input->before, 'after' => $input->after], JSON_THROW_ON_ERROR),
        ]);

        return $id;
    }

    private function matchesLegacy(Connection $conn, stdClass $candidate, OfficeMirrorState $event): bool
    {
        $target = $event->target;
        $row = $this->suggestions->read($this->suggestions->query($conn)->where('id', $candidate->id))[0] ?? null;

        return $row !== null && $target !== null && $row->documentId === $event->documentId
            && $row->generation === $event->generation && $row->schemaVersion === $event->schemaVersion
            && in_array($row->authorSubject, [$event->initiatorSubject, $event->legacyAuthorSubject], true) && $row->targetBlockId === $target->blockId
            && $row->from === $target->fromUtf16 && $row->to === $target->toUtf16 && $row->before === $target->before && $row->after === $target->after
            && ($row->state === 'open' || $this->matchesClosedState($row->state, $row->receiptId, $event));
    }

    private function matchesClosedState(string $state, ?string $receiptId, OfficeMirrorState $event): bool
    {
        $desiredState = $this->decision($event)['state'];

        return $receiptId === $event->receiptId
            && ($state === $desiredState || ($state === 'rejected' && $desiredState === 'superseded' && $receiptId === null));
    }

    private function advance(Connection $conn, string $id, OfficeMirrorState $event): bool
    {
        $query = $this->suggestions->query($conn)->where('id', $id)->where('proposal_id', $event->proposalId);
        $row = $query->lockForUpdate()->first(['state', 'receipt_id', 'provenance_json']);
        if ($row === null || ! is_string($row->state) || ($row->receipt_id !== null && ! is_string($row->receipt_id))) {
            return false;
        }

        $provenance = SuggestionRepository::provenance($row->provenance_json ?? null) ?? [];
        $prior = OfficeEvidence::read($provenance['office'] ?? null);
        $facts = OfficeEvidence::fromEvent($event);
        foreach (['decision_id', 'command_id', 'reviewer_subject'] as $field) {
            if (isset($prior[$field], $facts[$field]) && $prior[$field] !== $facts[$field]) {
                return false;
            }
        }
        $provenance['office'] = $facts + $prior;
        $values = $this->decision($event) + ['provenance_json' => SuggestionRepository::encodeProvenance($provenance)];
        if ($row->state === $values['state'] && $row->receipt_id === $values['receipt_id']) {
            // Normalize a legacy transition to the authoritative decision timestamp.
            $query->update($values);
        } elseif ($row->state === 'open' || $this->matchesClosedState($row->state, $row->receipt_id, $event)) {
            $query->increment('version', 1, $values);
        } else {
            return false;
        }

        return true;
    }

    /** @return array{state:string,decided_by_subject:?string,decided_at:?string,receipt_id:?string} */
    private function decision(OfficeMirrorState $event): array
    {
        $state = match ($event->phase) {
            MirrorPhase::Prepared, MirrorPhase::Approved => 'open',
            MirrorPhase::Committed => 'accepted',
            MirrorPhase::Declined => 'rejected',
            default => 'superseded',
        };

        return [
            'state' => $state,
            'decided_by_subject' => $state === 'open' ? null : $event->decidedBySubject,
            'decided_at' => $state === 'open' ? null : ($event->decidedAt ?? $event->occurredAt)->format('Y-m-d H:i:sP'),
            'receipt_id' => $event->receiptId,
        ];
    }
}

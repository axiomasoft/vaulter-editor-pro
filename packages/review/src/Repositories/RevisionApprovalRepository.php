<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Repositories;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;
use stdClass;
use Vaulter\Data\Page;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\EditorPro\Review\Contracts\ApprovedReleaseLookup;
use Vaulter\EditorPro\Review\Data\ApprovalSourceData;
use Vaulter\EditorPro\Review\Data\ApprovalSourceInput;
use Vaulter\EditorPro\Review\Data\BindRevisionApprovalInput;
use Vaulter\EditorPro\Review\Data\RecordApprovalOutcomeInput;
use Vaulter\EditorPro\Review\Data\RevisionApprovalData;
use Vaulter\EditorPro\Review\Enums\ApprovalState;
use Vaulter\EditorPro\Review\Exceptions\RevisionApprovalConflictException;
use Vaulter\EditorPro\Review\Exceptions\RevisionApprovalNotFoundException;
use Vaulter\Support\Identity;

/**
 * Persistence repository for `v_document_revision_approvals` and `v_document_revision_approval_sources`.
 */
#[Internal]
final readonly class RevisionApprovalRepository implements ApprovedReleaseLookup
{
    public function __construct(
        private VaulterDatabase $database,
        private ReviewLookup $lookup,
    ) {}

    public function canonicalDigest(
        string $revisionId,
        ?string $contentSha256,
        BindRevisionApprovalInput $input,
    ): string {
        $sources = array_map(
            static fn (ApprovalSourceInput $src): array => [
                'source_kind' => $src->sourceKind,
                'source_node_id' => $src->sourceNodeId,
                'source_revision_id' => $src->sourceRevisionId,
                'source_selector' => self::sortRecursive($src->sourceSelector),
                'value_sha256' => $src->valueSha256,
            ],
            $input->sources,
        );
        usort($sources, static fn (array $a, array $b): int => [
            $a['source_kind'],
            $a['source_node_id'],
            $a['source_revision_id'] ?? '',
            $a['value_sha256'],
        ] <=> [
            $b['source_kind'],
            $b['source_node_id'],
            $b['source_revision_id'] ?? '',
            $b['value_sha256'],
        ]);

        return self::hashCanonical([
            'revision_id' => $revisionId,
            'content_sha256' => $contentSha256,
            'external_system' => $input->externalSystem,
            'external_assignment_id' => $input->externalAssignmentId,
            'anchor_block_id' => $input->anchorBlockId,
            'anchor_comment_id' => $input->anchorCommentId,
            'sources' => $sources,
        ]);
    }

    public function findExistingForAssignment(
        int|string $tenantId,
        string $externalSystem,
        string $externalAssignmentId,
    ): ?RevisionApprovalData {
        $conn = $this->lookup->connection();
        $row = $conn->table($this->lookup->table('document_revision_approvals'))
            ->where('tenant_id', $tenantId)
            ->where('external_system', $externalSystem)
            ->where('external_assignment_id', $externalAssignmentId)
            ->lockForUpdate()
            ->first();

        if (! $row instanceof stdClass) {
            return null;
        }

        return $this->hydrate($row);
    }

    public function insertBinding(
        int|string $tenantId,
        int|string $documentId,
        string $revisionId,
        string $holdId,
        BindRevisionApprovalInput $input,
        string $requestedBySubject,
        string $snapshotDigest,
    ): RevisionApprovalData {
        $conn = $this->lookup->connection();
        $approvalsTable = $this->lookup->table('document_revision_approvals');
        $sourcesTable = $this->lookup->table('document_revision_approval_sources');
        $id = (string) Str::uuid7();
        $nowDb = $this->lookup->dbNow();
        $eventHash = self::hashCanonical([
            'event' => 'bind',
            'approval_id' => $id,
            'source_version' => $input->sourceVersion,
            'assignee_subject' => $input->assigneeSubject,
            'snapshot_digest' => $snapshotDigest,
        ]);

        $conn->table($approvalsTable)->insert([
            'id' => $id,
            'tenant_id' => $tenantId,
            'document_id' => $documentId,
            'revision_id' => $revisionId,
            'hold_id' => $holdId,
            'external_system' => $input->externalSystem,
            'external_assignment_id' => $input->externalAssignmentId,
            'anchor_block_id' => $input->anchorBlockId,
            'anchor_comment_id' => $input->anchorCommentId,
            'state' => ApprovalState::Pending->value,
            'source_version' => $input->sourceVersion,
            'event_hash' => $eventHash,
            'requested_by_subject' => $requestedBySubject,
            'assignee_subject' => $input->assigneeSubject,
            'due_at' => $input->dueAt !== null ? Carbon::instance($input->dueAt)->utc()->toDateTimeString() : null,
            'decided_by_subject' => null,
            'decided_at' => null,
            'decision_note' => null,
            'snapshot_digest' => $snapshotDigest,
            'created_at' => $nowDb,
            'updated_at' => $nowDb,
        ]);

        foreach ($input->sources as $source) {
            $conn->table($sourcesTable)->insert([
                'id' => (string) Str::uuid7(),
                'approval_id' => $id,
                'tenant_id' => $tenantId,
                'source_kind' => $source->sourceKind,
                'source_node_id' => $source->sourceNodeId,
                'source_revision_id' => $source->sourceRevisionId,
                'source_selector_json' => json_encode(self::sortRecursive($source->sourceSelector), JSON_THROW_ON_ERROR),
                'resolved_value_json' => json_encode(self::sortRecursive($source->resolvedValue), JSON_THROW_ON_ERROR),
                'value_sha256' => $source->valueSha256,
                'created_at' => $nowDb,
            ]);
        }

        $inserted = $conn->table($approvalsTable)->where('id', $id)->first();
        if (! $inserted instanceof stdClass) {
            throw RevisionApprovalNotFoundException::forApproval($documentId, $id);
        }

        return $this->hydrate($inserted);
    }

    public function lockForUpdate(int|string $documentId, string|int $nodeId, string $approvalId): RevisionApprovalData
    {
        $row = $this->lookup->connection()->table($this->lookup->table('document_revision_approvals'))
            ->where('id', $approvalId)
            ->where('document_id', $documentId)
            ->lockForUpdate()
            ->first();

        if (! $row instanceof stdClass) {
            throw RevisionApprovalNotFoundException::forApproval($nodeId, $approvalId);
        }

        return $this->hydrate($row);
    }

    /**
     * @param  Closure(RevisionApprovalData): void  $authorize
     * @return array{approval: RevisionApprovalData, changed: bool}
     */
    public function recordOutcome(
        int|string $documentId,
        string|int $nodeId,
        string $approvalId,
        RecordApprovalOutcomeInput $input,
        string $decidedBySubject,
        Closure $authorize,
    ): array {
        return $this->database->transaction(function () use (
            $documentId,
            $nodeId,
            $approvalId,
            $input,
            $decidedBySubject,
            $authorize,
        ): array {
            $conn = $this->lookup->connection();
            $table = $this->lookup->table('document_revision_approvals');
            $current = $this->lockForUpdate($documentId, $nodeId, $approvalId);
            $authorize($current);

            if ($input->sourceVersion === $current->sourceVersion && hash_equals($current->eventHash, $input->eventHash)) {
                if ($current->state !== $input->state || $current->decisionNote !== $input->decisionNote
                    || ($input->assigneeSubject !== null && $input->assigneeSubject !== '' && $current->assigneeSubject !== $input->assigneeSubject)) {
                    throw RevisionApprovalConflictException::because(
                        'Outcome fields differ from the recorded workflow event.',
                        'approval_event_conflict',
                    );
                }

                return ['approval' => $current, 'changed' => false];
            }
            if ($input->sourceVersion <= $current->sourceVersion) {
                throw RevisionApprovalConflictException::because(
                    sprintf('Outcome source_version [%d] is not newer than stored version [%d].', $input->sourceVersion, $current->sourceVersion),
                    'stale_source_version',
                );
            }
            if ($current->state->isTerminal()) {
                throw RevisionApprovalConflictException::because(
                    sprintf('Approval [%s] is already in terminal state [%s].', $approvalId, $current->state->value),
                    'terminal_approval_state',
                );
            }

            $nowDb = $this->lookup->dbNow();
            $updates = [
                'state' => $input->state->value,
                'source_version' => $input->sourceVersion,
                'event_hash' => $input->eventHash,
                'decision_note' => $input->decisionNote,
                'updated_at' => $nowDb,
            ];
            if ($input->assigneeSubject !== null && $input->assigneeSubject !== '') {
                $updates['assignee_subject'] = $input->assigneeSubject;
            }
            if ($input->state->isTerminal()) {
                $updates['decided_by_subject'] = $decidedBySubject;
                $updates['decided_at'] = $nowDb;
            }

            $conn->table($table)->where('id', $approvalId)->update($updates);
            $updated = $conn->table($table)->where('id', $approvalId)->first();
            if (! $updated instanceof stdClass) {
                throw RevisionApprovalNotFoundException::forApproval($nodeId, $approvalId);
            }

            return ['approval' => $this->hydrate($updated), 'changed' => true];
        });
    }

    /** @return list<RevisionApprovalData> */
    public function listForDocument(int|string $documentId): array
    {
        if (! $this->lookup->fitsKey($documentId)) {
            return [];
        }

        $rows = $this->listing($documentId)->orderByDesc('created_at')->get();

        return $this->hydrateRows(array_values($rows->all()));
    }

    /** @return Page<RevisionApprovalData> */
    public function pageForDocument(int|string $documentId, ListOptions $options): Page
    {
        if (! $this->lookup->fitsKey($documentId)) {
            return new Page([], null);
        }
        $page = $this->lookup->uuidPage($this->listing($documentId), $options);

        return new Page($this->hydrateRows($page->items), $page->nextCursor);
    }

    private function listing(int|string $documentId): Builder
    {
        return $this->lookup->connection()
            ->table($this->lookup->table('document_revision_approvals'))
            ->where('document_id', $documentId);
    }

    public function findByExternal(
        int|string $documentId,
        string $externalSystem,
        string $externalAssignmentId,
    ): ?RevisionApprovalData {
        if (! $this->lookup->fitsKey($documentId)) {
            return null;
        }
        $row = $this->lookup->connection()
            ->table($this->lookup->table('document_revision_approvals'))
            ->where('document_id', $documentId)
            ->where('external_system', $externalSystem)
            ->where('external_assignment_id', $externalAssignmentId)
            ->first();

        return $row instanceof stdClass ? $this->hydrate($row) : null;
    }

    /** @param array<mixed> $frozen */
    public function matchesFrozenSource(ApprovalSourceInput $source, array $frozen): bool
    {
        return hash_equals(self::hashCanonical(get_object_vars($source)), self::hashCanonical($frozen));
    }

    /** Read the exact decision and active assignment hold. Lock only in the release commit transaction. */
    public function approvedForRelease(
        string $approvalId,
        string $documentId,
        string $revisionId,
        ?string $contentHash,
        bool $lock,
    ): ?RevisionApprovalData {
        if (! Str::isUuid($approvalId)) {
            return null;
        }
        $query = $this->lookup->connection()
            ->table($this->lookup->table('document_revision_approvals').' as a')
            ->join($this->lookup->table('document_revision_holds').' as h', 'a.hold_id', '=', 'h.id')
            ->where('a.id', $approvalId)->where('a.document_id', $documentId)->where('a.revision_id', $revisionId)
            ->where('a.state', ApprovalState::Approved->value)
            ->where('h.document_id', $documentId)->where('h.revision_id', $revisionId)
            ->where('h.owner_type', 'review.approval')->where('h.content_sha256', $contentHash)
            ->whereNull('h.released_at')
            ->where(fn (Builder $q) => $q->whereNull('h.expires_at')->orWhere('h.expires_at', '>', $this->lookup->dbNow()))
            ->select('a.*');
        if ($lock) {
            $query->sharedLock();
        }
        $row = $query->first();

        return $row instanceof stdClass ? $this->hydrate($row) : null;
    }

    private function hydrate(stdClass $row): RevisionApprovalData
    {
        return $this->hydrateRows([$row])[0];
    }

    /**
     * @param  list<stdClass>  $rows
     * @return list<RevisionApprovalData>
     */
    private function hydrateRows(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $sources = $this->lookup->connection()
            ->table($this->lookup->table('document_revision_approval_sources'))
            ->whereIn('approval_id', array_column($rows, 'id'))
            ->orderBy('source_kind')
            ->get();
        $grouped = [];
        foreach ($sources as $src) {
            $approvalId = Identity::stringify($src->approval_id ?? '');
            $grouped[$approvalId][] = new ApprovalSourceData(
                id: Identity::stringify($src->id ?? ''),
                approvalId: $approvalId,
                sourceKind: self::str($src->source_kind ?? null),
                sourceNodeId: self::str($src->source_node_id ?? null),
                sourceRevisionId: is_string($src->source_revision_id ?? null) ? $src->source_revision_id : null,
                sourceSelector: $this->decodeJsonObject($src->source_selector_json ?? null),
                resolvedValue: $this->decodeJsonObject($src->resolved_value_json ?? null),
                valueSha256: self::str($src->value_sha256 ?? null),
                createdAt: $this->toImmutable($src->created_at ?? null) ?? CarbonImmutable::now()->toDateTimeImmutable(),
            );
        }

        return array_map(fn (stdClass $row): RevisionApprovalData => $this->toData(
            $row,
            $grouped[Identity::stringify($row->id ?? '')] ?? [],
        ), $rows);
    }

    /** @param  list<ApprovalSourceData>  $sources */
    private function toData(stdClass $row, array $sources): RevisionApprovalData
    {
        $now = CarbonImmutable::now()->toDateTimeImmutable();

        return new RevisionApprovalData(
            id: Identity::stringify($row->id ?? ''),
            documentId: Identity::stringify($row->document_id ?? ''),
            revisionId: Identity::stringify($row->revision_id ?? ''),
            holdId: is_string($row->hold_id ?? null) ? $row->hold_id : null,
            externalSystem: self::str($row->external_system ?? null),
            externalAssignmentId: self::str($row->external_assignment_id ?? null),
            anchorBlockId: is_string($row->anchor_block_id ?? null) ? $row->anchor_block_id : null,
            anchorCommentId: is_string($row->anchor_comment_id ?? null) ? $row->anchor_comment_id : null,
            state: ApprovalState::from(self::str($row->state ?? null, ApprovalState::Pending->value)),
            sourceVersion: is_numeric($row->source_version ?? null) ? (int) $row->source_version : 1,
            eventHash: self::str($row->event_hash ?? null),
            requestedBySubject: self::str($row->requested_by_subject ?? null),
            assigneeSubject: self::str($row->assignee_subject ?? null),
            dueAt: $this->toImmutable($row->due_at ?? null),
            decidedBySubject: is_string($row->decided_by_subject ?? null) ? $row->decided_by_subject : null,
            decidedAt: $this->toImmutable($row->decided_at ?? null),
            decisionNote: is_string($row->decision_note ?? null) ? $row->decision_note : null,
            snapshotDigest: self::str($row->snapshot_digest ?? null),
            createdAt: $this->toImmutable($row->created_at ?? null) ?? $now,
            updatedAt: $this->toImmutable($row->updated_at ?? null) ?? $now,
            sources: $sources,
        );
    }

    private static function str(mixed $value, string $fallback = ''): string
    {
        return is_string($value) ? $value : $fallback;
    }

    /** @return array<string, mixed> */
    private function decodeJsonObject(mixed $raw): array
    {
        if (is_array($raw)) {
            /** @var array<string, mixed> $raw */
            return $raw;
        }
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            if (is_array($decoded)) {
                /** @var array<string, mixed> $decoded */
                return $decoded;
            }
        }

        return [];
    }

    private function toImmutable(mixed $value): ?DateTimeImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value);
        }
        if (is_string($value) && $value !== '') {
            return CarbonImmutable::parse($value, 'UTC')->toDateTimeImmutable();
        }

        return null;
    }

    private static function hashCanonical(mixed $value): string
    {
        return hash('sha256', json_encode(self::sortRecursive($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private static function sortRecursive(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(self::sortRecursive(...), $value);
        }
        ksort($value);
        foreach ($value as $k => $v) {
            $value[$k] = self::sortRecursive($v);
        }

        return $value;
    }
}

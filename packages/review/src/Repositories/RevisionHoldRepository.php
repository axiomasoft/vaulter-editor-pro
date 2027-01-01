<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Repositories;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;
use stdClass;
use Vaulter\Data\Page;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\Contracts\RevisionPruneProtection;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\EditorPro\Review\Configuration\ReviewOptions;
use Vaulter\EditorPro\Review\Data\RevisionHoldData;
use Vaulter\EditorPro\Review\Enums\HoldReason;
use Vaulter\EditorPro\Review\Exceptions\InvalidAnchorSelectorException;
use Vaulter\EditorPro\Review\Support\RevisionRetentionGuard;
use Vaulter\Support\Identity;

/**
 * Persistence repository for multi-owner retention holds (`v_document_revision_holds`).
 */
#[Internal]
final readonly class RevisionHoldRepository implements RevisionPruneProtection
{
    public const string WORKBOOK = 'sheets.workbook_revision';

    public function __construct(
        private VaulterDatabase $database,
        private ReviewLookup $lookup,
        private ReviewOptions $options,
    ) {}

    /** @return list<string> */
    public function protectedRevisionIds(string $documentId): array
    {
        if (! $this->options->enforceRetention || ! $this->lookup->fitsKey($documentId)) {
            return [];
        }

        $now = $this->lookup->dbNow();

        $conn = $this->lookup->connection();
        $active = $conn->table($this->lookup->table('document_revision_holds').' as h')
            ->whereNull('h.released_at')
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
                ->join($this->lookup->table('document_revision_approvals').' as a', 'a.hold_id', '=', 'h.id')
                ->join($this->lookup->table('document_revision_approval_sources').' as s', 's.approval_id', '=', 'a.id')
                ->where('s.source_kind', self::WORKBOOK)
                ->where('s.source_node_id', Identity::stringify($node))
                ->whereNotNull('s.source_revision_id')
                ->pluck('s.source_revision_id');
            $ids = [...$ids, ...$sources];
        }

        return array_values(array_unique(array_map(Identity::stringify(...), $ids)));
    }

    public function acquire(
        int|string $documentId,
        int|string $revisionId,
        int|string $tenantId,
        HoldReason $reason,
        string $ownerType,
        string $ownerRef,
        int $sourceGeneration,
        int $sourcePosition,
        ?string $contentSha256,
        string $heldBySubject,
        bool $canEdit,
        ?DateTimeImmutable $expiresAt = null,
    ): RevisionHoldData {
        /** @var RevisionHoldData $hold */
        $hold = $this->database->transaction(function () use (
            $documentId,
            $revisionId,
            $tenantId,
            $reason,
            $ownerType,
            $ownerRef,
            $sourceGeneration,
            $sourcePosition,
            $contentSha256,
            $heldBySubject,
            $canEdit,
            $expiresAt,
        ): RevisionHoldData {
            $conn = $this->lookup->connection();
            $table = $this->lookup->table('document_revision_holds');
            $now = Carbon::now()->toImmutable();
            $nowDb = $this->lookup->dbNow();
            $expiresDb = $expiresAt !== null ? Carbon::instance($expiresAt)->utc()->toDateTimeString() : null;
            if ($expiresDb !== null && $expiresDb <= $nowDb) {
                throw InvalidAnchorSelectorException::because('Retention elapsed before the revision was locked.', 'invalid_expires_at');
            }

            $existing = $conn->table($table)
                ->where('revision_id', $revisionId)
                ->where('owner_type', $ownerType)
                ->where('owner_ref', $ownerRef)
                ->whereNull('released_at')
                ->lockForUpdate()
                ->first();

            if ($existing instanceof stdClass && is_string($existing->id ?? null)) {
                $current = $this->toData($existing);
                if (! $canEdit && $current->isActive($now)) {
                    $expiresAt = RevisionRetentionGuard::commenterExpiry(
                        $current->holdReason,
                        $current->heldBySubject,
                        $heldBySubject,
                        $current->expiresAt,
                        $expiresAt,
                    );
                    $expiresDb = $expiresAt !== null ? Carbon::instance($expiresAt)->utc()->toDateTimeString() : null;
                }
                if ($current->holdReason !== $reason) {
                    throw InvalidAnchorSelectorException::because('Use a distinct owner reference for each reason.', 'hold_reason_conflict');
                }
                $conn->table($table)
                    ->where('id', $existing->id)
                    ->update([
                        'hold_reason' => $reason->value,
                        'source_generation' => $sourceGeneration,
                        'source_position' => $sourcePosition,
                        'content_sha256' => $contentSha256,
                        'held_by_subject' => $heldBySubject,
                        'held_at' => $nowDb,
                        'expires_at' => $expiresDb,
                    ]);
                $updated = $conn->table($table)->where('id', $existing->id)->first();
                if ($updated instanceof stdClass) {
                    return $this->toData($updated);
                }
            }

            $id = (string) Str::uuid7();
            $conn->table($table)->insert([
                'id' => $id,
                'tenant_id' => $tenantId,
                'document_id' => $documentId,
                'revision_id' => $revisionId,
                'hold_reason' => $reason->value,
                'owner_type' => $ownerType,
                'owner_ref' => $ownerRef,
                'source_generation' => $sourceGeneration,
                'source_position' => $sourcePosition,
                'content_sha256' => $contentSha256,
                'held_by_subject' => $heldBySubject,
                'held_at' => $nowDb,
                'expires_at' => $expiresDb,
                'released_at' => null,
                'released_by_subject' => null,
            ]);

            $inserted = $conn->table($table)->where('id', $id)->first();
            if ($inserted instanceof stdClass) {
                return $this->toData($inserted);
            }

            return new RevisionHoldData(
                id: $id,
                documentId: Identity::stringify($documentId),
                revisionId: Identity::stringify($revisionId),
                holdReason: $reason,
                ownerType: $ownerType,
                ownerRef: $ownerRef,
                sourceGeneration: $sourceGeneration,
                sourcePosition: $sourcePosition,
                contentSha256: $contentSha256,
                heldBySubject: $heldBySubject,
                heldAt: $now->toDateTimeImmutable(),
                expiresAt: $expiresAt,
            );
        });

        return $hold;
    }

    public function findActive(string $holdId, int|string $documentId): ?RevisionHoldData
    {
        if (! $this->lookup->fitsKey($documentId)) {
            return null;
        }
        $row = $this->lookup->connection()
            ->table($this->lookup->table('document_revision_holds'))
            ->where('id', $holdId)
            ->where('document_id', $documentId)
            ->whereNull('released_at')
            ->where(fn (Builder $q): Builder => $q->whereNull('expires_at')->orWhere('expires_at', '>', $this->lookup->dbNow()))
            ->sharedLock()
            ->first();

        return $row instanceof stdClass ? $this->toData($row) : null;
    }

    public function wasReleased(string $holdId, int|string $documentId): bool
    {
        return $this->lookup->connection()->table($this->lookup->table('document_revision_holds'))
            ->where('id', $holdId)->where('document_id', $documentId)->whereNotNull('released_at')
            ->sharedLock()->value('id') !== null;
    }

    public function release(
        string $holdId,
        int|string $documentId,
        string $releasedBySubject,
        bool $allowApproval = false,
    ): ?RevisionHoldData {
        if (! $this->lookup->fitsKey($documentId)) {
            return null;
        }

        /** @var ?RevisionHoldData $result */
        $result = $this->database->transaction(function () use ($holdId, $documentId, $releasedBySubject, $allowApproval): ?RevisionHoldData {
            $conn = $this->lookup->connection();
            $table = $this->lookup->table('document_revision_holds');
            $row = $conn->table($table)
                ->where('id', $holdId)
                ->where('document_id', $documentId)
                ->whereNull('released_at')
                ->lockForUpdate()
                ->first();

            if (! $row instanceof stdClass) {
                return null;
            }

            if (! $allowApproval && $row->owner_type === 'review.approval') {
                throw InvalidAnchorSelectorException::because('Assignment holds belong to the approval binding.', 'invalid_owner_type');
            }

            $nowDb = $this->lookup->dbNow();
            $conn->table($table)
                ->where('id', $holdId)
                ->update([
                    'released_at' => $nowDb,
                    'released_by_subject' => $releasedBySubject,
                ]);

            $updated = $conn->table($table)->where('id', $holdId)->first();

            return $updated instanceof stdClass ? $this->toData($updated) : null;
        });

        return $result;
    }

    public function hasIndefiniteActiveRetention(int|string $revisionId, int|string $documentId): bool
    {
        if (! $this->lookup->fitsKey($revisionId) || ! $this->lookup->fitsKey($documentId)) {
            return false;
        }
        $conn = $this->lookup->connection();

        $activeHold = $conn->table($this->lookup->table('document_revision_holds'))
            ->where('revision_id', $revisionId)
            ->where('document_id', $documentId)
            ->whereNull('released_at')
            ->whereNull('expires_at')
            ->sharedLock()->value('revision_id') !== null;
        if ($activeHold) {
            return true;
        }

        return $conn->table($this->lookup->table('document_revision_pins'))
            ->where('revision_id', $revisionId)
            ->where('document_id', $documentId)
            ->whereNull('expires_at')
            ->sharedLock()->value('revision_id') !== null;
    }

    /** @return list<RevisionHoldData> */
    public function listForDocument(int|string $documentId, bool $includeReleased = false, bool $includeExpired = false): array
    {
        if (! $this->lookup->fitsKey($documentId)) {
            return [];
        }

        $rows = $this->listing($documentId, $includeReleased, $includeExpired)->orderByDesc('held_at')->get();

        return array_values($rows->map($this->toData(...))->all());
    }

    /** @return Page<RevisionHoldData> */
    public function pageForDocument(int|string $documentId, ListOptions $options, bool $includeReleased, bool $includeExpired): Page
    {
        if (! $this->lookup->fitsKey($documentId)) {
            return new Page([], null);
        }
        $page = $this->lookup->uuidPage($this->listing($documentId, $includeReleased, $includeExpired), $options);

        return new Page(array_map($this->toData(...), $page->items), $page->nextCursor);
    }

    private function listing(int|string $documentId, bool $includeReleased, bool $includeExpired): Builder
    {
        $query = $this->lookup->connection()
            ->table($this->lookup->table('document_revision_holds'))
            ->where('document_id', $documentId);

        if (! $includeReleased) {
            $query->whereNull('released_at');
        }
        if (! $includeExpired) {
            $now = $this->lookup->dbNow();
            $query->where(static fn (Builder $q): Builder => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now));
        }

        return $query;
    }

    private function toData(stdClass $row): RevisionHoldData
    {
        return new RevisionHoldData(
            id: Identity::stringify($row->id ?? ''),
            documentId: Identity::stringify($row->document_id ?? ''),
            revisionId: Identity::stringify($row->revision_id ?? ''),
            holdReason: HoldReason::from(self::str($row->hold_reason ?? null)),
            ownerType: self::str($row->owner_type ?? null),
            ownerRef: self::str($row->owner_ref ?? null),
            sourceGeneration: is_numeric($row->source_generation ?? null) ? (int) $row->source_generation : 0,
            sourcePosition: is_numeric($row->source_position ?? null) ? (int) $row->source_position : 0,
            contentSha256: is_string($row->content_sha256 ?? null) ? $row->content_sha256 : null,
            heldBySubject: self::str($row->held_by_subject ?? null),
            heldAt: $this->toImmutable($row->held_at ?? null) ?? CarbonImmutable::now()->toDateTimeImmutable(),
            expiresAt: $this->toImmutable($row->expires_at ?? null),
            releasedAt: $this->toImmutable($row->released_at ?? null),
            releasedBySubject: is_string($row->released_by_subject ?? null) ? $row->released_by_subject : null,
        );
    }

    private static function str(mixed $value): string
    {
        return is_string($value) ? $value : '';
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
}

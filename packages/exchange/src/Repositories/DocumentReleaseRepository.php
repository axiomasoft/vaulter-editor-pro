<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Repositories;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use JsonException;
use Packman\Attributes\Internal;
use stdClass;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\Drive\Exceptions\Nodes\InvalidCursorException;
use Vaulter\EditorPro\Contracts\ResolvedEmbeddedSource;
use Vaulter\EditorPro\Exchange\Data\DocumentReleaseData;
use Vaulter\EditorPro\Exchange\Data\DocumentReleaseSourceData;
use Vaulter\EditorPro\Exchange\Enums\ExchangeFormat;
use Vaulter\EditorPro\Exchange\Exceptions\ExchangeException;
use Vaulter\Media\Contracts\Cas\BlobPins;
use Vaulter\Support\Identity;

/**
 * Persistence repository for immutable release artifacts (`v_document_releases`)
 * and frozen source dependencies (`v_document_release_sources`) pinned independently in Media.
 */
#[Internal]
final readonly class DocumentReleaseRepository
{
    public const string RELEASE_PIN_OWNER = 'editor_pro.release_artifact';

    public function __construct(
        private VaulterDatabase $database,
        private ExchangeLookup $lookup,
        private BlobPins $pins,
    ) {}

    /**
     * @param  list<ResolvedEmbeddedSource>  $sources
     */
    public function create(
        int|string $tenantId,
        int|string $documentId,
        int|string $revisionId,
        ?string $holdId,
        ?string $approvalId,
        ?string $title,
        ExchangeFormat|string $format,
        string $profileId,
        int|string $artifactBlobId,
        string $artifactSha256,
        int $artifactBytes,
        int $sourceGeneration,
        int $sourcePosition,
        string $sourceManifestSha256,
        string $createdBySubject,
        ?DateTimeImmutable $expiresAt,
        array $sources,
        ?string $recipientSubject = null,
        ?string $converterVersion = null,
        ?string $templateVersion = null,
        ?string $docxSha256 = null,
    ): DocumentReleaseData {
        /** @var DocumentReleaseData $created */
        $created = $this->database->transaction(function () use (
            $tenantId,
            $documentId,
            $revisionId,
            $holdId,
            $approvalId,
            $title,
            $format,
            $profileId,
            $artifactBlobId,
            $artifactSha256,
            $artifactBytes,
            $sourceGeneration,
            $sourcePosition,
            $sourceManifestSha256,
            $createdBySubject,
            $expiresAt,
            $sources,
            $recipientSubject,
            $converterVersion,
            $templateVersion,
            $docxSha256,
        ): DocumentReleaseData {
            $conn = $this->lookup->connection();
            $releasesTable = $this->lookup->table('document_releases');
            $sourcesTable = $this->lookup->table('document_release_sources');

            $id = (string) Str::uuid7();
            $nowDb = $this->lookup->dbNow($conn);
            if ($expiresAt !== null && $expiresAt->getTimestamp() <= (new DateTimeImmutable($nowDb))->getTimestamp()) {
                throw ExchangeException::invalidCommand('Release expired during conversion.', 'invalid_expires_at');
            }
            $expiresDb = $expiresAt !== null
                ? Carbon::instance($expiresAt)->utc()->format('Y-m-d H:i:s.000000P')
                : null;

            $conn->table($releasesTable)->insert([
                'id' => $id,
                'tenant_id' => $tenantId,
                'document_id' => $documentId,
                'revision_id' => $revisionId,
                'hold_id' => $holdId,
                'approval_id' => $approvalId,
                'title' => $title,
                'format' => $format instanceof ExchangeFormat ? $format->value : strtolower(trim($format)),
                'profile_id' => $profileId,
                'artifact_blob_id' => $artifactBlobId,
                'artifact_sha256' => $artifactSha256,
                'artifact_bytes' => $artifactBytes,
                'source_generation' => $sourceGeneration,
                'source_position' => $sourcePosition,
                'source_manifest_sha256' => $sourceManifestSha256,
                'created_by_subject' => $createdBySubject,
                'recipient_subject' => $recipientSubject,
                'converter_version' => $converterVersion,
                'template_version' => $templateVersion,
                'docx_sha256' => $docxSha256,
                'created_at' => $nowDb,
                'expires_at' => $expiresDb,
                'revoked_at' => null,
                'revoked_by_subject' => null,
                'revoke_reason' => null,
            ]);

            foreach ($sources as $source) {
                $conn->table($sourcesTable)->insert([
                    'id' => (string) Str::uuid7(),
                    'release_id' => $id,
                    'tenant_id' => $tenantId,
                    'source_kind' => $source->sourceKind,
                    'source_node_id' => $source->sourceNodeId,
                    'source_revision_id' => $source->sourceRevisionId,
                    'source_selector_json' => json_encode((object) $source->sourceSelector, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                    'display_text' => substr($source->displayText, 0, 1000),
                    'resolved_payload_json' => json_encode((object) $source->resolvedPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                    'value_sha256' => $source->valueSha256,
                    'created_at' => $nowDb,
                ]);
            }

            // Pin AFTER owner row creation per BlobPins lock ordering (owner -> blob).
            $this->pins->pin($artifactBlobId, self::RELEASE_PIN_OWNER, $id);

            $row = $conn->table($releasesTable)->where('id', $id)->first();
            if (! $row instanceof stdClass) {
                throw ExchangeException::releaseNotFound($id);
            }

            return $this->hydrate($row);
        });

        return $created;
    }

    public function findForDocument(int|string $documentId, string $releaseId): ?DocumentReleaseData
    {
        if (! $this->lookup->fitsKey($documentId) || ! $this->lookup->isUuid($releaseId)) {
            return null;
        }

        $row = $this->lookup->connection()
            ->table($this->lookup->table('document_releases'))
            ->useWritePdo()
            ->where('id', $releaseId)
            ->where('document_id', $documentId)
            ->first();

        return $row instanceof stdClass ? $this->hydrate($row) : null;
    }

    /** @return list<DocumentReleaseData> */
    public function listForDocument(int|string $documentId, bool $includeRevoked = true, bool $includeExpired = true): array
    {
        return $this->fetchReleases($documentId, $includeRevoked, $includeExpired, null);
    }

    /** @return list<DocumentReleaseData> Up to perPage + 1 candidates before recipient and source checks. */
    public function pageCandidates(int|string $documentId, ListOptions $options, bool $includeRevoked, bool $includeExpired): array
    {
        return $this->fetchReleases($documentId, $includeRevoked, $includeExpired, $options);
    }

    /** @return list<DocumentReleaseData> */
    private function fetchReleases(int|string $documentId, bool $includeRevoked, bool $includeExpired, ?ListOptions $options): array
    {
        if (! $this->lookup->fitsKey($documentId)) {
            return [];
        }

        $conn = $this->lookup->connection();
        $query = $conn->table($this->lookup->table('document_releases'))
            ->where('document_id', $documentId);

        if (! $includeRevoked) {
            $query->whereNull('revoked_at');
        }
        if (! $includeExpired) {
            $now = $this->lookup->dbNow($conn);
            $query->where(static fn (Builder $q): Builder => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now));
        }

        if ($options === null) {
            $query->orderByDesc('created_at');
        } else {
            if ($options->cursor !== null) {
                if (! $this->lookup->isUuid($options->cursor)) {
                    throw InvalidCursorException::invalid();
                }
                $query->where('id', '>', strtolower($options->cursor));
            }
            $query->orderBy('id')->limit($options->perPage + 1);
        }

        $rows = $query->get();
        if ($rows->isEmpty()) {
            return [];
        }

        $releaseIds = [];
        foreach ($rows as $row) {
            $releaseIds[] = Identity::stringify($row->id ?? '');
        }

        $sourcesByRelease = $this->loadSourcesByReleaseIds($releaseIds);

        return array_values($rows->map(
            fn (stdClass $row): DocumentReleaseData => $this->hydrate(
                $row,
                $sourcesByRelease[Identity::stringify($row->id ?? '')] ?? [],
            ),
        )->all());
    }

    public function revoke(
        int|string $documentId,
        string $releaseId,
        string $revokedBySubject,
        ?string $reason = null,
    ): DocumentReleaseData {
        if (! $this->lookup->fitsKey($documentId) || ! $this->lookup->isUuid($releaseId)) {
            throw ExchangeException::releaseNotFound($releaseId);
        }

        /** @var DocumentReleaseData $result */
        $result = $this->database->transaction(function () use ($documentId, $releaseId, $revokedBySubject, $reason): DocumentReleaseData {
            $conn = $this->lookup->connection();
            $table = $this->lookup->table('document_releases');
            $row = $conn->table($table)
                ->where('id', $releaseId)
                ->where('document_id', $documentId)
                ->lockForUpdate()
                ->first();

            if (! $row instanceof stdClass) {
                throw ExchangeException::releaseNotFound($releaseId);
            }

            if ($row->revoked_at !== null) {
                return $this->hydrate($row);
            }

            $nowDb = $this->lookup->dbNow($conn);
            $conn->table($table)
                ->where('id', $releaseId)
                ->update([
                    'revoked_at' => $nowDb,
                    'revoked_by_subject' => $revokedBySubject,
                    'revoke_reason' => $reason !== null && $reason !== '' ? mb_substr($reason, 0, 255, 'UTF-8') : null,
                ]);

            $fresh = $conn->table($table)->where('id', $releaseId)->first();
            if (! $fresh instanceof stdClass) {
                throw ExchangeException::releaseNotFound($releaseId);
            }

            return $this->hydrate($fresh);
        });

        return $result;
    }

    public function purgeExpired(int $limit = 100): int
    {
        /** @var int $count */
        $count = $this->database->transaction(function () use ($limit): int {
            $conn = $this->lookup->connection();
            $table = $this->lookup->table('document_releases');
            $nowDb = $this->lookup->dbNow($conn);

            $rows = $conn->table($table)
                ->whereNotNull('expires_at')
                ->where('expires_at', '<=', $nowDb)
                ->orderBy('expires_at')
                ->limit(max(1, $limit))
                ->get(['id', 'artifact_blob_id']);

            if ($rows->isEmpty()) {
                return 0;
            }

            $ids = [];
            $unpins = [];
            foreach ($rows as $row) {
                $id = Identity::stringify($row->id ?? '');
                $blobId = Identity::stringify($row->artifact_blob_id ?? '');
                if ($id !== '') {
                    $ids[] = $id;
                    if ($blobId !== '') {
                        $unpins[] = [$blobId, $id];
                    }
                }
            }

            if ($ids === []) {
                return 0;
            }

            $deleted = $conn->table($table)->whereIn('id', $ids)->delete();
            foreach ($unpins as [$blobId, $releaseId]) {
                $this->pins->unpin($blobId, self::RELEASE_PIN_OWNER, $releaseId);
            }

            return $deleted;
        });

        return $count;
    }

    public function releasePinsForDeletedReleases(Connection $conn): void
    {
        $references = $this->lookup->table('blob_references');
        $releases = $this->lookup->table('document_releases');

        $this->pins->releaseOwner(self::RELEASE_PIN_OWNER, static fn (): iterable => $conn
            ->table($references, 'release_pin')
            ->where('release_pin.owner_type', self::RELEASE_PIN_OWNER)
            ->whereNotExists(static function (Builder $query) use ($releases, $conn): void {
                $query->from($releases, 'doc_release')
                    ->whereRaw(match ($conn->getDriverName()) {
                        'pgsql' => 'id = CAST(reference_key AS uuid)',
                        'mysql', 'mariadb' => 'id = CAST(reference_key AS CHAR(36))',
                        default => 'id = reference_key',
                    });
            })
            ->distinct()
            ->select('release_pin.reference_key')
            ->lazyById(column: 'release_pin.reference_key', alias: 'reference_key')
            ->map(static fn (stdClass $row): string => Identity::stringify($row->reference_key ?? '')));
    }

    /**
     * @param  list<string>  $releaseIds
     * @return array<string, list<DocumentReleaseSourceData>>
     */
    private function loadSourcesByReleaseIds(array $releaseIds): array
    {
        $validIds = array_values(array_unique(array_filter(
            $releaseIds,
            $this->lookup->isUuid(...),
        )));
        if ($validIds === []) {
            return [];
        }

        $grouped = [];
        $conn = $this->lookup->connection();
        $sourcesTable = $this->lookup->table('document_release_sources');

        foreach (array_chunk($validIds, 500) as $chunk) {
            $rows = $conn->table($sourcesTable)
                ->whereIn('release_id', $chunk)
                ->orderBy('source_kind')
                ->get();

            foreach ($rows as $src) {
                $releaseId = Identity::stringify($src->release_id ?? '');
                $grouped[$releaseId][] = $this->hydrateSource($src, $releaseId);
            }
        }

        return $grouped;
    }

    private function hydrateSource(stdClass $src, string $releaseId): DocumentReleaseSourceData
    {
        return new DocumentReleaseSourceData(
            id: Identity::stringify($src->id ?? ''),
            releaseId: $releaseId,
            sourceKind: self::str($src->source_kind ?? null),
            sourceNodeId: self::str($src->source_node_id ?? null),
            sourceRevisionId: is_string($src->source_revision_id ?? null) ? $src->source_revision_id : null,
            sourceSelector: $this->decodeJsonObject($src->source_selector_json ?? null),
            displayText: self::str($src->display_text ?? null),
            resolvedPayload: $this->decodeJsonObject($src->resolved_payload_json ?? null),
            valueSha256: self::str($src->value_sha256 ?? null),
            createdAt: $this->toImmutable($src->created_at ?? null) ?? CarbonImmutable::now()->toDateTimeImmutable(),
        );
    }

    /**
     * @param  list<DocumentReleaseSourceData>|null  $preloadedSources
     */
    private function hydrate(stdClass $row, ?array $preloadedSources = null): DocumentReleaseData
    {
        $releaseId = Identity::stringify($row->id ?? '');
        $sources = $preloadedSources ?? array_values($this->lookup->connection()
            ->table($this->lookup->table('document_release_sources'))
            ->where('release_id', $releaseId)
            ->orderBy('source_kind')
            ->get()
            ->map(fn (stdClass $src): DocumentReleaseSourceData => $this->hydrateSource($src, $releaseId))
            ->all());

        $now = CarbonImmutable::now()->toDateTimeImmutable();

        return new DocumentReleaseData(
            id: $releaseId,
            documentId: Identity::stringify($row->document_id ?? ''),
            revisionId: Identity::stringify($row->revision_id ?? ''),
            holdId: is_string($row->hold_id ?? null) ? $row->hold_id : null,
            approvalId: is_string($row->approval_id ?? null) ? $row->approval_id : null,
            title: is_string($row->title ?? null) ? $row->title : null,
            format: ExchangeFormat::tryFrom($rawFormat = self::str($row->format ?? null, ExchangeFormat::Docx->value)) ?? $rawFormat,
            profileId: self::str($row->profile_id ?? null),
            artifactBlobId: Identity::stringify($row->artifact_blob_id ?? ''),
            artifactSha256: self::str($row->artifact_sha256 ?? null),
            artifactBytes: is_numeric($row->artifact_bytes ?? null) ? (int) $row->artifact_bytes : 0,
            sourceGeneration: is_numeric($row->source_generation ?? null) ? (int) $row->source_generation : 0,
            sourcePosition: is_numeric($row->source_position ?? null) ? (int) $row->source_position : 0,
            sourceManifestSha256: self::str($row->source_manifest_sha256 ?? null),
            createdBySubject: self::str($row->created_by_subject ?? null),
            createdAt: $this->toImmutable($row->created_at ?? null) ?? $now,
            expiresAt: $this->toImmutable($row->expires_at ?? null),
            revokedAt: $this->toImmutable($row->revoked_at ?? null),
            revokedBySubject: is_string($row->revoked_by_subject ?? null) ? $row->revoked_by_subject : null,
            revokeReason: is_string($row->revoke_reason ?? null) ? $row->revoke_reason : null,
            sources: $sources,
            recipientSubject: is_string($row->recipient_subject ?? null) ? $row->recipient_subject : null,
            converterVersion: is_string($row->converter_version ?? null) ? $row->converter_version : null,
            templateVersion: is_string($row->template_version ?? null) ? $row->template_version : null,
            docxSha256: is_string($row->docx_sha256 ?? null) ? $row->docx_sha256 : null,
        );
    }

    /** @return array<string, mixed> */
    private function decodeJsonObject(mixed $raw): array
    {
        if (is_array($raw)) {
            $out = [];
            foreach ($raw as $k => $v) {
                $out[(string) $k] = $v;
            }

            return $out;
        }
        if (is_string($raw) && $raw !== '') {
            try {
                $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
                if (is_array($decoded)) {
                    $out = [];
                    foreach ($decoded as $k => $v) {
                        $out[(string) $k] = $v;
                    }

                    return $out;
                }
            } catch (JsonException) {
                return [];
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
            return CarbonImmutable::parse($value)->toDateTimeImmutable();
        }

        return null;
    }

    private static function str(mixed $value, string $fallback = ''): string
    {
        return is_string($value) ? $value : $fallback;
    }
}

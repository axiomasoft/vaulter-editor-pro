<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Repositories;

use Illuminate\Support\Str;
use JsonException;
use Override;
use Packman\Attributes\Internal;
use stdClass;
use Vaulter\EditorPro\Exchange\Exceptions\ExchangeException;
use Vaulter\EditorPro\Exchange\Runtime\CanonicalJson;
use Vaulter\EditorPro\Review\Contracts\ApprovedLayoutStore;
use Vaulter\Support\Identity;

/**
 * Immutable persistence for approved layout snapshots (`v_approved_layout_snapshots`).
 *
 * Strips comments, deleted text, internal CRM links, author metadata, and private DO04 maps
 * before computing `layout_digest` and persisting.
 */
#[Internal]
final readonly class ApprovedLayoutRepository implements ApprovedLayoutStore
{
    /** @var list<string> */
    private const array STRIPPED_KEYS = [
        'comments',
        'commentThreads',
        'discussions',
        'deletedText',
        'deleted',
        'internalLinks',
        'crmLinks',
        'author',
        'authors',
        'authorMetadata',
        'privateMap',
        'do04PrivateMap',
    ];

    public function __construct(
        private ExchangeLookup $lookup,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $sourceDigests
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    #[Override]
    public function capture(
        int|string $tenantId,
        int|string $documentId,
        int|string $revisionId,
        string $approvalId,
        ?string $holdId,
        int $generation,
        int $position,
        string $contentHash,
        int $schemaVersion,
        string $projection,
        string $profileId,
        ?string $templateVersion,
        array $sourceDigests,
        array $snapshot,
        bool $requiredLayout,
        string $createdBySubject,
    ): array {
        $sanitized = self::sanitizeSnapshot($snapshot);
        $layoutDigest = CanonicalJson::sha256Hex([
            'revision_id' => Identity::stringify($revisionId),
            'generation' => $generation,
            'position' => $position,
            'content_hash' => $contentHash,
            'schema_version' => $schemaVersion,
            'projection' => $projection,
            'profile_id' => $profileId,
            'template_version' => $templateVersion,
            'source_digests' => $sourceDigests,
            'snapshot' => $sanitized,
        ]);

        $existing = $this->find($tenantId, $documentId, $revisionId, $approvalId);
        if ($existing !== null) {
            if (! hash_equals((string) ($existing['layout_digest'] ?? ''), $layoutDigest)) {
                throw ExchangeException::invalidCommand(
                    'Approved layout snapshot already exists with a different digest.',
                    'approved_layout_conflict',
                );
            }

            return $existing;
        }

        $conn = $this->lookup->connection();
        $table = $this->lookup->table('approved_layout_snapshots');
        $id = (string) Str::uuid7();
        $nowDb = $this->lookup->dbNow($conn);

        $conn->table($table)->insert([
            'id' => $id,
            'tenant_id' => $tenantId,
            'document_id' => $documentId,
            'revision_id' => $revisionId,
            'approval_id' => $approvalId,
            'hold_id' => $holdId,
            'generation' => $generation,
            'position' => $position,
            'content_hash' => $contentHash,
            'schema_version' => $schemaVersion,
            'projection' => $projection,
            'layout_digest' => $layoutDigest,
            'template_version' => $templateVersion,
            'profile_id' => $profileId,
            'source_digests_json' => json_encode(array_values($sourceDigests), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'snapshot_json' => json_encode((object) $sanitized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'required_layout' => $requiredLayout,
            'created_by_subject' => substr($createdBySubject, 0, 255),
            'created_at' => $nowDb,
        ]);

        return $this->find($tenantId, $documentId, $revisionId, $approvalId)
            ?? throw ExchangeException::sourceUnavailable('approved_layout_missing');
    }

    /**
     * @return array<string, mixed>|null
     */
    #[Override]
    public function find(
        int|string $tenantId,
        int|string $documentId,
        int|string $revisionId,
        string $approvalId,
    ): ?array {
        if (! $this->lookup->fitsKey($documentId) || ! $this->lookup->fitsKey($revisionId) || ! $this->lookup->isUuid($approvalId)) {
            return null;
        }

        $row = $this->lookup->connection()
            ->table($this->lookup->table('approved_layout_snapshots'))
            ->where('tenant_id', $tenantId)
            ->where('document_id', $documentId)
            ->where('revision_id', $revisionId)
            ->where('approval_id', $approvalId)
            ->first();

        return $row instanceof stdClass ? $this->hydrate($row) : null;
    }

    /** @return list<string> */
    public function protectedRevisionIds(string $documentId): array
    {
        if (! $this->lookup->fitsKey($documentId)) {
            return [];
        }

        $ids = $this->lookup->connection()
            ->table($this->lookup->table('approved_layout_snapshots'))
            ->where('document_id', $documentId)
            ->pluck('revision_id')
            ->all();

        return array_values(array_unique(array_map(Identity::stringify(...), $ids)));
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    public static function sanitizeSnapshot(array $snapshot): array
    {
        $clean = [];
        foreach ($snapshot as $key => $value) {
            $name = (string) $key;
            if (in_array($name, self::STRIPPED_KEYS, true)) {
                continue;
            }
            if (is_array($value)) {
                $clean[$name] = array_is_list($value)
                    ? array_values(array_map(
                        static fn (mixed $item): mixed => is_array($item) ? self::sanitizeSnapshot($item) : $item,
                        $value,
                    ))
                    : self::sanitizeSnapshot($value);
            } else {
                $clean[$name] = $value;
            }
        }

        return $clean;
    }

    /** @return array<string, mixed> */
    private function hydrate(stdClass $row): array
    {
        return [
            'id' => Identity::stringify($row->id ?? ''),
            'tenant_id' => Identity::stringify($row->tenant_id ?? ''),
            'document_id' => Identity::stringify($row->document_id ?? ''),
            'revision_id' => Identity::stringify($row->revision_id ?? ''),
            'approval_id' => is_string($row->approval_id ?? null) ? $row->approval_id : '',
            'hold_id' => is_string($row->hold_id ?? null) ? $row->hold_id : null,
            'generation' => is_numeric($row->generation ?? null) ? (int) $row->generation : 0,
            'position' => is_numeric($row->position ?? null) ? (int) $row->position : 0,
            'content_hash' => is_string($row->content_hash ?? null) ? $row->content_hash : '',
            'schema_version' => is_numeric($row->schema_version ?? null) ? (int) $row->schema_version : 0,
            'projection' => is_string($row->projection ?? null) ? $row->projection : 'original',
            'layout_digest' => is_string($row->layout_digest ?? null) ? $row->layout_digest : '',
            'template_version' => is_string($row->template_version ?? null) ? $row->template_version : null,
            'profile_id' => is_string($row->profile_id ?? null) ? $row->profile_id : '',
            'source_digests' => self::decodeJson($row->source_digests_json ?? null),
            'snapshot' => self::decodeJson($row->snapshot_json ?? null),
            'required_layout' => (bool) ($row->required_layout ?? false),
            'created_by_subject' => is_string($row->created_by_subject ?? null) ? $row->created_by_subject : '',
        ];
    }

    /** @return array<mixed> */
    private static function decodeJson(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (is_string($raw) && $raw !== '') {
            try {
                $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

                return is_array($decoded) ? $decoded : [];
            } catch (JsonException) {
                return [];
            }
        }

        return [];
    }
}

<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Schema;

use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use RuntimeException;
use stdClass;
use Vaulter\Contracts\IdStrategy;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Schema\HostKeyColumns;
use Vaulter\Schema\ModuleSchema;
use Vaulter\Schema\SchemaHelpers;
use Vaulter\Schema\ValueObjects\KeyColumnExpectation;

/**
 * Schema for durable DOCX jobs, artifact references and document sections.
 */
#[Internal]
final readonly class ExchangeSchema implements ModuleSchema
{
    private const string MAX_JS_INT = '9007199254740991';

    public function __construct(
        private SchemaHelpers $helpers,
        private VaulterDatabase $database,
    ) {}

    /** @return list<string> */
    public function entities(): array
    {
        return ['document_exchange_jobs', 'document_sections', 'document_releases', 'document_release_sources', 'approved_layout_snapshots'];
    }

    /** @return list<KeyColumnExpectation> */
    public function keyColumns(): array
    {
        return [
            new KeyColumnExpectation('document_exchange_jobs', 'tenant_id', 'HK'),
            new KeyColumnExpectation('document_exchange_jobs', 'document_id', 'REF'),
            new KeyColumnExpectation('document_exchange_jobs', 'source_blob_id', 'REF'),
            new KeyColumnExpectation('document_exchange_jobs', 'source_revision_id', 'REF'),
            new KeyColumnExpectation('document_exchange_jobs', 'output_blob_id', 'REF'),
            new KeyColumnExpectation('document_sections', 'tenant_id', 'HK'),
            new KeyColumnExpectation('document_sections', 'document_id', 'REF'),
            new KeyColumnExpectation('document_releases', 'tenant_id', 'HK'),
            new KeyColumnExpectation('document_releases', 'document_id', 'REF'),
            new KeyColumnExpectation('document_releases', 'revision_id', 'REF'),
            new KeyColumnExpectation('document_releases', 'artifact_blob_id', 'REF'),
            new KeyColumnExpectation('document_release_sources', 'tenant_id', 'HK'),
            new KeyColumnExpectation('approved_layout_snapshots', 'tenant_id', 'HK'),
            new KeyColumnExpectation('approved_layout_snapshots', 'document_id', 'REF'),
            new KeyColumnExpectation('approved_layout_snapshots', 'revision_id', 'REF'),
        ];
    }

    public function create(string $entity): void
    {
        if (! in_array($entity, $this->entities(), true)) {
            throw new InvalidArgumentException(sprintf('Unknown exchange entity [%s].', $entity));
        }

        $schema = $this->helpers->schemaConnection();
        $name = $this->helpers->table($entity);
        if ($entity === 'document_exchange_jobs' && $this->driver() === 'mysql' && $schema->hasTable($name)) {
            // MySQL commits CREATE TABLE before it validates each index and foreign key.
            $this->upgradeMysqlJobKeys();

            return;
        }

        $ids = $this->helpers->ids();

        $this->helpers->schemaConnection()->create(
            $this->helpers->table($entity),
            function (Blueprint $table) use ($ids, $entity): void {
                match ($entity) {
                    'document_exchange_jobs' => $this->defineExchangeJobs($table, $ids),
                    'document_sections' => $this->defineDocumentSections($table, $ids),
                    'document_releases' => $this->defineDocumentReleases($table, $ids),
                    'document_release_sources' => $this->defineDocumentReleaseSources($table),
                    'approved_layout_snapshots' => $this->defineApprovedLayoutSnapshots($table, $ids),
                    default => throw new InvalidArgumentException(sprintf('Unknown exchange entity [%s].', $entity)),
                };
            },
        );

        $this->afterCreate($entity);
    }

    public function drop(string $entity): void
    {
        $this->helpers->schemaConnection()->dropIfExists($this->helpers->table($entity));
    }

    private function defineExchangeJobs(Blueprint $table, IdStrategy $ids): void
    {
        $driver = $this->driver();

        $table->uuid('id')->primary();
        HostKeyColumns::add(table: $table, column: 'tenant_id', nullable: false, index: false);

        if ($driver === 'sqlite') {
            $table->rawColumn(
                'project_scope',
                'VARCHAR(255) NOT NULL CHECK(length(CAST(project_scope AS BLOB)) BETWEEN 1 AND 255)',
            );
            $table->rawColumn(
                'effective_subject',
                'VARCHAR(255) NOT NULL CHECK(length(CAST(effective_subject AS BLOB)) BETWEEN 1 AND 255)',
            );
        } elseif ($driver === 'mysql') {
            $table->binary('project_scope', 255);
            $table->binary('effective_subject', 255);
        } else {
            $scopeCol = $table->string('project_scope', 255);
            $subjectCol = $table->string('effective_subject', 255);
            if ($driver === 'pgsql') {
                $scopeCol->collation('C');
                $subjectCol->collation('C');
            }
        }

        $ids->reference(table: $table, column: 'document_id');
        Arr::last($table->getColumns())?->index(false);

        if ($driver === 'sqlite') {
            $table->rawColumn(
                'request_key',
                'VARCHAR(255) NOT NULL CHECK(length(CAST(request_key AS BLOB)) BETWEEN 1 AND 255)',
            );
            $table->rawColumn(
                'request_fingerprint',
                'BLOB NOT NULL CHECK(length(CAST(request_fingerprint AS BLOB)) = 32)',
            );
            $table->rawColumn(
                'kind',
                "VARCHAR(16) NOT NULL CHECK(kind IN ('import', 'export'))",
            );
            $table->rawColumn(
                'format',
                "VARCHAR(16) NOT NULL CHECK(format IN ('docx', 'pdf'))",
            );
            $table->rawColumn(
                'profile_id',
                "VARCHAR(64) NOT NULL CHECK(profile_id <> '')",
            );
        } else {
            if ($driver === 'mysql') {
                $table->binary('request_key', 255);
            } else {
                $table->string('request_key', 255)->collation('C');
            }
            $table->binary('request_fingerprint');
            $table->string('kind', 16);
            $table->string('format', 16);
            $table->string('profile_id', 64);
        }

        $ids->reference(table: $table, column: 'source_blob_id', nullable: true);
        Arr::last($table->getColumns())?->index(false);

        $ids->reference(table: $table, column: 'source_revision_id', nullable: true);
        Arr::last($table->getColumns())?->index(false);

        if ($driver === 'sqlite') {
            $table->rawColumn(
                'source_generation',
                'BIGINT CHECK(source_generation IS NULL OR (typeof(source_generation) = \'integer\' AND source_generation BETWEEN 0 AND '.self::MAX_JS_INT.'))',
            )->nullable();
            $table->rawColumn(
                'source_position',
                'BIGINT CHECK(source_position IS NULL OR (typeof(source_position) = \'integer\' AND source_position BETWEEN 0 AND '.self::MAX_JS_INT.'))',
            )->nullable();
        } else {
            $table->bigInteger('source_generation')->nullable();
            $table->bigInteger('source_position')->nullable();
        }

        $ids->reference(table: $table, column: 'output_blob_id', nullable: true);
        Arr::last($table->getColumns())?->index(false);

        if ($driver === 'sqlite') {
            $table->rawColumn(
                'apply_command_id',
                'VARCHAR(255) CHECK(apply_command_id IS NULL OR length(CAST(apply_command_id AS BLOB)) BETWEEN 1 AND 255)',
            )->nullable();
        } else {
            $applyCmdCol = $table->string('apply_command_id', 255)->nullable();
            if ($driver === 'pgsql') {
                $applyCmdCol->collation('C');
            }
        }

        $table->uuid('apply_receipt_id')->nullable();

        if ($driver === 'sqlite') {
            $table->rawColumn(
                'state',
                "VARCHAR(20) NOT NULL DEFAULT 'queued' CHECK(state IN ('queued', 'running', 'preview_ready', 'completed', 'applied', 'failed'))",
            );
        } else {
            $table->string('state', 20)->default('queued');
        }

        $table->jsonb('diagnostics_report')->nullable();
        $table->string('error_code', 64)->nullable();
        $table->unsignedSmallInteger('attempts')->default(0);
        $table->jsonb('actor_ref')->nullable();
        $table->unsignedBigInteger('journal_checks')->default(0);
        $table->uuid('lease_token')->nullable();
        $table->timestampTz('lease_until')->nullable();
        $table->timestampTz('created_at')->useCurrent();
        $table->timestampTz('updated_at')->useCurrent();
        $table->timestampTz('finished_at')->nullable();

        $this->defineJobKeys($table, $driver);
    }

    public function addJobAttempts(): void
    {
        $schema = $this->helpers->schemaConnection();
        $name = $this->helpers->table('document_exchange_jobs');
        if (! $schema->hasColumn($name, 'attempts')) {
            $schema->table($name, static fn (Blueprint $table) => $table->unsignedSmallInteger('attempts')->default(0));
        }
    }

    public function addJournalRecoveryMetadata(): void
    {
        $schema = $this->helpers->schemaConnection();
        $name = $this->helpers->table('document_exchange_jobs');
        if (! $schema->hasColumn($name, 'actor_ref')) {
            $schema->table($name, static fn (Blueprint $table) => $table->jsonb('actor_ref')->nullable());
        }
        if (! $schema->hasColumn($name, 'journal_checks')) {
            $schema->table($name, static fn (Blueprint $table) => $table->unsignedBigInteger('journal_checks')->default(0));
        }
        if (! $schema->hasIndex($name, $name.'_journal')) {
            $schema->table($name, static fn (Blueprint $table) => $table->index(['state', 'kind', 'journal_checks', 'id'], $name.'_journal'));
        }
    }

    public function nullifyDeletedJobRevisions(): void
    {
        $schema = $this->helpers->schemaConnection();
        $name = $this->helpers->table('document_exchange_jobs');
        $key = Arr::first($schema->getForeignKeys($name), static fn (array $key): bool => $key['columns'] === ['source_revision_id']);
        if ($key !== null && $key['on_delete'] === 'set null') {
            return;
        }

        if ($this->driver() === 'sqlite') {
            // Recreate from the schema so SQLite retains the column CHECKs and named indexes.
            $conn = $this->helpers->dbConnection();
            $this->database->transaction(function () use ($conn, $schema, $name): void {
                $grammar = $conn->getQueryGrammar();
                $jobs = $grammar->wrapTable($name);
                $backup = $grammar->wrapTable($name.'_backup');
                $columns = $grammar->columnize($schema->getColumnListing($name));
                $conn->statement("CREATE TEMP TABLE {$backup} AS SELECT {$columns} FROM {$jobs}");
                $schema->drop($name);
                $schema->create($name, function (Blueprint $table): void {
                    $this->defineExchangeJobs($table, $this->helpers->ids());
                    // Migration 000804 adds these columns after the base table is created.
                    $table->unsignedInteger('reserved_suggestions')->default(0);
                    $table->uuid('reservation_command_id')->nullable();
                });
                $conn->statement("INSERT INTO {$jobs} ({$columns}) SELECT {$columns} FROM {$backup}");
                $conn->statement("DROP TABLE {$backup}");
            });

            return;
        }

        $schema->table($name, function (Blueprint $table) use ($name, $key): void {
            if ($key !== null) {
                $table->dropForeign($key['name'] ?? $name.'_source_rev_fk');
            }
            $table->foreign('source_revision_id', $name.'_source_rev_fk')
                ->references('id')->on($this->helpers->table('document_revisions'))->nullOnDelete();
        });
    }

    /** Resume interrupted MySQL DDL or upgrade existing case-insensitive identity columns without removing job data. */
    public function upgradeMysqlJobKeys(): void
    {
        if ($this->driver() !== 'mysql') {
            return;
        }
        $schema = $this->helpers->schemaConnection();
        $name = $this->helpers->table('document_exchange_jobs');
        $columns = array_filter(['project_scope', 'effective_subject', 'request_key'],
            static fn (string $column): bool => $schema->getColumnType($name, $column) !== 'varbinary');
        if ($columns !== []) {
            $db = $this->helpers->dbConnection();
            if ($db->table($name)->whereRaw('OCTET_LENGTH(project_scope) > 255 OR OCTET_LENGTH(effective_subject) > 255 OR OCTET_LENGTH(request_key) > 255')->exists()) {
                throw new RuntimeException('Exchange identity values over 255 bytes require correction before upgrading the MySQL job keys.');
            }
            $schema->table($name, static function (Blueprint $table) use ($columns): void {
                foreach ($columns as $column) {
                    $table->binary($column, 255)->change();
                }
            });
        }
        $indexes = array_column($schema->getIndexes($name), 'name');
        $foreignKeys = array_column($schema->getForeignKeys($name), 'name');
        $schema->table($name, fn (Blueprint $table) => $this->defineJobKeys($table, 'mysql', $indexes, $foreignKeys));
    }

    /**
     * @param  list<string>  $existingIndexes
     * @param  list<string|null>  $existingForeignKeys
     */
    private function defineJobKeys(Blueprint $table, string $driver, array $existingIndexes = [], array $existingForeignKeys = []): void
    {
        $name = $table->getTable();
        if (! in_array($name.'_uniq', $existingIndexes, true)) {
            $table->unique(['tenant_id', 'project_scope', 'effective_subject', 'document_id', 'request_key'], $name.'_uniq');
        }
        $indexes = [
            'source_blob_fk_idx' => ['source_blob_id'],
            'source_rev_fk_idx' => ['source_revision_id'],
            'output_blob_fk_idx' => ['output_blob_id'],
        ];
        if ($driver !== 'pgsql') {
            $indexes['doc'] = ['document_id', 'created_at'];
            $indexes['queue'] = ['state', 'lease_until', 'created_at'];
        }
        foreach ($indexes as $suffix => $keys) {
            $index = $name.'_'.$suffix;
            if (! in_array($index, $existingIndexes, true)) {
                $table->index($keys, $index);
            }
        }
        foreach ([
            'document_fk' => ['document_id', 'documents', 'cascade'],
            'source_blob_fk' => ['source_blob_id', 'blobs', 'restrict'],
            'source_rev_fk' => ['source_revision_id', 'document_revisions', 'set null'],
            'output_blob_fk' => ['output_blob_id', 'blobs', 'restrict'],
        ] as $suffix => [$column, $target, $delete]) {
            $constraint = $name.'_'.$suffix;
            if (! in_array($constraint, $existingForeignKeys, true)) {
                $table->foreign($column, $constraint)->references('id')->on($this->helpers->table($target))->onDelete($delete);
            }
        }
    }

    private function defineDocumentSections(Blueprint $table, IdStrategy $ids): void
    {
        $name = $table->getTable();
        $driver = $this->driver();

        $table->uuid('id')->primary();
        HostKeyColumns::add(table: $table, column: 'tenant_id', nullable: false, index: false);
        $ids->reference(table: $table, column: 'document_id');
        $this->withoutLeadingDocumentIndex($table);

        if ($driver === 'sqlite') {
            $table->rawColumn(
                'generation',
                'BIGINT NOT NULL CHECK(typeof(generation) = \'integer\' AND generation BETWEEN 0 AND '.self::MAX_JS_INT.')',
            );
            $table->rawColumn(
                'source_position',
                'BIGINT NOT NULL CHECK(typeof(source_position) = \'integer\' AND source_position BETWEEN 0 AND '.self::MAX_JS_INT.')',
            );
            $table->rawColumn(
                'schema_version',
                'INTEGER NOT NULL CHECK(typeof(schema_version) = \'integer\' AND schema_version > 0)',
            );
        } else {
            $table->bigInteger('generation');
            $table->bigInteger('source_position');
            $table->integer('schema_version');
        }

        $table->jsonb('sections_json');
        $table->timestampTz('updated_at')->useCurrent();

        $table->unique(['document_id', 'generation'], $name.'_doc_gen_uniq');

        $table->foreign('document_id', $name.'_document_fk')
            ->references('id')
            ->on($this->helpers->table('documents'))
            ->cascadeOnDelete();
    }

    /** Widen the `format` CHECK constraint on existing `v_document_exchange_jobs` tables for PDF exports. */
    public function widenFormatConstraintForPdf(): void
    {
        $driver = $this->driver();
        $conn = $this->helpers->dbConnection();
        $table = $this->helpers->table('document_exchange_jobs');

        if ($driver === 'pgsql') {
            $grammar = $conn->getQueryGrammar();
            $wrappedTable = $grammar->wrapTable($table);
            $constraints = $conn->select(
                "SELECT c.conname FROM pg_constraint c
                 JOIN pg_class t ON c.conrelid = t.oid
                 JOIN pg_namespace n ON n.oid = t.relnamespace
                 WHERE t.relname = ? AND c.contype = 'c'
                   AND pg_get_constraintdef(c.oid) LIKE '%format%'
                   AND pg_get_constraintdef(c.oid) NOT LIKE '%pdf%'",
                [$table],
            );
            foreach ($constraints as $row) {
                if ($row instanceof stdClass && is_string($row->conname ?? null) && $row->conname !== '') {
                    $conn->statement("ALTER TABLE {$wrappedTable} DROP CONSTRAINT IF EXISTS {$grammar->wrap($row->conname)}");
                }
            }
            if ($constraints !== []) {
                $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (format IN ('docx', 'pdf'))");
            }
        }
    }

    private function defineDocumentReleases(Blueprint $table, IdStrategy $ids): void
    {
        $name = $table->getTable();
        $driver = $this->driver();

        $id = $table->uuid('id')->primary();
        if ($driver === 'pgsql') {
            $id->default(new Expression('uuidv7()'));
        }
        HostKeyColumns::add(table: $table, column: 'tenant_id', nullable: false, index: false);

        $ids->reference(table: $table, column: 'document_id');
        $this->withoutLeadingDocumentIndex($table);

        $ids->reference(table: $table, column: 'revision_id');
        $this->withoutLeadingDocumentIndex($table);

        $table->uuid('hold_id')->nullable();
        $table->uuid('approval_id')->nullable();
        $table->string('title', 255)->nullable();

        if ($driver === 'sqlite') {
            $table->rawColumn('format', 'VARCHAR(32) NOT NULL CHECK(length(CAST(format AS BLOB)) BETWEEN 1 AND 32)');
            $table->rawColumn('profile_id', "VARCHAR(64) NOT NULL CHECK(profile_id <> '')");
        } else {
            $table->string('format', 32);
            $table->string('profile_id', 64);
        }

        $ids->reference(table: $table, column: 'artifact_blob_id');
        $this->withoutLeadingDocumentIndex($table);

        $table->char('artifact_sha256', 64);
        $table->bigInteger('artifact_bytes');
        $table->bigInteger('source_generation')->default(0);
        $table->bigInteger('source_position')->default(0);
        $table->char('source_manifest_sha256', 64);

        $createdBy = $table->string('created_by_subject', 255);
        $revokedBy = $table->string('revoked_by_subject', 255)->nullable();
        if ($driver === 'pgsql') {
            $createdBy->collation('C');
            $revokedBy->collation('C');
        }

        $table->string('revoke_reason', 255)->nullable();
        $table->timestampTz('created_at')->useCurrent();
        $table->timestampTz('expires_at')->nullable();
        $table->timestampTz('revoked_at')->nullable();

        $table->index(['document_id', 'revision_id', 'created_at'], $name.'_doc');
        $table->index(['revision_id'], $name.'_rev_fk_idx');
        $table->index(['artifact_blob_id'], $name.'_blob_fk_idx');
        $table->index(['expires_at', 'revoked_at'], $name.'_retention_idx');

        $table->foreign('document_id', $name.'_document_fk')
            ->references('id')
            ->on($this->helpers->table('documents'))
            ->cascadeOnDelete();

        $table->foreign('revision_id', $name.'_revision_fk')
            ->references('id')
            ->on($this->helpers->table('document_revisions'))
            ->cascadeOnDelete();

        $table->foreign('artifact_blob_id', $name.'_blob_fk')
            ->references('id')
            ->on($this->helpers->table('blobs'))
            ->restrictOnDelete();
    }

    private function defineDocumentReleaseSources(Blueprint $table): void
    {
        $name = $table->getTable();
        $driver = $this->driver();

        $id = $table->uuid('id')->primary();
        if ($driver === 'pgsql') {
            $id->default(new Expression('uuidv7()'));
        }

        $table->uuid('release_id');
        HostKeyColumns::add(table: $table, column: 'tenant_id', nullable: false, index: false);
        $table->string('source_kind', 48);
        $table->string('source_node_id', 64);
        $table->string('source_revision_id', 64)->nullable();
        $table->jsonb('source_selector_json');
        $table->string('display_text', 1000);
        $table->jsonb('resolved_payload_json');
        $table->char('value_sha256', 64);
        $table->timestampTz('created_at')->useCurrent();

        $table->index(['release_id', 'source_kind'], $name.'_rel_kind_idx');

        $table->foreign('release_id', $name.'_release_fk')
            ->references('id')
            ->on($this->helpers->table('document_releases'))
            ->cascadeOnDelete();
    }

    private function defineApprovedLayoutSnapshots(Blueprint $table, IdStrategy $ids): void
    {
        $name = $table->getTable();
        $driver = $this->driver();

        $id = $table->uuid('id')->primary();
        if ($driver === 'pgsql') {
            $id->default(new Expression('uuidv7()'));
        }
        HostKeyColumns::add(table: $table, column: 'tenant_id', nullable: false, index: false);

        $ids->reference(table: $table, column: 'document_id');
        $this->withoutLeadingDocumentIndex($table);

        $ids->reference(table: $table, column: 'revision_id');
        $this->withoutLeadingDocumentIndex($table);

        $table->uuid('approval_id');
        $table->uuid('hold_id')->nullable();
        $table->bigInteger('generation')->default(0);
        $table->bigInteger('position')->default(0);
        $table->char('content_hash', 64);
        $table->integer('schema_version')->default(1);
        $table->string('projection', 32)->default('original');
        $table->char('layout_digest', 64);
        $table->string('template_version', 128)->nullable();
        $table->string('profile_id', 64);
        $table->jsonb('source_digests_json');
        $table->jsonb('snapshot_json');
        $table->boolean('required_layout')->default(false);

        $createdBy = $table->string('created_by_subject', 255);
        if ($driver === 'pgsql') {
            $createdBy->collation('C');
        }
        $table->timestampTz('created_at')->useCurrent();

        $table->unique(['tenant_id', 'document_id', 'revision_id', 'approval_id'], $name.'_scope_doc_rev_app_uniq');
        $table->index(['document_id', 'revision_id'], $name.'_doc_rev_idx');
        $table->index(['revision_id'], $name.'_revision_idx');

        $table->foreign('document_id', $name.'_document_fk')
            ->references('id')
            ->on($this->helpers->table('documents'))
            ->cascadeOnDelete();

        $table->foreign('revision_id', $name.'_revision_fk')
            ->references('id')
            ->on($this->helpers->table('document_revisions'))
            ->cascadeOnDelete();
    }

    private function withoutLeadingDocumentIndex(Blueprint $table): void
    {
        $column = Arr::last($table->getColumns());
        if ($column instanceof ColumnDefinition) {
            $column->offsetSet('index', null);
        }
    }

    private function afterCreate(string $entity): void
    {
        $conn = $this->helpers->dbConnection();
        $grammar = $conn->getQueryGrammar();
        $name = $this->helpers->table($entity);
        $wrappedTable = $grammar->wrapTable($name);
        $driver = $this->driver();

        if ($driver === 'sqlite') {
            // Enforce table-level cross-column invariants on SQLite via a trigger-free check table alter isn't supported;
            // SQLite table CHECKs already validated single columns; enforce remaining pairs in application repository & SQLite connection pragmas.
            return;
        }

        if ($driver !== 'pgsql') {
            return;
        }

        if ($conn->transactionLevel() > 0) {
            $conn->statement("SET LOCAL lock_timeout = '2s'");
            $conn->statement("SET LOCAL statement_timeout = '15s'");
        }

        $conn->statement("ALTER TABLE {$wrappedTable} ALTER COLUMN id SET DEFAULT uuidv7()");

        if ($entity === 'document_releases') {
            $conn->statement('ALTER TABLE '.$wrappedTable.' ADD CHECK (octet_length(format) BETWEEN 1 AND 32)');
            $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (profile_id <> '')");
            $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (artifact_bytes >= 0)");
            $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (octet_length(artifact_sha256) = 64)");
            $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (octet_length(source_manifest_sha256) = 64)");

            return;
        }

        if ($entity === 'document_release_sources') {
            $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (source_kind <> '')");
            $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (source_node_id <> '')");
            $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (octet_length(value_sha256) = 64)");

            return;
        }

        if ($entity === 'approved_layout_snapshots') {
            $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (octet_length(content_hash) = 64)");
            $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (octet_length(layout_digest) = 64)");
            $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (profile_id <> '')");
            $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (projection <> '')");
            $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (jsonb_typeof(source_digests_json) = 'array')");
            $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (jsonb_typeof(snapshot_json) = 'object')");

            return;
        }

        if ($entity === 'document_sections') {
            $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (generation BETWEEN 0 AND ".self::MAX_JS_INT.')');
            $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (source_position BETWEEN 0 AND ".self::MAX_JS_INT.')');
            $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (schema_version > 0)");
            $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (jsonb_typeof(sections_json) = 'array')");

            return;
        }

        $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (octet_length(project_scope) BETWEEN 1 AND 255)");
        $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (octet_length(effective_subject) BETWEEN 1 AND 255)");
        $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (octet_length(request_key) BETWEEN 1 AND 255)");
        $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (octet_length(request_fingerprint) = 32)");
        $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (kind IN ('import', 'export'))");
        $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (format IN ('docx', 'pdf'))");
        $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (profile_id <> '')");
        $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (source_generation IS NULL OR source_generation BETWEEN 0 AND ".self::MAX_JS_INT.')');
        $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (source_position IS NULL OR source_position BETWEEN 0 AND ".self::MAX_JS_INT.')');
        $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (apply_command_id IS NULL OR octet_length(apply_command_id) BETWEEN 1 AND 255)");
        $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (state IN ('queued', 'running', 'preview_ready', 'completed', 'applied', 'failed'))");
        $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (diagnostics_report IS NULL OR jsonb_typeof(diagnostics_report) = 'object')");
        $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK ((lease_token IS NULL) = (lease_until IS NULL))");
        $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK ((kind = 'import' AND source_blob_id IS NOT NULL) OR (kind = 'export' AND source_generation IS NOT NULL AND source_position IS NOT NULL))");
        $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK ((state <> 'completed' OR (kind = 'export' AND output_blob_id IS NOT NULL)) AND (state <> 'applied' OR (kind = 'import' AND apply_command_id IS NOT NULL AND apply_receipt_id IS NOT NULL)))");

        $docIndex = $grammar->wrap($name.'_doc');
        $queueIndex = $grammar->wrap($name.'_queue');
        $conn->statement("CREATE INDEX {$docIndex} ON {$wrappedTable} (document_id, created_at DESC)");
        $conn->statement("CREATE INDEX {$queueIndex} ON {$wrappedTable} (state, lease_until, created_at) WHERE state IN ('queued', 'running')");
    }

    /** Widen `format` on existing `v_document_releases` tables for pluggable Office release renderers. */
    public function widenReleaseFormatConstraint(): void
    {
        $driver = $this->driver();
        $conn = $this->helpers->dbConnection();
        $table = $this->helpers->table('document_releases');
        if (! $this->helpers->schemaConnection()->hasTable($table)) {
            return;
        }

        if ($driver === 'pgsql') {
            $grammar = $conn->getQueryGrammar();
            $wrappedTable = $grammar->wrapTable($table);
            $constraints = $conn->select(
                "SELECT c.conname FROM pg_constraint c
                 JOIN pg_class t ON c.conrelid = t.oid
                 JOIN pg_namespace n ON n.oid = t.relnamespace
                 WHERE t.relname = ? AND c.contype = 'c'
                   AND pg_get_constraintdef(c.oid) LIKE '%format%'
                   AND pg_get_constraintdef(c.oid) LIKE '%docx%'",
                [$table],
            );
            foreach ($constraints as $row) {
                if ($row instanceof stdClass && is_string($row->conname ?? null) && $row->conname !== '') {
                    $conn->statement("ALTER TABLE {$wrappedTable} DROP CONSTRAINT IF EXISTS {$grammar->wrap($row->conname)}");
                }
            }
            if ($constraints !== []) {
                $conn->statement("ALTER TABLE {$wrappedTable} ALTER COLUMN format TYPE VARCHAR(32)");
                $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (octet_length(format) BETWEEN 1 AND 32)");
            }
        } elseif ($driver === 'mysql') {
            $grammar = $conn->getQueryGrammar();
            $wrappedTable = $grammar->wrapTable($table);
            $constraints = $conn->select(
                "SELECT tc.CONSTRAINT_NAME AS conname
                 FROM information_schema.TABLE_CONSTRAINTS tc
                 JOIN information_schema.CHECK_CONSTRAINTS cc
                   ON cc.CONSTRAINT_SCHEMA = tc.CONSTRAINT_SCHEMA
                  AND cc.CONSTRAINT_NAME = tc.CONSTRAINT_NAME
                 WHERE tc.TABLE_SCHEMA = DATABASE()
                   AND tc.TABLE_NAME = ?
                   AND tc.CONSTRAINT_TYPE = 'CHECK'
                   AND cc.CHECK_CLAUSE LIKE '%format%'
                   AND cc.CHECK_CLAUSE LIKE '%docx%'",
                [$table],
            );
            foreach ($constraints as $row) {
                if ($row instanceof stdClass && is_string($row->conname ?? null) && $row->conname !== '') {
                    $conn->statement("ALTER TABLE {$wrappedTable} DROP CHECK {$grammar->wrap($row->conname)}");
                }
            }
            if ($constraints !== []) {
                $conn->statement("ALTER TABLE {$wrappedTable} MODIFY COLUMN format VARCHAR(32) NOT NULL");
                $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (format <> '')");
            }
        }
    }

    private function driver(): string
    {
        $driver = $this->helpers->dbConnection()->getDriverName();

        return $driver === 'mariadb' ? 'mysql' : $driver;
    }
}

<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Schema;

use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use stdClass;
use Vaulter\Configuration\IdsOptions;
use Vaulter\Contracts\IdStrategy;
use Vaulter\Schema\HostKeyColumns;
use Vaulter\Schema\ModuleSchema;
use Vaulter\Schema\SchemaHelpers;
use Vaulter\Schema\ValueObjects\KeyColumnExpectation;

/**
 * Database definitions for document review state, comment anchors and revision pins.
 */
#[Internal]
final class ReviewSchema implements ModuleSchema
{
    private const string MAX_JS_INT = '9007199254740991';

    public function __construct(
        private readonly SchemaHelpers $helpers,
        private readonly IdsOptions $idsOptions,
    ) {}

    /** @return list<string> */
    public function entities(): array
    {
        return [
            'document_revision_pins',
            'document_revision_holds',
            'document_revision_approvals',
            'document_revision_approval_sources',
            'document_comment_anchors',
            'document_suggestions',
            'document_comment_states',
            'review_proposal_mirrors',
        ];
    }

    /** @return list<KeyColumnExpectation> */
    public function keyColumns(): array
    {
        return [
            new KeyColumnExpectation('document_revision_pins', 'revision_id', 'REF'),
            new KeyColumnExpectation('document_revision_pins', 'document_id', 'REF'),
            new KeyColumnExpectation('document_revision_pins', 'tenant_id', 'HK'),
            new KeyColumnExpectation('document_revision_holds', 'revision_id', 'REF'),
            new KeyColumnExpectation('document_revision_holds', 'document_id', 'REF'),
            new KeyColumnExpectation('document_revision_holds', 'tenant_id', 'HK'),
            new KeyColumnExpectation('document_revision_approvals', 'revision_id', 'REF'),
            new KeyColumnExpectation('document_revision_approvals', 'document_id', 'REF'),
            new KeyColumnExpectation('document_revision_approvals', 'hold_id', 'REF'),
            new KeyColumnExpectation('document_revision_approvals', 'tenant_id', 'HK'),
            new KeyColumnExpectation('document_revision_approval_sources', 'approval_id', 'REF'),
            new KeyColumnExpectation('document_revision_approval_sources', 'tenant_id', 'HK'),
            new KeyColumnExpectation('document_comment_anchors', 'tenant_id', 'HK'),
            new KeyColumnExpectation('document_comment_anchors', 'comment_id', 'REF'),
            new KeyColumnExpectation('document_comment_anchors', 'document_id', 'REF'),
            new KeyColumnExpectation('document_suggestions', 'tenant_id', 'HK'),
            new KeyColumnExpectation('document_suggestions', 'document_id', 'REF'),
            new KeyColumnExpectation('document_comment_states', 'tenant_id', 'HK'),
            new KeyColumnExpectation('document_comment_states', 'comment_id', 'REF'),
            new KeyColumnExpectation('review_proposal_mirrors', 'document_id', 'REF'),
            new KeyColumnExpectation('review_proposal_mirrors', 'tenant_id', 'HK'),
        ];
    }

    public function create(string $entity): void
    {
        $ids = $this->helpers->ids();

        if ($entity === 'document_suggestions') {
            $conn = $this->helpers->dbConnection();
            if ($this->driver() === 'pgsql' && $conn->transactionLevel() > 0) {
                $conn->statement("SET LOCAL lock_timeout = '2s'");
                $conn->statement("SET LOCAL statement_timeout = '15s'");
            }
        }

        $this->helpers->schemaConnection()->create(
            $this->helpers->table($entity),
            function (Blueprint $table) use ($ids, $entity): void {
                match ($entity) {
                    'document_revision_pins' => $this->defineRevisionPins($table, $ids),
                    'document_revision_holds' => $this->defineRevisionHolds($table, $ids),
                    'document_revision_approvals' => $this->defineRevisionApprovals($table, $ids),
                    'document_revision_approval_sources' => $this->defineRevisionApprovalSources($table),
                    'document_comment_anchors' => $this->defineCommentAnchors($table, $ids),
                    'document_suggestions' => $this->defineSuggestions($table, $ids),
                    'review_proposal_mirrors' => $this->defineProposalMirrors($table, $ids),
                    'document_comment_states' => $this->defineCommentStates($table, $ids),
                    default => throw new InvalidArgumentException(sprintf('Unknown review entity [%s].', $entity)),
                };
            },
        );

        $this->afterCreate($entity);
    }

    private function defineProposalMirrors(Blueprint $table, IdStrategy $ids): void
    {
        $table->uuid('id')->primary();
        HostKeyColumns::add($table, 'tenant_id', nullable: false, index: false);
        $table->string('project_scope');
        $table->string('resource_id', 64);
        $ids->reference($table, 'document_id');
        $table->uuid('proposal_id');
        $table->char('plan_digest', 64);
        $table->char('identity_hash', 64);
        $table->char('event_hash', 64);
        $table->char('target_hash', 64)->nullable();
        $table->uuid('suggestion_id')->nullable()->unique();
        $table->bigInteger('last_source_version');
        $table->string('phase', 16);
        $table->string('result', 32);
        $table->string('legacy_status', 16)->nullable();
        $table->uuid('receipt_id')->nullable();
        $table->string('reason', 64)->nullable();
        $table->timestampTz('occurred_at');
        $table->unique(['tenant_id', 'project_scope', 'resource_id', 'proposal_id'], $this->helpers->table('rmp_scope'));
        $table->unique(['tenant_id', 'proposal_id'], $this->helpers->table('rmp_proposal'));
        $table->foreign('document_id')->references('id')->on($this->helpers->table('documents'))->cascadeOnDelete();
    }

    private function defineSuggestions(Blueprint $table, IdStrategy $ids): void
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
        $table->uuid('group_id');
        $table->uuid('proposal_id')->nullable();
        $table->bigInteger('generation');
        $table->bigInteger('base_position');
        $table->integer('schema_version');
        $subjects = [
            $table->string('author_subject', 255),
            $table->string('target_block_id', 255),
            $table->string('decided_by_subject', 255)->nullable(),
        ];
        if ($driver === 'pgsql') {
            foreach ($subjects as $column) {
                $column->collation('C');
            }
        }
        $table->jsonb('provenance_json')->nullable();
        $table->string('kind', 24);
        $table->jsonb('target_selector');
        $table->jsonb('payload');
        $table->string('state', 16)->default('open');
        $table->timestampTz('decided_at')->nullable();
        $table->uuid('receipt_id')->nullable();
        $checks = $this->suggestionChecks($driver);
        if ($driver === 'sqlite') {
            $table->rawColumn('version', 'INTEGER NOT NULL DEFAULT 1 CHECK ('.implode(') CHECK (', $checks).')');
        } else {
            $table->integer('version')->default(1);
        }
        $table->timestampTz('created_at')->useCurrent();
        $table->timestampTz('updated_at')->useCurrent();
        $table->index(['document_id', 'generation'], $name.'_doc_fk_idx');
        if ($driver === 'mysql') {
            $table->index(['document_id', 'generation', 'state', 'group_id'], $name.'_doc_open');
            $table->index('proposal_id', $name.'_proposal');
        }
        $table->foreign('document_id', $name.'_document_fk')
            ->references('id')
            ->on($this->helpers->table('documents'))
            ->cascadeOnDelete();
    }

    /** @return list<string> */
    private function suggestionChecks(string $driver): array
    {
        $checks = [];
        foreach (['generation', 'base_position', 'schema_version', 'version'] as $column) {
            $integer = $driver === 'sqlite' ? "typeof({$column}) = 'integer' AND " : '';
            $range = in_array($column, ['generation', 'base_position'], true) ? 'BETWEEN 0 AND '.self::MAX_JS_INT : '> 0';
            $checks[] = $integer.$column.' '.$range;
        }
        foreach (['author_subject', 'target_block_id', 'decided_by_subject'] as $column) {
            $bytes = $driver === 'sqlite' ? "length(CAST({$column} AS BLOB))" : "octet_length({$column})";
            $checks[] = "{$bytes} BETWEEN 1 AND 255";
        }
        foreach (['provenance_json', 'target_selector', 'payload'] as $column) {
            $checks[] = match ($driver) {
                'pgsql' => "jsonb_typeof({$column}) = 'object'",
                'sqlite' => "json_type({$column}) = 'object'",
                default => "json_type({$column}) = 'OBJECT'",
            };
        }
        $checks[] = "kind IN ('insert', 'delete', 'replace', 'mark_change', 'attr_change', 'block_split', 'block_join', 'list_change', 'table_change')";
        $checks[] = "(state = 'open' AND decided_by_subject IS NULL AND decided_at IS NULL AND receipt_id IS NULL)
            OR (state = 'accepted' AND decided_by_subject IS NOT NULL AND decided_at IS NOT NULL AND receipt_id IS NOT NULL)
            OR (state IN ('rejected', 'superseded') AND decided_at IS NOT NULL AND receipt_id IS NULL)";

        return $checks;
    }

    public function drop(string $entity): void
    {
        $this->helpers->schemaConnection()->dropIfExists($this->helpers->table($entity));
    }

    private function defineRevisionPins(Blueprint $table, IdStrategy $ids): void
    {
        $name = $table->getTable();
        $driver = $this->driver();

        $ids->reference(table: $table, column: 'revision_id');
        Arr::last($table->getColumns())?->index(false);

        $ids->reference(table: $table, column: 'document_id');
        $this->withoutLeadingDocumentIndex($table);

        HostKeyColumns::add(table: $table, column: 'tenant_id', nullable: false, index: false);

        if ($driver === 'sqlite') {
            $table->rawColumn(
                'pin_reason',
                "VARCHAR(32) CHECK(pin_reason IN ('manual_version', 'review_base', 'comment_history', 'exchange_source'))",
            );
            $table->rawColumn(
                'source_generation',
                'BIGINT CHECK(typeof(source_generation) = \'integer\' AND source_generation BETWEEN 0 AND '.self::MAX_JS_INT.')',
            );
            $table->rawColumn(
                'source_position',
                'BIGINT CHECK(typeof(source_position) = \'integer\' AND source_position BETWEEN 0 AND '.self::MAX_JS_INT.')',
            );
            $table->rawColumn(
                'pinned_by_subject',
                'VARCHAR(255) CHECK(length(CAST(pinned_by_subject AS BLOB)) BETWEEN 1 AND 255)',
            );
        } else {
            $table->string('pin_reason', 32);
            $table->bigInteger('source_generation');
            $table->bigInteger('source_position');
            $subjectColumn = $table->string('pinned_by_subject', 255);
            if ($driver === 'pgsql') {
                $subjectColumn->collation('C');
            }
        }

        $table->timestampTz('pinned_at')->useCurrent();
        $table->timestampTz('expires_at')->nullable();

        $table->primary('revision_id', $name.'_pkey');
        if ($driver !== 'pgsql') {
            $table->index(['document_id', 'pinned_at'], $name.'_doc');
        }

        $table->foreign('revision_id', $name.'_revision_fk')
            ->references('id')
            ->on($this->helpers->table('document_revisions'))
            ->cascadeOnDelete();

        $table->foreign('document_id', $name.'_document_fk')
            ->references('id')
            ->on($this->helpers->table('documents'))
            ->cascadeOnDelete();
    }

    private function defineCommentAnchors(Blueprint $table, IdStrategy $ids): void
    {
        $name = $table->getTable();
        $driver = $this->driver();

        $ids->key(table: $table);
        HostKeyColumns::add(table: $table, column: 'tenant_id', nullable: false, index: false);

        $ids->reference(table: $table, column: 'comment_id');
        Arr::last($table->getColumns())?->index(false);

        $ids->reference(table: $table, column: 'document_id');
        $this->withoutLeadingDocumentIndex($table);

        if ($driver === 'sqlite') {
            $table->rawColumn(
                'generation',
                'BIGINT CHECK(typeof(generation) = \'integer\' AND generation BETWEEN 0 AND '.self::MAX_JS_INT.')',
            );
            $table->rawColumn(
                'source_position',
                'BIGINT CHECK(typeof(source_position) = \'integer\' AND source_position BETWEEN 0 AND '.self::MAX_JS_INT.')',
            );
            $table->rawColumn(
                'schema_version',
                'INTEGER CHECK(typeof(schema_version) = \'integer\' AND schema_version > 0)',
            );
            $table->rawColumn(
                'block_id',
                'VARCHAR(255) CHECK(length(CAST(block_id AS BLOB)) BETWEEN 1 AND 255)',
            );
            $table->rawColumn(
                'selector_kind',
                'VARCHAR(64) CHECK(length(CAST(selector_kind AS BLOB)) BETWEEN 1 AND 64)',
            );
            $table->jsonb('selector_payload');
            $table->text('quote_text');
            $table->rawColumn(
                'anchor_state',
                "VARCHAR(16) CHECK(anchor_state IN ('attached', 'detached', 'historical'))",
            )->default('attached');
            $table->rawColumn(
                'version',
                'INTEGER CHECK(typeof(version) = \'integer\' AND version > 0)',
            )->default(1);
        } else {
            $table->bigInteger('generation');
            $table->bigInteger('source_position');
            $table->integer('schema_version');
            $blockIdColumn = $table->string('block_id', 255);
            if ($driver === 'pgsql') {
                $blockIdColumn->collation('C');
            }
            $table->string('selector_kind', 64);
            $table->jsonb('selector_payload');
            $table->text('quote_text');
            $table->string('anchor_state', 16)->default('attached');
            $table->integer('version')->default(1);
        }

        $table->timestampTz('created_at')->useCurrent();
        $table->timestampTz('updated_at')->useCurrent();

        $table->unique('comment_id', $name.'_comment_uniq');
        $table->index(['document_id', 'generation', 'anchor_state', 'block_id'], $name.'_doc');

        $table->foreign('comment_id', $name.'_comment_fk')
            ->references('id')
            ->on($this->helpers->table('node_comments'))
            ->cascadeOnDelete();

        $table->foreign('document_id', $name.'_document_fk')
            ->references('id')
            ->on($this->helpers->table('documents'))
            ->cascadeOnDelete();
    }

    private function afterCreate(string $entity): void
    {
        if ($entity === 'document_suggestions') {
            $conn = $this->helpers->dbConnection();
            $grammar = $conn->getQueryGrammar();
            $name = $this->helpers->table($entity);
            $table = $grammar->wrapTable($name);
            $driver = $this->driver();
            if ($driver !== 'sqlite') {
                foreach ($this->suggestionChecks($driver) as $check) {
                    $conn->statement("ALTER TABLE {$table} ADD CHECK ({$check})");
                }
            }
            if ($driver !== 'mysql') {
                $open = $grammar->wrap($name.'_doc_open');
                $proposal = $grammar->wrap($name.'_proposal');
                $conn->statement("CREATE INDEX {$open} ON {$table} (document_id, generation, group_id) WHERE state = 'open'");
                $conn->statement("CREATE INDEX {$proposal} ON {$table} (proposal_id) WHERE proposal_id IS NOT NULL");
            }

            return;
        }
        if ($entity === 'document_comment_states') {
            $conn = $this->helpers->dbConnection();
            $grammar = $conn->getQueryGrammar();
            $wrappedTable = $grammar->wrapTable($this->helpers->table($entity));
            if ($this->driver() === 'pgsql' && $conn->transactionLevel() > 0) {
                $conn->statement("SET LOCAL lock_timeout = '2s'");
                $conn->statement("SET LOCAL statement_timeout = '15s'");
            }
            if ($this->driver() !== 'sqlite') {
                $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK ((archived_at IS NULL AND archived_by_subject IS NULL) OR (archived_at IS NOT NULL AND archived_by_subject IS NOT NULL))");
                $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (archived_by_subject IS NULL OR octet_length(archived_by_subject) BETWEEN 1 AND 255)");
            }

            return;
        }
        $driver = $this->driver();
        if (! in_array($driver, ['pgsql', 'mysql'], true)) {
            return;
        }

        $conn = $this->helpers->dbConnection();
        $grammar = $conn->getQueryGrammar();
        $name = $this->helpers->table($entity);
        $wrappedTable = $grammar->wrapTable($name);

        if ($driver === 'pgsql' && $conn->transactionLevel() > 0) {
            $conn->statement("SET LOCAL lock_timeout = '2s'");
            $conn->statement("SET LOCAL statement_timeout = '15s'");
        }

        if ($entity === 'document_revision_pins') {
            $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (pin_reason IN ('manual_version', 'review_base', 'comment_history', 'exchange_source'))");
            $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (source_generation BETWEEN 0 AND ".self::MAX_JS_INT.')');
            $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (source_position BETWEEN 0 AND ".self::MAX_JS_INT.')');
            $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (expires_at IS NULL OR expires_at > pinned_at)");
            if ($driver === 'pgsql') {
                $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (octet_length(pinned_by_subject) BETWEEN 1 AND 255)");
                $index = $grammar->wrap($name.'_doc');
                $conn->statement("CREATE INDEX {$index} ON {$wrappedTable} (document_id, pinned_at DESC)");
            } else {
                $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (pinned_by_subject <> '')");
            }

            return;
        }

        if ($entity === 'document_comment_anchors') {
            if ($driver === 'pgsql' && $this->idsOptions->strategy === 'uuid7') {
                $conn->statement("ALTER TABLE {$wrappedTable} ALTER COLUMN id SET DEFAULT uuidv7()");
            }
            $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (generation BETWEEN 0 AND ".self::MAX_JS_INT.')');
            $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (source_position BETWEEN 0 AND ".self::MAX_JS_INT.')');
            $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (schema_version > 0)");
            $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (anchor_state IN ('attached', 'detached', 'historical'))");
            $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (version > 0)");
            if ($driver === 'pgsql') {
                $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (octet_length(block_id) BETWEEN 1 AND 255)");
                $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (octet_length(selector_kind) BETWEEN 1 AND 64)");
                $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (jsonb_typeof(selector_payload) = 'object')");
            } else {
                $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (block_id <> '')");
                $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (selector_kind <> '')");
                $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (json_type(selector_payload) = 'OBJECT')");
            }

            return;
        }

        if ($entity === 'document_revision_holds') {
            if ($driver === 'pgsql' && $this->idsOptions->strategy === 'uuid7') {
                $conn->statement("ALTER TABLE {$wrappedTable} ALTER COLUMN id SET DEFAULT uuidv7()");
            }
            $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (hold_reason IN ('manual_version', 'review_base', 'comment_history', 'exchange_source', 'approval_assignment', 'released_report'))");
            $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (source_generation BETWEEN 0 AND ".self::MAX_JS_INT.')');
            $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (source_position BETWEEN 0 AND ".self::MAX_JS_INT.')');
            $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (expires_at IS NULL OR expires_at > held_at)");
            if ($driver === 'pgsql') {
                $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (octet_length(owner_type) BETWEEN 1 AND 64)");
                $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (octet_length(owner_ref) BETWEEN 1 AND 191)");
                $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (octet_length(held_by_subject) BETWEEN 1 AND 255)");
                $uniq = $grammar->wrap($name.'_active_owner_uniq');
                $conn->statement("CREATE UNIQUE INDEX {$uniq} ON {$wrappedTable} (revision_id, owner_type, owner_ref) WHERE released_at IS NULL");
            }

            return;
        }

        if ($entity === 'document_revision_approvals') {
            if ($driver === 'pgsql' && $this->idsOptions->strategy === 'uuid7') {
                $conn->statement("ALTER TABLE {$wrappedTable} ALTER COLUMN id SET DEFAULT uuidv7()");
            }
            $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (state IN ('pending', 'approved', 'rejected', 'cancelled'))");
            $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (source_version >= 1)");
            if ($driver === 'pgsql') {
                $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (octet_length(external_system) BETWEEN 1 AND 64)");
                $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (octet_length(external_assignment_id) BETWEEN 1 AND 191)");
                $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (octet_length(requested_by_subject) BETWEEN 1 AND 255)");
                $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (octet_length(assignee_subject) BETWEEN 1 AND 255)");
            }
        }
    }

    private function defineRevisionHolds(Blueprint $table, IdStrategy $ids): void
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

        $table->string('hold_reason', 32);
        $ownerType = $table->string('owner_type', 64);
        $ownerRef = $table->string('owner_ref', 191);
        $table->bigInteger('source_generation');
        $table->bigInteger('source_position');
        $table->char('content_sha256', 64)->nullable();
        $heldBy = $table->string('held_by_subject', 255);
        $table->timestampTz('held_at')->useCurrent();
        $table->timestampTz('expires_at')->nullable();
        $table->timestampTz('released_at')->nullable();
        $releasedBy = $table->string('released_by_subject', 255)->nullable();

        if ($driver === 'pgsql') {
            foreach ([$ownerType, $ownerRef, $heldBy, $releasedBy] as $col) {
                $col->collation('C');
            }
        }

        $table->index(['document_id', 'revision_id', 'released_at', 'expires_at'], $name.'_doc');
        $table->index(['revision_id', 'owner_type', 'owner_ref'], $name.'_rev_owner');

        $table->foreign('revision_id', $name.'_revision_fk')
            ->references('id')
            ->on($this->helpers->table('document_revisions'))
            ->cascadeOnDelete();

        $table->foreign('document_id', $name.'_document_fk')
            ->references('id')
            ->on($this->helpers->table('documents'))
            ->cascadeOnDelete();
    }

    private function defineRevisionApprovals(Blueprint $table, IdStrategy $ids): void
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
        $extSystem = $table->string('external_system', 64);
        $extAssignment = $table->string('external_assignment_id', 191);
        $anchorBlock = $table->string('anchor_block_id', 255)->nullable();
        $table->string('anchor_comment_id', 64)->nullable();
        $table->string('state', 24);
        $table->bigInteger('source_version');
        $table->char('event_hash', 64);
        $reqBy = $table->string('requested_by_subject', 255);
        $assignee = $table->string('assignee_subject', 255);
        $table->timestampTz('due_at')->nullable();
        $decidedBy = $table->string('decided_by_subject', 255)->nullable();
        $table->timestampTz('decided_at')->nullable();
        $table->text('decision_note')->nullable();
        $table->char('snapshot_digest', 64);
        $table->timestampTz('created_at')->useCurrent();
        $table->timestampTz('updated_at')->useCurrent();

        if ($driver === 'pgsql') {
            foreach ([$extSystem, $extAssignment, $anchorBlock, $reqBy, $assignee, $decidedBy] as $col) {
                $col->collation('C');
            }
        }

        $table->unique(['tenant_id', 'external_system', 'external_assignment_id'], $name.'_ext_uniq');
        $table->index(['document_id', 'revision_id', 'state', 'created_at'], $name.'_doc');
        $table->index(['revision_id'], $name.'_rev_fk_idx');
        $table->index(['hold_id'], $name.'_hold_fk_idx');

        $table->foreign('document_id', $name.'_document_fk')
            ->references('id')
            ->on($this->helpers->table('documents'))
            ->cascadeOnDelete();

        $table->foreign('revision_id', $name.'_revision_fk')
            ->references('id')
            ->on($this->helpers->table('document_revisions'))
            ->cascadeOnDelete();

        $table->foreign('hold_id', $name.'_hold_fk')
            ->references('id')
            ->on($this->helpers->table('document_revision_holds'))
            ->nullOnDelete();
    }

    private function defineRevisionApprovalSources(Blueprint $table): void
    {
        $name = $table->getTable();
        $driver = $this->driver();

        $id = $table->uuid('id')->primary();
        if ($driver === 'pgsql') {
            $id->default(new Expression('uuidv7()'));
        }
        $table->uuid('approval_id');
        HostKeyColumns::add(table: $table, column: 'tenant_id', nullable: false, index: false);
        $table->string('source_kind', 48);
        $table->string('source_node_id', 64);
        $table->string('source_revision_id', 64)->nullable();
        $table->jsonb('source_selector_json');
        $table->jsonb('resolved_value_json');
        $table->char('value_sha256', 64);
        $table->timestampTz('created_at')->useCurrent();

        $table->index(['approval_id', 'source_kind'], $name.'_approval_kind_idx');

        $table->foreign('approval_id', $name.'_approval_fk')
            ->references('id')
            ->on($this->helpers->table('document_revision_approvals'))
            ->cascadeOnDelete();
    }

    private function defineCommentStates(Blueprint $table, IdStrategy $ids): void
    {
        $name = $table->getTable();
        $driver = $this->driver();

        $ids->reference(table: $table, column: 'comment_id');
        Arr::last($table->getColumns())?->index(false);
        HostKeyColumns::add(table: $table, column: 'tenant_id', nullable: false, index: false);

        $table->timestampTz('archived_at')->nullable();
        if ($driver === 'sqlite') {
            $table->rawColumn(
                'archived_by_subject',
                'VARCHAR(255) CHECK(archived_by_subject IS NULL OR length(CAST(archived_by_subject AS BLOB)) BETWEEN 1 AND 255)',
            )->nullable();
            $table->timestampTz('edited_at')->nullable();
            $table->rawColumn(
                'updated_at',
                'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP CHECK((archived_at IS NULL AND archived_by_subject IS NULL) OR (archived_at IS NOT NULL AND archived_by_subject IS NOT NULL))',
            );
        } else {
            $subjectColumn = $table->string('archived_by_subject', 255)->nullable();
            if ($driver === 'pgsql') {
                $subjectColumn->collation('C');
            }
            $table->timestampTz('edited_at')->nullable();
            $table->timestampTz('updated_at')->useCurrent();
        }

        $table->primary('comment_id', $name.'_pkey');
        $table->foreign('comment_id', $name.'_comment_fk')
            ->references('id')
            ->on($this->helpers->table('node_comments'))
            ->cascadeOnDelete();
    }

    /** Widen `selector_kind` on existing `v_document_comment_anchors` tables for pluggable Office selector codecs. */
    public function widenCommentAnchorSelectorKind(): void
    {
        $driver = $this->driver();
        $conn = $this->helpers->dbConnection();
        $table = $this->helpers->table('document_comment_anchors');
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
                   AND pg_get_constraintdef(c.oid) LIKE '%selector_kind%'
                   AND pg_get_constraintdef(c.oid) LIKE '%snapshot_utf16%'",
                [$table],
            );
            foreach ($constraints as $row) {
                if ($row instanceof stdClass && is_string($row->conname ?? null) && $row->conname !== '') {
                    $conn->statement("ALTER TABLE {$wrappedTable} DROP CONSTRAINT IF EXISTS {$grammar->wrap($row->conname)}");
                }
            }
            if ($constraints !== []) {
                $conn->statement("ALTER TABLE {$wrappedTable} ALTER COLUMN selector_kind TYPE VARCHAR(64)");
                $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (octet_length(selector_kind) BETWEEN 1 AND 64)");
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
                   AND cc.CHECK_CLAUSE LIKE '%selector_kind%'
                   AND cc.CHECK_CLAUSE LIKE '%snapshot_utf16%'",
                [$table],
            );
            foreach ($constraints as $row) {
                if ($row instanceof stdClass && is_string($row->conname ?? null) && $row->conname !== '') {
                    $conn->statement("ALTER TABLE {$wrappedTable} DROP CHECK {$grammar->wrap($row->conname)}");
                }
            }
            if ($constraints !== []) {
                $conn->statement("ALTER TABLE {$wrappedTable} MODIFY COLUMN selector_kind VARCHAR(64) NOT NULL");
                $conn->statement("ALTER TABLE {$wrappedTable} ADD CHECK (selector_kind <> '')");
            }
        }
    }

    private function driver(): string
    {
        $driver = $this->helpers->dbConnection()->getDriverName();

        return $driver === 'mariadb' ? 'mysql' : $driver;
    }

    /**
     * `reference()` marks the column indexed. On create, `index(false)` still emits that
     * single-column index, which duplicates the covering composite. Clear the fluent flag.
     */
    private function withoutLeadingDocumentIndex(Blueprint $table): void
    {
        $column = Arr::last($table->getColumns());
        if ($column instanceof ColumnDefinition) {
            $column->offsetSet('index', null);
        }
    }
}

<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Packman\Context\Exceptions\ScopeUnavailableException;
use Vaulter\Collaboration\Contracts\CommandSettlementReader;
use Vaulter\Collaboration\Contracts\HostUserResolver;
use Vaulter\Collaboration\Persistence\CommandActor;
use Vaulter\Collaboration\Persistence\CommandCommitted;
use Vaulter\Collaboration\Persistence\CommandJournal;
use Vaulter\Collaboration\Persistence\CommandRejected;
use Vaulter\Collaboration\RoomOwnership;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Configuration\TenancyOptions;
use Vaulter\Contracts\Tenancy\HostTenantResolver;
use Vaulter\Contracts\Tenancy\TenantResolver;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Documents\State\CollaborativeState;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Exchange\Data\ApplyExchangeImportInput;
use Vaulter\EditorPro\Exchange\Data\ExchangeJobData;
use Vaulter\EditorPro\Exchange\Data\RegisterExchangeJobInput;
use Vaulter\EditorPro\Exchange\Enums\ExchangeJobKind;
use Vaulter\EditorPro\Exchange\Enums\ExchangeJobState;
use Vaulter\EditorPro\Exchange\Exceptions\ExchangeException;
use Vaulter\EditorPro\Exchange\Operations\ExchangeOperations;
use Vaulter\EditorPro\Exchange\Operations\FinalizeJournalImport;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeJobRepository;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeJobRevisionProtection;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeLookup;
use Vaulter\EditorPro\Exchange\Schema\ExchangeSchema;
use Vaulter\EditorPro\Exchange\Tests\TestCase;
use Vaulter\EditorPro\Review\Contracts\PendingSuggestionReservations;
use Vaulter\Events\EventRecorder;
use Vaulter\Media\Contracts\Cas\BlobPins;
use Vaulter\Media\Contracts\Cas\BlobStore;
use Vaulter\Support\Identity;
use Vaulter\Tenancy\RestoreTenantContext;
use Vaulter\Testing\Tenancy\MutableTenantResolver;
use Vaulter\ValueObjects\Access\Actor;
use Vaulter\ValueObjects\Access\ActorRef;

uses(TestCase::class, DatabaseMigrations::class);

function journalImportTenant(string $tenant): MutableTenantResolver
{
    $resolver = new MutableTenantResolver;
    $resolver->tenant = $tenant;
    app()->instance(TenancyOptions::class, new TenancyOptions(true, $resolver::class));
    app()->instance(TenantResolver::class, $resolver);

    return $resolver;
}

/** @return array{ExchangeOperations, ExchangeJobData, CommandActor, Closure(?string): array<string, mixed>} */
function pendingJournalImport(bool $discussions = false, ?string $userId = null): array
{
    $user = AccessTestHelpers::user();
    if (is_string($userId)) {
        $user->setKeyType('string')->forceFill(['id' => $userId]);
        app()->instance(HostUserResolver::class, new readonly class($user) implements HostUserResolver
        {
            public function __construct(private Authorizable $user) {}

            public function find(ActorRef $principal): ?Authorizable
            {
                $ref = Actor::user($this->user)->ref();

                return $ref->type === $principal->type && $ref->id === $principal->id ? $this->user : null;
            }
        });
    }
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode ?? throw new RuntimeException('Missing root'), RoleRegistry::OWNER, subjectId: $userId ?? 1);
    $drive = app(Vaulter::class)->drive($storage)->actingAs($user);
    $node = app(DocumentsManager::class)->in($drive)->create('Journal settlement', 'vaulter/rich-text');
    $exchange = $drive->extension(ExchangeOperations::class);
    $fixture = $discussions ? 'd3-discussions.docx' : 'd4-revisions.docx';
    $bytes = file_get_contents(dirname(__DIR__, 4).'/tests/corpus/docx/'.$fixture);
    if ($bytes === false) {
        throw new RuntimeException('Missing DOCX fixture');
    }
    $preview = $exchange->register($node, new RegisterExchangeJobInput(
        'journal-import', ExchangeJobKind::Import, profileId: $discussions ? 'discussions' : 'revisions', rawBytes: $bytes,
    ))['job'];

    $owner = (string) Str::uuid();
    $actor = app(VaulterDatabase::class)->transaction(static function () use ($node, $owner, $user): CommandActor {
        DB::table(app(DatabaseOptions::class)->table('documents'))->where('node_id', $node->id)->update(['write_mode' => 'journal']);
        $doc = app(CollaborativeState::class)->lock($node->id);
        app(RoomOwnership::class)->selectProfile($doc, strict: true);
        app(RoomOwnership::class)->acquire($doc, $owner);
        $ref = Actor::user($user)->ref();

        return new CommandActor($ref, $doc->tenantId, 'drive:'.$doc->driveId, ExchangeLookup::subjectFor($ref), $doc->driveId, $doc->nodeId);
    });
    $receipt = $exchange->apply($node, $preview->id, new ApplyExchangeImportInput('apply-docx'));
    expect($receipt->pendingCommit)->toBeTrue();
    $journal = app(CommandJournal::class);
    $record = $journal->status($actor, 'apply-docx') ?? throw new RuntimeException('Missing command');
    $settle = static fn (?string $reason): array => $journal->settle(
        Identity::stringify($record['id']), $owner, 1, 0, 0, Identity::stringify($record['fingerprint']), [], [], $reason,
    );

    return [$exchange, $receipt->job, $actor, $settle];
}

/**
 * @param  Closure(?string): array<string, mixed>  $settle
 * @return array<string, mixed>
 */
function missedJournalCommit(Closure $settle): array
{
    $reader = app(CommandSettlementReader::class);
    unset(app()[CommandSettlementReader::class]);
    try {
        return $settle(null);
    } finally {
        app()->instance(CommandSettlementReader::class, $reader);
    }
}

it('restores strict tenancy for scheduled settlement and releases the scope afterwards', function (): void {
    $resolver = journalImportTenant('42');
    [, $pending, $actor, $settle] = pendingJournalImport();
    expect($actor->tenant)->toBe('42');
    $record = missedJournalCommit($settle);
    $resolver->tenant = null;
    app()->instance(TenancyOptions::class, new TenancyOptions(true, $resolver::class, rls: true));
    $blobs = app(DatabaseOptions::class)->table('blobs');
    $scopes = [];
    DB::listen(static function (QueryExecuted $query) use ($blobs, &$scopes): void {
        if (str_contains($query->sql, $blobs)) {
            $scopes[] = [app(TenantResolver::class)->current(), RestoreTenantContext::current()];
        }
    });

    expect(Artisan::call('vaulter-editor-pro-exchange:recover'))->toBe(0)
        ->and(Artisan::output())->toContain('Finalized 1 journal import')
        ->and($scopes)->toBe([['42', '42']])
        ->and(app(TenantResolver::class))->toBe($resolver)
        ->and($resolver->current())->toBeNull()
        ->and(RestoreTenantContext::current())->toBeNull();
    $resolver->tenant = '42';
    expect(app(VaulterDatabase::class)->transaction(static fn () => app(ExchangeJobRepository::class)->findById($pending->id)?->applyReceiptId))
        ->toBe($record['receipt_id']);
});

it('never switches or shadows a host-owned tenant during journal recovery', function (): void {
    journalImportTenant('42');
    [, $pending, , $settle] = pendingJournalImport();
    $record = missedJournalCommit($settle);
    $host = new class implements HostTenantResolver
    {
        public ?string $tenant;

        public function current(): ?string
        {
            return $this->tenant === '' ? throw new ScopeUnavailableException : $this->tenant;
        }
    };
    app()->instance(TenantResolver::class, $host);
    app()->instance(TenancyOptions::class, new TenancyOptions(true, $host::class));
    $imports = app(FinalizeJournalImport::class);
    foreach (['', null, '43'] as $active) {
        $host->tenant = $active;
        expect($imports->recover(1))->toBe(0)
            ->and(app(TenantResolver::class))->toBe($host)
            ->and(app(ExchangeJobRepository::class)->findById($pending->id)?->state)->toBe(ExchangeJobState::PreviewReady);
    }

    $host->tenant = '42';
    expect($imports->recover(1))->toBe(1)
        ->and(app(TenantResolver::class))->toBe($host)
        ->and(app(ExchangeJobRepository::class)->findById($pending->id)?->applyReceiptId)->toBe($record['receipt_id']);
});

it('preserves a real tenant whose key equals the nil sentinel', function (bool $scheduled): void {
    $tenant = (string) app(ExchangeLookup::class)->normalizeTenantId(null);
    journalImportTenant($tenant);
    [, $pending, $actor, $settle] = pendingJournalImport();
    expect($actor->tenant)->toBe($tenant);
    app(VaulterDatabase::class)->transaction(static function () use ($scheduled, $settle): void {
        $settle(null);
        if ($scheduled) {
            expect(app(FinalizeJournalImport::class)->recover(1))->toBe(1);
        }
    });
    expect(app(ExchangeJobRepository::class)->findById($pending->id)?->state)->toBe(ExchangeJobState::Applied)
        ->and(DB::table(app(DatabaseOptions::class)->table('document_suggestions'))->where('tenant_id', $tenant)->count())->toBe(5);
    MutableTenantResolver::clearFixtureStamps();
})->with([false, true]);

it('materializes journal discussions without an HTTP actor exactly once across duplicate events and stale polls', function (): void {
    [$exchange, $pending, $actor, $settle] = pendingJournalImport(discussions: true);
    $tables = app(DatabaseOptions::class);
    $jobs = app(ExchangeJobRepository::class);
    expect(Auth::guest())->toBeTrue();
    $record = $settle(null);
    $receipt = Identity::stringify($record['receipt_id']);
    expect($jobs->findById($pending->id)?->applyReceiptId)->toBe($receipt)
        ->and(DB::table($tables->table('node_comments'))->where('author_type', $actor->principal->type)->where('author_id', $actor->principal->id)->count())->toBe(5)
        ->and(DB::table($tables->table('document_sections'))->count())->toBe(1);

    app(VaulterDatabase::class)->transaction(static function () use ($actor, $pending, $receipt): void {
        app(EventRecorder::class)->record(new CommandCommitted($actor, $pending->documentId, $receipt, 0, 0, 'apply-docx'));
    });
    // Another consumer already read the pending job when the event won the document lock.
    expect(app(FinalizeJournalImport::class)->finalize($pending, $record)->state)->toBe(ExchangeJobState::Applied)
        ->and($exchange->status($actor->resourceId, $pending->id)->job->applyReceiptId)->toBe($receipt)
        ->and(DB::table($tables->table('node_comments'))->count())->toBe(5)
        ->and(DB::table($tables->table('document_comment_anchors'))->count())->toBe(3);
});

it('recovers settled journal imports before event delivery even after replay expires', function (?string $reason): void {
    [, $pending, , $settle] = pendingJournalImport();
    $tables = app(DatabaseOptions::class);
    $jobs = app(ExchangeJobRepository::class);
    $reservations = app(PendingSuggestionReservations::class);
    expect($reservations->count($pending->documentId, 0))->toBe(5);

    // Hold back after-commit delivery while exercising the same durable rows a missed event leaves.
    app(VaulterDatabase::class)->transaction(static function () use ($reason, $pending, $settle, $tables, $jobs): void {
        $record = $settle($reason);
        DB::table($tables->table('collaboration_commands'))->where('id', $record['id'])->update([
            'registered_at' => now()->subDays(2), 'replay_until' => now()->subDay(),
        ]);
        expect($jobs->findById($pending->id)?->state)->toBe(ExchangeJobState::PreviewReady)
            ->and(Artisan::call('vaulter-editor-pro-exchange:recover', ['--limit' => 1]))->toBe(0)
            ->and(Artisan::output())->toContain('Finalized 1 journal import');
        $job = $jobs->findById($pending->id);
        expect($job?->state)->toBe($reason === null ? ExchangeJobState::Applied : ExchangeJobState::Failed)
            ->and($job?->applyReceiptId)->toBe($record['receipt_id'])
            ->and($job?->errorCode)->toBe($reason === null ? null : 'apply_rejected')
            ->and($job?->diagnosticsReport['rejection_code'] ?? null)->toBe($reason);
    });

    expect($reservations->count($pending->documentId, 0))->toBe(0)
        ->and(DB::table($tables->table('document_suggestions'))->count())->toBe($reason === null ? 5 : 0)
        ->and(Artisan::call('vaulter-editor-pro-exchange:recover'))->toBe(0)
        ->and(Artisan::output())->toContain('Finalized 0 journal import');
})->with([null, 'edit_revoked']);

it('keeps expired running imports reserved, then surfaces rejection on status or apply', function (bool $expired, bool $retry): void {
    [$exchange, $pending, $actor, $settle] = pendingJournalImport();
    $tables = app(DatabaseOptions::class);
    $jobs = app(ExchangeJobRepository::class);
    $reservations = app(PendingSuggestionReservations::class);
    if ($expired) {
        DB::table($tables->table('collaboration_commands'))->where('command_id', 'apply-docx')->update([
            'registered_at' => now()->subDays(2), 'replay_until' => now()->subDay(),
        ]);
        expect($exchange->status($actor->resourceId, $pending->id)->job->state)->toBe(ExchangeJobState::PreviewReady)
            ->and($reservations->count($pending->documentId, 0))->toBe(5);
    }

    app(VaulterDatabase::class)->transaction(static function () use ($exchange, $pending, $actor, $settle, $retry, $jobs): void {
        $settle('precondition_failed');
        if ($retry) {
            expect(fn () => $exchange->apply($actor->resourceId, $pending->id, new ApplyExchangeImportInput('apply-docx')))
                ->toThrow(ExchangeException::class, 'precondition_failed');
        } else {
            expect($exchange->status($actor->resourceId, $pending->id)->job->state)->toBe(ExchangeJobState::Failed);
        }
        $failed = $jobs->findById($pending->id);
        expect($failed?->errorCode)->toBe('apply_rejected')
            ->and($failed?->diagnosticsReport['rejection_code'] ?? null)->toBe('precondition_failed')
            ->and($failed?->diagnosticsReport)->toHaveKey('source_head');
    });
    $row = DB::table($tables->table('document_exchange_jobs'))->where('id', $pending->id)->sole();
    expect($row->reserved_suggestions)->toBe(0)
        ->and($row->reservation_command_id)->toBeNull()
        ->and(DB::table($tables->table('document_suggestions'))->count())->toBe(0);
})->with([[false, false], [true, false], [true, true]]);

it('matches rejection events only to the reserved journal row', function (?string $key): void {
    [, $pending, $actor] = pendingJournalImport();
    $jobs = app(ExchangeJobRepository::class);
    $table = app(DatabaseOptions::class)->table('document_exchange_jobs');
    $rowId = Identity::stringify(DB::table($table)->where('id', $pending->id)->value('reservation_command_id'));
    $reject = static function (string $id) use ($actor, $pending, $key): void {
        app(VaulterDatabase::class)->transaction(static function () use ($id, $actor, $pending, $key): void {
            app(EventRecorder::class)->record(new CommandRejected($actor, $pending->documentId, $key, 'edit_revoked', 0, $id));
        });
    };
    $reject((string) Str::uuid());
    expect($jobs->findById($pending->id)?->state)->toBe(ExchangeJobState::PreviewReady);
    $reject($rowId);
    expect($jobs->findById($pending->id)?->errorCode)->toBe('apply_rejected')
        ->and(DB::table($table)->where('id', $pending->id)->value('reserved_suggestions'))->toBe(0);
})->with([null, 'apply-docx']);

it('uses the scoped settlement for keyless commits and expired status, and tolerates a missing reader', function (bool $legacy): void {
    [$exchange, $pending, $actor] = pendingJournalImport();
    $jobs = app(ExchangeJobRepository::class);
    $tables = app(DatabaseOptions::class);
    DB::table($tables->table('collaboration_commands'))->where('command_id', 'apply-docx')->update([
        'registered_at' => now()->subDays(2), 'replay_until' => now()->subDay(),
    ]);
    unset(app()[CommandSettlementReader::class]);
    expect(Artisan::call('vaulter-editor-pro-exchange:recover'))->toBe(0)
        ->and(Artisan::output())->toContain('Finalized 0 journal import')
        ->and($jobs->findById($pending->id)?->state)->toBe(ExchangeJobState::PreviewReady);

    $receipt = (string) Str::uuid();
    app()->instance(CommandSettlementReader::class, new readonly class($actor, $pending->documentId, $receipt) implements CommandSettlementReader
    {
        public function __construct(private CommandActor $expected, private string $document, private string $receipt) {}

        public function settlement(CommandActor $scope, string $key): ?array
        {
            if ($scope->subject !== $this->expected->subject || $scope->project !== $this->expected->project
                || $scope->resourceId !== $this->expected->resourceId || $key !== 'apply-docx') {
                return null;
            }

            return [
                'state' => 'committed', 'document_id' => $this->document, 'command_id' => $key,
                'generation' => 0, 'to_seq' => 9, 'receipt_id' => $this->receipt, 'rejection_code' => null,
            ];
        }
    });
    if ($legacy) {
        $publish = static function (string $id) use ($pending, $actor): void {
            app(VaulterDatabase::class)->transaction(static function () use ($id, $actor, $pending): void {
                app(EventRecorder::class)->record(new CommandCommitted($actor, $pending->documentId, $id, 0, 9));
            });
        };
        $publish((string) Str::uuid());
        expect($jobs->findById($pending->id)?->state)->toBe(ExchangeJobState::PreviewReady);
        $publish($receipt);
    } else {
        $exchange->status($actor->resourceId, $pending->id);
    }

    expect($jobs->findById($pending->id)?->applyReceiptId)->toBe($receipt)
        ->and(DB::table($tables->table('document_suggestions'))->where('base_position', 9)->count())->toBe(5);
})->with([true, false]);

it('ignores a keyed commit from a different command scope until its own receipt settles', function (bool $otherProject): void {
    [, $pending, $actor, $settle] = pendingJournalImport();
    $other = new CommandActor(
        $actor->principal, $actor->tenant,
        $otherProject ? 'other-project' : $actor->project,
        $otherProject ? $actor->subject : 'delegated-subject',
        $actor->driveId, $actor->resourceId,
    );
    app(VaulterDatabase::class)->transaction(static function () use ($other, $pending): void {
        app(EventRecorder::class)->record(new CommandCommitted($other, $pending->documentId, (string) Str::uuid(), 0, 7, 'apply-docx'));
    });
    $jobs = app(ExchangeJobRepository::class);
    expect($jobs->findById($pending->id)?->state)->toBe(ExchangeJobState::PreviewReady)
        ->and(app(PendingSuggestionReservations::class)->count($pending->documentId, 0))->toBe(5)
        ->and(DB::table(app(DatabaseOptions::class)->table('document_suggestions'))->count())->toBe(0);
    $receipt = $settle(null)['receipt_id'];
    expect($jobs->findById($pending->id)?->applyReceiptId)->toBe($receipt);
})->with([true, false]);

it('completes delayed jobs without replacing newer sections in the same generation', function (): void {
    [, $pending, , $settle] = pendingJournalImport();
    $tables = app(DatabaseOptions::class);
    $sections = DB::table($tables->table('document_sections'));
    $sections->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => app(ExchangeLookup::class)->normalizeTenantId(null),
        'document_id' => $pending->documentId, 'generation' => 0, 'source_position' => 10,
        'schema_version' => 1, 'sections_json' => '[{"header":"newer"}]',
    ]);
    $record = $settle(null);
    $row = DB::table($tables->table('document_exchange_jobs'))->where('id', $pending->id)->sole();
    expect($row->apply_receipt_id)->toBe($record['receipt_id'])
        ->and($row->reserved_suggestions)->toBe(0)
        ->and($row->reservation_command_id)->toBeNull()
        ->and($sections->value('source_position'))->toBe(10)
        ->and(json_decode(Identity::stringify($sections->value('sections_json')), true))->toBe([['header' => 'newer']])
        ->and(DB::table($tables->table('document_suggestions'))->count())->toBe(5);
});

it('preserves the typed author through a missed commit even for a lossy subject', function (string $id): void {
    [, $pending, $actor, $settle] = pendingJournalImport(discussions: true, userId: $id);
    app(VaulterDatabase::class)->transaction(static function () use ($pending, $actor, $settle, $id): void {
        $record = $settle(null);
        expect(app(FinalizeJournalImport::class)->recover(1))->toBe(1)
            ->and(app(ExchangeJobRepository::class)->findById($pending->id)?->applyReceiptId)->toBe($record['receipt_id'])
            ->and(DB::table(app(DatabaseOptions::class)->table('node_comments'))
                ->where('author_type', $actor->principal->type)->where('author_id', $id)->count())->toBe(5);
    });
})->with(['directory:1', str_repeat('𐐀', 60)]);

it('upgrades an existing pending import using the reserved command identity', function (): void {
    [, $pending, $actor, $settle] = pendingJournalImport(discussions: true, userId: 'directory:1');
    $tables = app(DatabaseOptions::class);
    $jobs = $tables->table('document_exchange_jobs');
    $schema = DB::connection()->getSchemaBuilder();
    $schema->table($jobs, static fn (Blueprint $table) => $table->dropIndex($jobs.'_journal'));
    $schema->dropColumns($jobs, ['actor_ref', 'journal_checks']);
    $migration = app(ExchangeSchema::class);
    $migration->addJournalRecoveryMetadata();
    $migration->addJournalRecoveryMetadata();
    expect($schema->hasIndex($jobs, $jobs.'_journal'))->toBeTrue()
        ->and(DB::table($jobs)->where('id', $pending->id)->value('journal_checks'))->toBe(0);
    $record = $settle(null);
    expect(app(ExchangeJobRepository::class)->findById($pending->id)?->applyReceiptId)->toBe($record['receipt_id'])
        ->and(DB::table($tables->table('node_comments'))->where('author_type', $actor->principal->type)
            ->where('author_id', 'directory:1')->count())->toBe(5);
});

it('resolves pre-reservation imports from the original scoped command', function (string $path): void {
    [$exchange, $pending, $actor, $settle] = pendingJournalImport(discussions: true, userId: 'directory:1');
    $tables = app(DatabaseOptions::class);
    DB::table($tables->table('document_exchange_jobs'))->where('id', $pending->id)
        ->update(['reservation_command_id' => null, 'actor_ref' => null]);
    app(VaulterDatabase::class)->transaction(static function () use ($path, $exchange, $pending, $actor, $settle, $tables): void {
        $record = $settle(null);
        $imports = app(FinalizeJournalImport::class);
        if ($path === 'unrelated') {
            DB::table($tables->table('collaboration_commands'))->where('id', $record['id'])->update(['proposal_id' => (string) Str::uuid()]);
            expect($imports->recover(1))->toBe(0)
                ->and(DB::table($tables->table('node_comments'))->count())->toBe(0);

            return;
        }
        if ($path === 'recover') {
            expect($imports->recover(1))->toBe(1);
        } elseif ($path === 'status') {
            $exchange->status($actor->resourceId, $pending->id);
        } else {
            $exchange->apply($actor->resourceId, $pending->id, new ApplyExchangeImportInput('apply-docx'));
        }
        expect(app(ExchangeJobRepository::class)->findById($pending->id)?->applyReceiptId)->toBe($record['receipt_id'])
            ->and(DB::table($tables->table('node_comments'))->where('author_type', $actor->principal->type)
                ->where('author_id', 'directory:1')->count())->toBe(5);
    });
})->with(['recover', 'status', 'apply', 'unrelated']);

it('applies the first generation transition to late discussions', function (bool $restore): void {
    config()->set('vaulter-documents.revisions.limit', 1);
    [, $pending, $actor, $settle] = pendingJournalImport(discussions: true);
    $tables = app(DatabaseOptions::class);
    app(VaulterDatabase::class)->transaction(static function () use ($settle, $pending, $tables, $actor, $restore): void {
        $settle(null);
        $drive = app(Vaulter::class)->findDriveById($actor->driveId) ?? throw new RuntimeException('Missing drive');
        $documents = app(DocumentsManager::class)->in($drive->actingAs(AccessTestHelpers::user()));
        $revision = $documents->snapshot($actor->resourceId, 'Before restore');
        if (! $restore) {
            DB::table($tables->table('documents'))->where('id', $pending->documentId)->update(['collab_epoch' => 1]);
        }
        $documents->restore($actor->resourceId, $revision);
        $documents->snapshot($actor->resourceId, 'Later');
        $documents->snapshot($actor->resourceId, 'Latest');
    });
    $anchors = DB::table($tables->table('document_comment_anchors'))->where('document_id', $pending->documentId)->where('generation', 0);
    expect(app(ExchangeJobRepository::class)->findById($pending->id)?->state)->toBe(ExchangeJobState::Applied)
        ->and(app(ExchangeJobRevisionProtection::class)->protectedRevisionIds($pending->documentId))->toBe([])
        ->and($anchors->orderBy('anchor_state')->pluck('anchor_state')->all())->toBe($restore
            ? ['detached', 'historical', 'historical']
            : ['detached', 'detached', 'detached'])
        ->and(DB::table($tables->table('node_comments'))->count())->toBe(5);
})->with([true, false]);

it('runs after-commit discovery and scheduled recovery lookups inside tenant transactions', function (bool $scheduled): void {
    [, $pending, , $settle] = pendingJournalImport();
    $tables = app(DatabaseOptions::class);
    $resolver = new MutableTenantResolver;
    $resolver->tenant = null;
    app()->instance(TenantResolver::class, $resolver);
    app()->instance(TenancyOptions::class, new TenancyOptions(false, $resolver::class, rls: true));
    $outside = [];
    $blobReads = 0;
    DB::listen(static function (QueryExecuted $query) use ($tables, &$outside, &$blobReads): void {
        if (str_contains($query->sql, $tables->table('blobs'))) {
            $blobReads++;
        } elseif (! str_contains($query->sql, $tables->table('document_exchange_jobs')) && ! str_contains($query->sql, $tables->table('documents'))) {
            return;
        }
        if ($query->connection->transactionLevel() === 0 || ($query->connection->getDriverName() === 'pgsql' && (
            in_array('read', get_class_methods(VaulterDatabase::class), true)
                ? $query->connection->scalar("SELECT current_setting('vaulter.central', true)") !== 'on'
                : $query->connection->scalar("SELECT current_setting('vaulter.tenant_id', true)") === null
        ))) {
            $outside[] = $query->sql;
        }
    });
    $record = $scheduled ? missedJournalCommit($settle) : $settle(null);
    if ($scheduled) {
        expect(app(FinalizeJournalImport::class)->recover(1))->toBe(1);
    }
    $receipt = app(VaulterDatabase::class)->transaction(static fn () => app(ExchangeJobRepository::class)->findById($pending->id)?->applyReceiptId);
    expect($receipt)->toBe($record['receipt_id'])
        ->and($blobReads)->toBeGreaterThan(0)
        ->and($outside)->toBe([]);
})->with([true, false]);

it('purges only expired rejected journal pins if the user can no longer be resolved', function (): void {
    [, $running] = pendingJournalImport();
    [, $committed, , $commit] = pendingJournalImport();
    [, $rejected, , $reject] = pendingJournalImport();
    app(VaulterDatabase::class)->transaction(static function () use ($running, $committed, $commit, $rejected, $reject): void {
        $commit(null);
        $reject('edit_revoked');
        app()->instance(HostUserResolver::class, new class implements HostUserResolver
        {
            public function find(ActorRef $principal): ?Authorizable
            {
                return null;
            }
        });
        $jobs = app(ExchangeJobRepository::class);
        $pins = app(BlobPins::class);
        expect($jobs->purgeExpired(86400))->toBe(0);
        DB::table(app(DatabaseOptions::class)->table('document_exchange_jobs'))->update(['updated_at' => now()->subDays(30)]);
        expect(Artisan::call('vaulter-editor-pro-exchange:recover'))->toBe(0)
            ->and($jobs->findById($rejected->id))->toBeNull()
            ->and($jobs->findById($running->id)?->state)->toBe(ExchangeJobState::PreviewReady)
            ->and($jobs->findById($committed->id)?->state)->toBe(ExchangeJobState::PreviewReady)
            ->and($pins->countByOwner()[ExchangeJobRepository::SOURCE_PIN_OWNER] ?? 0)->toBe(2)
            ->and($pins->countByOwner()[ExchangeJobRepository::OUTPUT_PIN_OWNER] ?? 0)->toBe(2);
    });
});

it('isolates an unavailable document binding and recovers the next import', function (): void {
    [$exchange, $unavailable, $actor] = pendingJournalImport();
    [, $pending, , $settle] = pendingJournalImport();
    $tables = app(DatabaseOptions::class);
    DB::table($tables->table('documents'))->where('id', $unavailable->documentId)->update(['write_mode' => 'snapshot']);
    DB::table($tables->table('document_sync_states'))->where('document_id', $unavailable->documentId)->delete();
    expect($exchange->status($actor->resourceId, $unavailable->id)->job->state)->toBe(ExchangeJobState::PreviewReady);
    app(VaulterDatabase::class)->transaction(static function () use ($pending, $settle, $unavailable): void {
        $record = $settle(null);
        $jobs = app(ExchangeJobRepository::class);
        expect(Artisan::call('vaulter-editor-pro-exchange:recover'))->toBe(0)
            ->and($jobs->findById($pending->id)?->applyReceiptId)->toBe($record['receipt_id'])
            ->and($jobs->findById($unavailable->id)?->state)->toBe(ExchangeJobState::PreviewReady);
    });
});

it('keeps an unreadable preview pinned while recovering later jobs and purging expired ones', function (): void {
    [, $broken, , $first] = pendingJournalImport();
    [, $next, , $second] = pendingJournalImport(discussions: true);
    [, $expired, , $reject] = pendingJournalImport();
    $reject('edit_revoked');
    DB::table(app(DatabaseOptions::class)->table('document_exchange_jobs'))->where('id', $expired->id)
        ->update(['updated_at' => now()->subDays(30)]);
    missedJournalCommit($first);
    missedJournalCommit($second);
    $store = app(BlobStore::class);
    $blobs = Mockery::mock(BlobStore::class);
    $blobs->shouldReceive('read')->once()->with($broken->outputBlobId)->andThrow(new RuntimeException('S3 read failed'));
    $blobs->shouldReceive('read')->once()->with($next->outputBlobId)->andReturnUsing($store->read(...));
    app()->instance(BlobStore::class, $blobs);
    $jobs = app(ExchangeJobRepository::class);
    expect(Artisan::call('vaulter-editor-pro-exchange:recover'))->toBe(0)
        ->and(Artisan::output())->toContain('Finalized 1 journal import', 'Swept')
        ->and($jobs->findById($broken->id)?->state)->toBe(ExchangeJobState::PreviewReady)
        ->and(app(PendingSuggestionReservations::class)->count($broken->documentId, 0))->toBe(5)
        ->and($jobs->findById($next->id)?->state)->toBe(ExchangeJobState::Applied)
        ->and($jobs->findById($expired->id))->toBeNull()
        ->and(app(BlobPins::class)->countByOwner()[ExchangeJobRepository::OUTPUT_PIN_OWNER] ?? 0)->toBe(2);
    app()->instance(BlobStore::class, $store);
    expect(app(FinalizeJournalImport::class)->recover(1))->toBe(1);
});

it('checks running imports without fetching their diagnostics reports', function (): void {
    pendingJournalImport();
    pendingJournalImport();
    $table = app(DatabaseOptions::class)->table('document_exchange_jobs');
    $reads = [];
    DB::listen(static function (QueryExecuted $query) use ($table, &$reads): void {
        if (str_starts_with($query->sql, 'select') && str_contains($query->sql, $table)) {
            $reads[] = $query->sql;
        }
    });
    expect(app(FinalizeJournalImport::class)->recover(2))->toBe(0)
        ->and($reads)->not->toBeEmpty();
    foreach ($reads as $sql) {
        expect($sql)->not->toContain('*');
        expect($sql)->not->toContain('diagnostics_report');
    }
});

it('bounds recovery attempts and rotates past running commands across invocations', function (): void {
    [, , $first] = pendingJournalImport();
    [, , $second] = pendingJournalImport();
    [, $last, $third, $settle] = pendingJournalImport();
    $reader = new class(app(CommandJournal::class)) implements CommandSettlementReader
    {
        /** @var list<string> */
        public array $attempts = [];

        public function __construct(private readonly CommandSettlementReader $reader) {}

        public function settlement(CommandActor $scope, string $key): ?array
        {
            $this->attempts[] = $scope->resourceId;

            return $this->reader->settlement($scope, $key);
        }
    };
    app()->instance(CommandSettlementReader::class, $reader);
    app(VaulterDatabase::class)->transaction(static function () use ($reader, $first, $second, $last, $third, $settle): void {
        $record = $settle(null);
        foreach ([$first, $second, $third] as $actor) {
            $reader->attempts = [];
            expect(Artisan::call('vaulter-editor-pro-exchange:recover', ['--limit' => 1]))->toBe(0)
                ->and($reader->attempts)->toBe([$actor->resourceId]);
        }
        expect(app(ExchangeJobRepository::class)->findById($last->id)?->applyReceiptId)->toBe($record['receipt_id']);
    });
});

it('returns stale preview when a rejection wins between the initial apply lookup and job lock', function (): void {
    [$exchange, $pending, $actor, $settle] = pendingJournalImport();
    $jobs = app(DatabaseOptions::class)->table('document_exchange_jobs');
    $interleaved = false;
    DB::listen(static function (QueryExecuted $query) use (&$interleaved, $jobs, $settle): void {
        if (! $interleaved && str_contains($query->sql, $jobs) && str_contains($query->sql, 'effective_subject')) {
            $interleaved = true;
            $settle('precondition_failed');
        }
    });
    expect(fn () => $exchange->apply($actor->resourceId, $pending->id, new ApplyExchangeImportInput('apply-docx')))
        ->toThrow(static function (ExchangeException $error): void {
            expect($error->problemCode())->toBe('exchange_stale_preview')
                ->and($error->getMessage())->toContain('precondition_failed');
        });
    expect($interleaved)->toBeTrue();
});

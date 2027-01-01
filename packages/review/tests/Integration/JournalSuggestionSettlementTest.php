<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Vaulter\Collaboration\Contracts\CommandSettlementReader;
use Vaulter\Collaboration\Contracts\HostUserResolver;
use Vaulter\Collaboration\Persistence\CommandActor;
use Vaulter\Collaboration\Persistence\CommandCommitted;
use Vaulter\Collaboration\Persistence\CommandJournal;
use Vaulter\Collaboration\Persistence\CommandRejected;
use Vaulter\Collaboration\Persistence\UpdateEnvelope;
use Vaulter\Collaboration\Persistence\UpdateLog;
use Vaulter\Collaboration\RoomOwnership;
use Vaulter\Collaboration\Testing\Fixtures\FakeHostUserResolver;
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
use Vaulter\EditorPro\Review\Data\TextSuggestion;
use Vaulter\EditorPro\Review\Data\TextSuggestionInput;
use Vaulter\EditorPro\Review\Enums\ReviewEventType;
use Vaulter\EditorPro\Review\Operations\FinalizeJournalSuggestions;
use Vaulter\EditorPro\Review\Operations\SuggestionOperations;
use Vaulter\EditorPro\Review\Repositories\ReviewLookup;
use Vaulter\EditorPro\Review\Repositories\SuggestionRepository;
use Vaulter\EditorPro\Review\ReviewManager;
use Vaulter\Events\EventRecorder;
use Vaulter\Exceptions\Database\ConcurrentUpdateException;
use Vaulter\Support\Identity;
use Vaulter\Tenancy\RestoreTenantContext;
use Vaulter\Testing\Tenancy\MutableTenantResolver;
use Vaulter\ValueObjects\Access\Actor;

function journalDecisions(): Builder
{
    return DB::table(app(DatabaseOptions::class)->table('outbox'))->where('type', ReviewEventType::SuggestionDecided->value);
}

/** @return array{SuggestionOperations, SuggestionOperations, CommandActor, string, Closure(): void} */
function journalReviewRoom(): array
{
    $storage = AccessTestHelpers::storage();
    $root = $storage->rootNode ?? throw new RuntimeException('Missing root');
    AccessTestHelpers::grant($root, RoleRegistry::OWNER);
    $grant = AccessTestHelpers::grant($root, RoleRegistry::WRITER, subjectId: 2);
    $writer = AccessTestHelpers::user(2);
    $drive = app(Vaulter::class)->drive($storage)->actingAs(AccessTestHelpers::user());
    $node = app(DocumentsManager::class)->in($drive)->create('Journal review', 'vaulter/rich-text', [
        'type' => 'doc',
        'content' => [['type' => 'paragraph', 'attrs' => ['blockId' => 'settlement'], 'content' => [['type' => 'text', 'text' => 'abcdefghij']]]],
    ]);
    $owner = (string) Str::uuid();
    $actor = app(VaulterDatabase::class)->transaction(static function () use ($node, $owner, $writer): CommandActor {
        DB::table(app(DatabaseOptions::class)->table('documents'))->where('node_id', $node->id)->update(['write_mode' => 'journal']);
        $doc = app(CollaborativeState::class)->lock($node->id);
        app(RoomOwnership::class)->selectProfile($doc, strict: true);
        app(RoomOwnership::class)->acquire($doc, $owner);
        $ref = Actor::user($writer)->ref();

        return new CommandActor($ref, $doc->tenantId, 'drive:'.$doc->driveId, $ref->type.':2', $doc->driveId, $doc->nodeId);
    });

    $review = app(ReviewManager::class)->suggestions($drive);
    $decider = app(ReviewManager::class)->suggestions(app(Vaulter::class)->drive($storage)->actingAs($writer)->withCorrelationId('review-request'));

    $revoke = static function () use ($drive, $root, $grant): void {
        $drive->access()->revoke($root->id, $grant->id);
    };

    return [$review, $decider, $actor, $owner, $revoke];
}

/** @return array{SuggestionOperations, CommandActor, TextSuggestion, Closure(?string): string, Closure(): void} */
function pendingJournalDecision(bool $group = false): array
{
    [$review, $decider, $actor, $owner, $revoke] = journalReviewRoom();
    $nodeId = $actor->resourceId;
    $groupId = (string) Str::uuid7();
    $draft = static fn (int $offset): TextSuggestion => $review->save($nodeId, new TextSuggestionInput(
        (string) Str::uuid7(), $groupId, 0, 0, 2, 'settlement', $offset, $offset + 1, $offset === 0 ? 'a' : 'b', 'X',
    ));
    $first = $draft(0);
    if ($group) {
        $second = $draft(1);
        $decider->acceptGroup($nodeId, $groupId, 0, [$first->id => $first->version, $second->id => $second->version], 'decide');
    } else {
        $decider->reject($nodeId, $first->id, 0, $first->version, 'decide');
    }

    $journal = app(CommandJournal::class);
    $record = $journal->status($actor, 'decide') ?? throw new RuntimeException('Missing command');
    $settle = static fn (?string $reason): string => Identity::stringify($journal->settle(
        Identity::stringify($record['id']), $owner, 1, 0, 0, Identity::stringify($record['fingerprint']), [], [], $reason,
    )['receipt_id']);

    return [$review, $actor, $first, $settle, $revoke];
}

/** @param Closure(?string): string $settle */
function missedReviewCommit(Closure $settle): string
{
    $reader = app(CommandSettlementReader::class);
    unset(app()[CommandSettlementReader::class]);
    try {
        return $settle(null);
    } finally {
        app()->instance(CommandSettlementReader::class, $reader);
    }
}

it('rebases through a missed earlier commit before applying the next callback', function (): void {
    [$review, $decider, $actor, $owner] = journalReviewRoom();
    $node = $actor->resourceId;
    $update = static fn (string $text, ?int $seed = null): UpdateEnvelope => new UpdateEnvelope(
        0, (string) Str::uuid(), $text, hash('sha256', $text), 'server', $seed,
    );
    app(UpdateLog::class)->appendFenced($node, $update('seed', 1), $owner, 1, 0, static fn (): null => null);
    $draft = static fn (int $offset, string $before): TextSuggestion => $review->save($node, new TextSuggestionInput(
        (string) Str::uuid7(), (string) Str::uuid7(), 0, 1, 2, 'settlement', $offset, $offset + strlen($before), $before, 'X',
    ));
    // Deliberately put the suggestion IDs in the opposite order to the journal.
    $second = $draft(3, 'defg');
    $first = $draft(0, 'ab');
    $open = $draft(8, 'i');
    $review->accept($node, $first->id, 0, $first->version, 'first');
    $decider->accept($node, $second->id, 0, $second->version, 'second');

    $journal = app(CommandJournal::class);
    $commit = static function (int $base) use ($journal, $node, $owner, $update): string {
        $next = app(VaulterDatabase::class)->transaction(static fn (): ?array => $journal->next(app(CollaborativeState::class)->lock($node)))
            ?? throw new RuntimeException('Missing command');

        return Identity::stringify($journal->settle(
            Identity::stringify($next['id']), $owner, 1, 0, $base, Identity::stringify($next['fingerprint']), [$update('update-'.$base)], [],
        )['receipt_id']);
    };
    missedReviewCommit(static fn (?string $reason): string => $commit(1));
    expect(journalDecisions()->count())->toBe(0);
    $commit(2);
    expect(journalDecisions()->count())->toBe(2);
    $row = $review->find($node, $open->id);
    expect([$row->basePosition, $row->from, $row->to])->toBe([3, 4, 5])
        ->and($review->find($node, $second->id)->from)->toBe(2)
        ->and(journalDecisions()->count())->toBe(2);
});

it('preserves attribution when recovering a group after the decider loses access', function (bool $poll, bool $deleted): void {
    [$review, $actor, , $settle, $revoke] = pendingJournalDecision(group: true);
    $receipt = missedReviewCommit($settle);
    $recovery = app(FinalizeJournalSuggestions::class);
    if ($deleted) {
        app()->instance(HostUserResolver::class, new FakeHostUserResolver([1, 2], $actor->principal->type));
        expect($recovery->recover(1))->toBe(0);
        app()->instance(HostUserResolver::class, new FakeHostUserResolver([2], $actor->principal->type));
    } else {
        $revoke();
    }
    if (! $poll) {
        expect($recovery->recover(1))->toBe(1);
    }
    foreach ($review->list($actor->resourceId) as $row) {
        expect($row->state)->toBe('accepted')->and($row->receiptId)->toBe($receipt)
            ->and($row->decidedBySubject)->toBe($actor->subject);
    }
    expect(journalDecisions()->count())->toBe(1)
        ->and(journalDecisions()->value('payload->actor->id'))->toBe('2')
        ->and(journalDecisions()->value('payload->correlation_id'))->toBe('review-request');
})->with(['viewer' => true, 'system' => false])->with(['deleted' => true, 'revoked' => false]);

it('releases a command rejected by restore in its original generation only', function (bool $poll, bool $journal): void {
    [$review, $actor, $draft] = pendingJournalDecision();
    $drive = app(Vaulter::class)->findDriveById($actor->driveId) ?? throw new RuntimeException('Missing drive');
    $documents = app(DocumentsManager::class)->in($drive->actingAs(AccessTestHelpers::user()));
    $node = $actor->resourceId;
    $revision = $journal ? $documents->snapshot($node, 'Journal revision') : $documents->revisions($node)->items[0];
    $restored = $documents->restore($node, $revision);
    $current = $review->save($node, new TextSuggestionInput(
        (string) Str::uuid7(), (string) Str::uuid7(), 1, $restored->stateVersion, 2, 'settlement', 1, 2, 'b', 'Y',
    ));
    $rows = DB::table(app(DatabaseOptions::class)->table('document_suggestions'))->where('id', $draft->id);
    expect($rows->value('provenance_json->pending_journal->command_id'))->toBe('decide');
    if (! $poll) {
        expect(app(FinalizeJournalSuggestions::class)->recover(1))->toBe(1);
    }
    [$fresh, $stale] = $review->list($node, includeStaleGenerations: true);
    expect($fresh)->toEqual($current)
        ->and($stale->generationChanged)->toBeTrue()->and($stale->isPendingJournal())->toBeFalse()
        ->and($rows->value('provenance_json->last_journal_rejection'))->toBe('generation_changed')
        ->and(journalDecisions()->count())->toBe(0)
        ->and($review->reject($node, $draft->id, 0, $stale->version)->state)->toBe('rejected');
})->with(['viewer' => true, 'system' => false])->with(['journal' => true, 'snapshot' => false]);

it('retries the outer transaction when a nested settlement lookup fails concurrently', function (bool $deadlock): void {
    [$review, $actor, , $settle] = pendingJournalDecision();
    missedReviewCommit($settle);
    $reader = new class(app(CommandSettlementReader::class), $deadlock) implements CommandSettlementReader
    {
        public int $calls = 0;

        public function __construct(private readonly CommandSettlementReader $reader, private readonly bool $deadlock) {}

        public function settlement(CommandActor $scope, string $key): ?array
        {
            if (++$this->calls === 1) {
                app(VaulterDatabase::class)->transaction(fn (): never => throw $this->deadlock
                    ? new PDOException('deadlock detected', 40001)
                    : new ConcurrentUpdateException);
            }

            return $this->reader->settlement($scope, $key);
        }
    };
    app()->instance(CommandSettlementReader::class, $reader);
    expect($review->list($actor->resourceId)[0]->state)->toBe('rejected')
        ->and($reader->calls)->toBe(2)
        ->and(journalDecisions()->count())->toBe(1);
})->with([true, false]);

it('aborts an enclosing save on a non-retryable transaction failure during settlement', function (): void {
    [$review, $actor] = pendingJournalDecision();
    app()->instance(CommandSettlementReader::class, new class implements CommandSettlementReader
    {
        public function settlement(CommandActor $scope, string $key): ?array
        {
            throw new PDOException('There is no active transaction');
        }
    });
    $draft = new TextSuggestionInput(
        (string) Str::uuid7(), (string) Str::uuid7(), 0, 0, 2, 'settlement', 1, 2, 'b', 'Y',
    );
    expect(fn () => $review->save($actor->resourceId, $draft))->toThrow(PDOException::class)
        ->and(DB::table(app(DatabaseOptions::class)->table('document_suggestions'))->where('id', $draft->id)->exists())->toBeFalse();
});

it('releases an expired rejection only after confirming terminal state, allowing a fresh decision', function (bool $revoked): void {
    [$review, $actor, $draft, $settle] = pendingJournalDecision();
    $tables = app(DatabaseOptions::class);
    DB::table($tables->table('collaboration_commands'))->where('command_id', 'decide')->update([
        'registered_at' => now()->subDays(2), 'replay_until' => now()->subDay(),
    ]);
    expect($review->list($actor->resourceId)[0]->isPendingJournal())->toBeTrue()
        ->and(app(FinalizeJournalSuggestions::class)->recover(1))->toBe(0);

    if ($revoked) {
        app()->instance(HostUserResolver::class, new FakeHostUserResolver([2], $actor->principal->type));
    }

    // Poll before the after-commit sink runs, as on a deployment with a missed rejection event.
    app(VaulterDatabase::class)->transaction(static function () use ($settle, $review, $actor): void {
        $settle('schema_changed');
        $reader = app(CommandSettlementReader::class);
        unset(app()[CommandSettlementReader::class]);
        expect($review->list($actor->resourceId)[0]->isPendingJournal())->toBeTrue();
        app()->instance(CommandSettlementReader::class, $reader);
        expect($review->list($actor->resourceId)[0]->isPendingJournal())->toBeFalse();
    });

    $row = $review->list($actor->resourceId)[0];
    $provenance = SuggestionRepository::provenance(DB::table($tables->table('document_suggestions'))->where('id', $draft->id)->value('provenance_json'));
    expect($row->state)->toBe('open')->and($row->version)->toBe($draft->version + 2)
        ->and($provenance)->not->toHaveKey('pending_journal')
        ->and($provenance['last_journal_rejection'] ?? null)->toBe('key_expired')
        ->and(journalDecisions()->count())->toBe(0)
        ->and($review->reject($actor->resourceId, $row->id, 0, $row->version, 'retry')->isPendingJournal())->toBeTrue();
})->with([false, true]);

it('emits one decision per committed group after commit without polling or an HTTP actor', function (bool $legacy): void {
    [$review, $actor, $first, $settle] = pendingJournalDecision(group: true);
    $rows = DB::table(app(DatabaseOptions::class)->table('document_suggestions'))->orderBy('id');
    if ($legacy) {
        foreach ($rows->get(['id', 'provenance_json']) as $row) {
            $provenance = SuggestionRepository::provenance($row->provenance_json);
            $pending = $provenance['pending_journal'] ?? null;
            if (! is_array($pending)) {
                throw new RuntimeException('Missing pending decision');
            }
            unset($pending['principal_id'], $pending['group_id'], $pending['correlation_id']);
            $provenance['pending_journal'] = $pending;
            (clone $rows)->where('id', $row->id)->update(['provenance_json' => SuggestionRepository::encodeProvenance($provenance)]);
        }
    }
    $db = app(VaulterDatabase::class);
    $receipt = $db->transaction(static function () use ($settle, $rows): string {
        $receipt = $settle(null);
        expect($rows->pluck('state')->all())->toBe(['open', 'open'])->and(journalDecisions()->count())->toBe(0);

        return $receipt;
    });
    expect($rows->pluck('receipt_id')->all())->toBe([$receipt, $receipt]);
    $body = json_decode(Identity::stringify(journalDecisions()->value('payload')), true, flags: JSON_THROW_ON_ERROR);
    expect($body)->toMatchArray([
        'actor' => ['type' => $actor->principal->type, 'id' => '2'],
        'subject' => ['type' => 'node', 'id' => $actor->resourceId],
        'drive_id' => $actor->driveId, 'correlation_id' => $legacy ? $receipt : 'review-request',
        'data' => ['decision' => 'accepted', 'generation' => 0, 'suggestion_ids' => $rows->pluck('id')->all(), 'group_id' => $first->groupId],
    ]);
    $db->transaction(static function () use ($actor, $first, $receipt): void {
        app(EventRecorder::class)->record(new CommandCommitted($actor, $first->documentId, $receipt, 0, 0, 'decide'));
    });
    expect($review->list($actor->resourceId))->toHaveCount(2)->and(journalDecisions()->count())->toBe(1);
})->with([false, true]);

it('uses the original decider for a missed commit recovered by another viewer or a keyless event', function (bool $poll): void {
    [$review, $actor, $draft, $settle] = pendingJournalDecision();
    $receipt = missedReviewCommit($settle);
    $publish = static function (string $receipt) use ($actor, $draft): void {
        app(VaulterDatabase::class)->transaction(static function () use ($actor, $draft, $receipt): void {
            app(EventRecorder::class)->record(new CommandCommitted($actor, $draft->documentId, $receipt, 0, 0));
        });
    };
    $publish((string) Str::uuid());
    expect(journalDecisions()->count())->toBe(0);

    if ($poll) {
        expect($review->list($actor->resourceId)[0]->state)->toBe('rejected');
    } else {
        $publish($receipt);
    }
    expect(journalDecisions()->count())->toBe(1)
        ->and(journalDecisions()->value('payload->actor->id'))->toBe('2')
        ->and(journalDecisions()->value('payload->data->decision'))->toBe('rejected')
        ->and(journalDecisions()->value('payload->data->group_id'))->toBeNull();
})->with([true, false]);

it('matches a rejection to the reserved row and leaves the suggestion open without a decision event', function (): void {
    [, $actor, $draft, $settle] = pendingJournalDecision();
    $rows = DB::table(app(DatabaseOptions::class)->table('document_suggestions'))->where('id', $draft->id);
    app(VaulterDatabase::class)->transaction(static function () use ($actor, $draft): void {
        app(EventRecorder::class)->record(new CommandRejected($actor, $draft->documentId, 'decide', 'edit_revoked', 0, (string) Str::uuid()));
    });
    expect($rows->value('provenance_json->pending_journal->command_id'))->toBe('decide');
    $settle('edit_revoked');
    expect($rows->value('state'))->toBe('open')
        ->and($rows->value('provenance_json->pending_journal'))->toBeNull()
        ->and($rows->value('provenance_json->last_journal_rejection'))->toBe('edit_revoked')
        ->and(journalDecisions()->count())->toBe(0);
});

it('restores strict tenant scope for recovery without shadowing a host or losing a real nil key', function (): void {
    $tenant = (string) app(ReviewLookup::class)->normalizeTenantId(null);
    $resolver = new MutableTenantResolver;
    $resolver->tenant = $tenant;
    app()->instance(TenantResolver::class, $resolver);
    app()->instance(TenancyOptions::class, new TenancyOptions(true, $resolver::class));
    [, $actor, , $settle] = pendingJournalDecision();
    expect($actor->tenant)->toBe($tenant);
    missedReviewCommit($settle);

    $host = new class implements HostTenantResolver
    {
        public ?string $tenant = null;

        public function current(): ?string
        {
            return $this->tenant;
        }
    };
    app()->instance(TenantResolver::class, $host);
    app()->instance(TenancyOptions::class, new TenancyOptions(true, $host::class));
    foreach ([null, '43'] as $active) {
        $host->tenant = $active;
        expect(app(FinalizeJournalSuggestions::class)->recover(1))->toBe(0)
            ->and(app(TenantResolver::class))->toBe($host);
    }

    $resolver->tenant = null;
    app()->instance(TenantResolver::class, $resolver);
    app()->instance(TenancyOptions::class, new TenancyOptions(true, $resolver::class, rls: true));
    $commands = app(DatabaseOptions::class)->table('collaboration_commands');
    $scopes = [];
    DB::listen(static function (QueryExecuted $query) use ($commands, &$scopes): void {
        if (str_contains($query->sql, $commands)) {
            $scopes[] = [app(TenantResolver::class)->current(), RestoreTenantContext::current()];
        }
    });
    expect(Artisan::call('vaulter-editor-pro-review:recover'))->toBe(0)
        ->and(Artisan::output())->toContain('Finalized 1 journal decision')
        ->and($scopes)->not->toBeEmpty();
    foreach ($scopes as $scope) {
        expect($scope)->toBe([$tenant, $tenant]);
    }
    expect(app(TenantResolver::class))->toBe($resolver)->and($resolver->current())->toBeNull()
        ->and(RestoreTenantContext::current())->toBeNull()
        ->and(Identity::stringify(journalDecisions()->value('tenant_id')))->toBe($tenant);
    MutableTenantResolver::clearFixtureStamps();
});

it('isolates an unavailable settlement and checks running commands without loading suggestion payloads', function (): void {
    [, $unavailable] = pendingJournalDecision();
    pendingJournalDecision();
    [, , $draft, $settle] = pendingJournalDecision();
    missedReviewCommit($settle);
    $reader = new readonly class(app(CommandSettlementReader::class), $unavailable) implements CommandSettlementReader
    {
        public function __construct(private CommandSettlementReader $reader, private CommandActor $unavailable) {}

        public function settlement(CommandActor $scope, string $key): ?array
        {
            if ($scope->resourceId === $this->unavailable->resourceId) {
                throw new RuntimeException('Settlement temporarily unavailable');
            }

            return $this->reader->settlement($scope, $key);
        }
    };
    app()->instance(CommandSettlementReader::class, $reader);
    $table = app(DatabaseOptions::class)->table('document_suggestions');
    $reads = [];
    DB::listen(static function (QueryExecuted $query) use ($table, &$reads): void {
        if (str_contains($query->sql, $table) && preg_match('/select (?:\\*|.*payload)/i', $query->sql) === 1) {
            $reads[] = $query->sql;
        }
    });
    expect(app(FinalizeJournalSuggestions::class)->recover(3))->toBe(1)
        ->and($reads)->toHaveCount(1)
        ->and(DB::table($table)->where('id', $draft->id)->value('state'))->toBe('rejected')
        ->and(journalDecisions()->count())->toBe(1);
});

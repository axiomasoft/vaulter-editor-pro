<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Documents\Exceptions\DocumentRevisionNotFoundException;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Review\Data\BindRevisionApprovalInput;
use Vaulter\EditorPro\Review\Data\RecordApprovalOutcomeInput;
use Vaulter\EditorPro\Review\Enums\ApprovalState;
use Vaulter\EditorPro\Review\Enums\ReviewEventType;
use Vaulter\EditorPro\Review\ReviewManager;
use Vaulter\EditorPro\Review\Tests\WithApprovalHttp;
use Vaulter\Testing\Concurrency\ForkRace;

uses(WithApprovalHttp::class);

it('serializes an expiring assignment against pruning the same checkpoint', function (): void {
    ForkRace::skipUnlessSupported($this);
    config()->set('vaulter-documents.revisions.limit', 1);
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);
    $drive = app(Vaulter::class)->drive($storage)->actingAs(AccessTestHelpers::user(1));
    $docs = app(DocumentsManager::class)->in($drive);
    $node = $docs->create('Retention race');
    $revision = $docs->snapshot($node, 'Race');
    $docs->snapshot($node, 'Head');
    $port = app(ReviewManager::class)->approvals($drive);
    $results = ForkRace::run([
        static function () use ($node, $revision, $port): string {
            try {
                return $port->bind($node, $revision, new BindRevisionApprovalInput(
                    'workflows', 'race', 'user:1', retainUntil: new DateTimeImmutable('+1 hour'),
                ))->id;
            } catch (DocumentRevisionNotFoundException) {
                return 'pruned';
            }
        },
        static function () use ($node, $docs): string {
            return $docs->snapshot($node, 'Triggers prune')->id;
        },
    ]);
    expect(array_column($results, 'message'))->toBe([null, null]);
    $outcome = $results[0]->value;
    $holds = app(ReviewManager::class)->holds($drive)->list($node);
    if ($outcome === 'pruned') {
        expect($holds)->toBe([])->and($port->list($node))->toBe([]);
        expect(fn () => $docs->content($node, $revision))->toThrow(DocumentRevisionNotFoundException::class);

        return;
    }
    expect($docs->content($node, $revision)->revision?->id)->toBe($revision->id)
        ->and($port->list($node)[0]->id)->toBe($outcome)
        ->and($holds[0]->id)->toBe($port->list($node)[0]->holdId);
})->group('engine:pgsql');

it('accepts one of two concurrent outcomes and lets the other window read the decision', function (): void {
    ForkRace::skipUnlessSupported($this);
    $owner = AccessTestHelpers::user(1);
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);
    $drive = app(Vaulter::class)->drive($storage)->actingAs($owner);
    $docs = app(DocumentsManager::class)->in($drive);
    $node = $docs->create('Approval race');
    $revision = $docs->snapshot($node, 'For review');
    $port = app(ReviewManager::class)->approvals($drive);
    $approval = app(ReviewManager::class)->approvals(app(Vaulter::class)->drive($storage)->asSystem('workflow'))->bind($node, $revision, new BindRevisionApprovalInput('workflows', 'task-8', $owner->getMorphClass().':1'));
    $url = "api/vaulter/v1/review/documents/{$node->id}/approvals";
    $this->actingAs($owner);

    $tasks = [];
    foreach (['approved', 'rejected'] as $state) {
        $tasks[] = function () use ($url, $approval, $state): array {
            $response = $this->postJson("{$url}/{$approval->id}/outcome", [
                'state' => $state,
                'source_version' => 2,
                'event_hash' => hash('sha256', 'task-8:2:'.$state),
            ], ['Idempotency-Key' => 'delivery-'.$state]);
            $current = $this->getJson($url)->assertOk()->assertJsonCount(1, 'data');

            return [
                'status' => $response->status(),
                'result' => $response->json('data.state') ?? $response->json('code'),
                'current' => $current->json('data.0.state'),
            ];
        };
    }

    $results = ForkRace::run($tasks);
    $current = $port->findByExternal($node, 'workflows', 'task-8');
    expect(array_column($results, 'message'))->toBe([null, null])
        ->and($current->id)->toBe($approval->id)
        ->and($current->sourceVersion)->toBe(2)
        ->and($current->state->value)->toBeIn(['approved', 'rejected']);
    $values = array_column($results, 'value');
    expect(array_column($values, 'status'))->toEqualCanonicalizing([200, 409])
        ->and(array_column($values, 'result'))->toEqualCanonicalizing([$current->state->value, 'revision_approval_conflict'])
        ->and(array_column($values, 'current'))->toBe([$current->state->value, $current->state->value])
        ->and(DB::table(app(DatabaseOptions::class)->table('outbox'))->where('type', ReviewEventType::ApprovalDecided->value)->count())->toBe(1);
})->group('engine:pgsql');

it('arbitrates votes at the workflow owner and projects only its committed result on retry', function (): void {
    ForkRace::skipUnlessSupported($this);
    $owner = AccessTestHelpers::user(1);
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);
    $drive = app(Vaulter::class)->drive($storage)->actingAs($owner);
    $docs = app(DocumentsManager::class)->in($drive);
    $node = $docs->create('Host vote');
    $revision = $docs->snapshot($node, 'For review');
    $port = app(ReviewManager::class)->approvals($drive);
    $binding = $port->bind($node, $revision, new BindRevisionApprovalInput('workflows', 'slot-9', 'user:1'));
    $this->actingAs($owner);

    // One tenant, one assignment. This fixture models the host's decision store,
    // independent of Review. Only the worker below can project the winner.
    Schema::create('fixture_workflow_votes', static function (Blueprint $table): void {
        $table->string('slot')->primary();
        $table->string('digest');
        $table->string('assignee');
        $table->integer('version');
        $table->string('state');
    });
    try {
        DB::table('fixture_workflow_votes')->insert([
            'slot' => $binding->externalAssignmentId, 'digest' => $binding->snapshotDigest,
            'assignee' => $binding->assigneeSubject, 'version' => 1, 'state' => 'pending',
        ]);
        $assignment = static fn () => DB::table('fixture_workflow_votes')
            ->where('slot', 'slot-9')->where('assignee', 'user:'.auth()->id())->where('digest', $binding->snapshotDigest);
        $url = '/host/approvals/slot-9';
        Route::get($url, static fn () => $assignment()->firstOrFail(['state', 'version']));
        Route::post($url, static function () use ($assignment) {
            $input = request()->validate(['state' => 'required|in:approved,rejected', 'version' => 'required|integer']);
            $won = $assignment()->where('version', $input['version'])->where('state', 'pending')
                ->update(['state' => $input['state'], 'version' => DB::raw('version + 1')]);

            return $won === 1 ? response()->noContent() : response()->json(['code' => 'approval_slot_escalated'], 409);
        });

        $tasks = [];
        foreach (['approved', 'rejected'] as $state) {
            $tasks[] = function () use ($url, $state): array {
                $vote = $this->postJson($url, ['state' => $state, 'version' => 1]);
                if ($vote->status() === 409) {
                    $vote->assertJsonPath('code', 'approval_slot_escalated');
                }

                return ['status' => $vote->status(), 'state' => $state, 'current' => $this->getJson($url)->assertOk()->json('state')];
            };
        }
        $results = ForkRace::run($tasks);
        expect(array_column($results, 'message'))->toBe([null, null]);
        $votes = array_column($results, 'value');
        $event = $assignment()->sole();
        expect(array_column($votes, 'status'))->toEqualCanonicalizing([204, 409])
            ->and(array_column($votes, 'state', 'status')[204])->toBe($event->state)
            ->and(array_column($votes, 'current'))->toBe([$event->state, $event->state])
            ->and($event->version)->toBe(2)
            ->and($port->findByExternal($node, 'workflows', 'slot-9')->state)->toBe(ApprovalState::Pending);

        $input = new RecordApprovalOutcomeInput(
            ApprovalState::from($event->state), $event->version, hash('sha256', json_encode($event, JSON_THROW_ON_ERROR)),
        );
        foreach ([1, 2] as $attempt) {
            $delivery = app(ReviewManager::class)->approvals(app(Vaulter::class)->drive($storage)->asSystem('workflow')->withIdempotencyKey('delivery-'.$attempt));
            $delivery->recordOutcome($node, $binding->id, $input);
        }
        expect($port->findByExternal($node, 'workflows', 'slot-9')->state)->toBe($input->state)
            ->and(DB::table(app(DatabaseOptions::class)->table('outbox'))->where('type', ReviewEventType::ApprovalDecided->value)->count())->toBe(1);
    } finally {
        Schema::drop('fixture_workflow_votes');
    }
})->group('engine:pgsql');

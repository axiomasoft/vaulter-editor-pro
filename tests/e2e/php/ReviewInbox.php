<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Tests\E2E;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Facades\Vaulter;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Testing\Drive\DriveTestHelpers;
use Vaulter\EditorPro\Review\Data\BindRevisionApprovalInput;
use Vaulter\EditorPro\Review\Data\RecordApprovalOutcomeInput;
use Vaulter\EditorPro\Review\Enums\ApprovalState;
use Vaulter\EditorPro\Review\ReviewManager;

/** Single-tenant test host. User 1 runs the fixture and projects committed events. */
final class ReviewInbox
{
    private const TABLE = 'e2e_review_inbox';

    public static function routes(): void
    {
        Route::prefix('e2e/inbox')->middleware(E2eActingAs::class)->group(static function (): void {
            Route::post('/', [self::class, 'assign']);
            Route::get('/', [self::class, 'index']);
            Route::get('/{id}', [self::class, 'show']);
            Route::post('/{id}/vote', [self::class, 'vote']);
            Route::post('/{id}/delegate', [self::class, 'delegate']);
            Route::post('/{id}/revoke', [self::class, 'revoke']);
            Route::get('/{id}/receipt', [self::class, 'receipt']);
        });
    }

    private function drive(string $node, int $user = 1): DriveHandle
    {
        $storage = DriveTestHelpers::model($node)->storage()->firstOrFail();

        return Vaulter::drive($storage)->actingAs(AccessTestHelpers::user($user));
    }

    public function assign(Request $request): JsonResponse
    {
        abort_unless((string) auth()->id() === '1', 403);
        if (! Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, static function (Blueprint $table): void {
                $table->string('id')->primary();
                $table->string('node');
                $table->string('revision');
                $table->string('digest');
                $table->string('reviewer');
                $table->integer('version');
                $table->string('voter')->nullable();
            });
        }
        $id = (string) Str::uuid();
        $node = $request->input('node');
        $binding = app(ReviewManager::class)->approvals($this->drive($node))->bind(
            $node, $request->input('revision'), new BindRevisionApprovalInput('workflows', $id, 'user:2'),
        );
        DB::table(self::TABLE)->insert([
            'id' => $id, 'node' => $node, 'revision' => $binding->revisionId, 'digest' => $binding->snapshotDigest,
            'reviewer' => '2', 'version' => 1,
        ]);

        return response()->json(['id' => $id]);
    }

    /** Return nothing unless both the owner and the current Review projection agree. */
    private function open(?object $task, bool $summary = false): ?array
    {
        if (! $task || $task->voter !== null || $task->reviewer !== (string) auth()->id()) {
            return null;
        }
        try {
            $viewer = $this->drive($task->node, (int) $task->reviewer);
            $review = app(ReviewManager::class);
            $binding = $review->approvals($viewer)->findByExternal($task->node, 'workflows', $task->id);
            if ($binding === null || $binding->state !== ApprovalState::Pending || $binding->sources !== []
                || $binding->revisionId !== $task->revision || $binding->snapshotDigest !== $task->digest
                || $binding->sourceVersion !== $task->version || $binding->assigneeSubject !== 'user:'.$task->reviewer) {
                return null;
            }
            if ($summary) {
                $review->pins($viewer)->preview($task->node, $task->revision);

                return ['id' => $task->id, 'revision' => $task->revision];
            }
            $pair = $review->pins($viewer)->compare($task->node, $task->revision);
            if ($pair->from->contentHash !== $pair->fromContent->contentHash()) {
                return null;
            }

            return [
                'id' => $task->id, 'revision' => $task->revision,
                'assigned' => $pair->fromContent->toArray(), 'draft' => $pair->toContent->toArray(),
                'proof' => hash_hmac('sha256', json_encode([
                    $task->id, $task->reviewer, $task->version, $task->revision, $task->digest, $pair->toContent->contentHash(),
                ], JSON_THROW_ON_ERROR), config('app.key')),
            ];
        } catch (NodeNotFoundException|PermissionDeniedException) {
            return null;
        }
    }

    public function index(): JsonResponse
    {
        $items = [];
        if (Schema::hasTable(self::TABLE)) {
            foreach (DB::table(self::TABLE)->whereNull('voter')->where('reviewer', (string) auth()->id())->get() as $task) {
                $row = $this->open($task, summary: true);
                if ($row !== null) {
                    $items[] = $row;
                }
            }
        }

        return response()->json($items)->header('Cache-Control', 'private, no-store');
    }

    public function show(string $id): JsonResponse
    {
        $card = Schema::hasTable(self::TABLE) ? $this->open(DB::table(self::TABLE)->find($id)) : null;

        return $card === null
            ? response()->json(['error' => 'unavailable'], 404)
            : response()->json($card)->header('Cache-Control', 'private, no-store');
    }

    public function vote(Request $request, string $id): JsonResponse
    {
        if (! Schema::hasTable(self::TABLE)) {
            return response()->json(['error' => 'unavailable'], 404);
        }
        $result = app(VaulterDatabase::class)->transaction(function (Connection $db) use ($request, $id) {
            $task = $db->table(self::TABLE)->lockForUpdate()->find($id);
            $card = $this->open($task);
            if ($card === null) {
                return response()->json(['error' => 'unavailable'], 404);
            }
            if ($request->input('revision') !== $task->revision || ! is_string($request->input('proof'))
                || ! hash_equals($card['proof'], $request->input('proof'))) {
                return response()->json(['error' => 'refresh'], 409);
            }
            $task->voter = $task->reviewer;
            $db->table(self::TABLE)->where('id', $id)->update(['voter' => $task->voter, 'version' => ++$task->version]);

            return $task;
        });
        if ($result instanceof JsonResponse) {
            return $result;
        }
        $this->project($result);

        return response()->json(['revision' => $result->revision]);
    }

    public function delegate(string $id): JsonResponse
    {
        abort_unless((string) auth()->id() === '1', 403);
        $task = app(VaulterDatabase::class)->transaction(static function (Connection $db) use ($id) {
            $task = $db->table(self::TABLE)->lockForUpdate()->find($id);
            abort_unless($task && $task->voter === null && $task->reviewer === '2', 409);
            $task->reviewer = '3';
            $db->table(self::TABLE)->where('id', $id)->update(['reviewer' => '3', 'version' => ++$task->version]);

            return $task;
        });
        $this->project($task);

        return response()->json([]);
    }

    /** Stand-in for delivery by the host outbox worker, after commit. */
    private function project(object $task): void
    {
        $storage = DriveTestHelpers::model($task->node)->storage()->firstOrFail();
        $port = app(ReviewManager::class)->approvals(Vaulter::drive($storage)->asSystem('workflow'));
        $binding = $port->findByExternal($task->node, 'workflows', $task->id);
        $port->recordOutcome($task->node, $binding->id, new RecordApprovalOutcomeInput(
            $task->voter === null ? ApprovalState::Pending : ApprovalState::Approved,
            $task->version, hash('sha256', json_encode($task, JSON_THROW_ON_ERROR)), assigneeSubject: 'user:'.$task->reviewer,
        ));
    }

    public function receipt(string $id): JsonResponse
    {
        abort_unless((string) auth()->id() === '1', 403);
        $task = DB::table(self::TABLE)->find($id);
        $binding = app(ReviewManager::class)->approvals($this->drive($task->node))->findByExternal($task->node, 'workflows', $id);

        return response()->json([
            'revision' => $binding->revisionId, 'state' => $binding->state->value,
            'voter' => $task->voter, 'version' => $binding->sourceVersion,
        ]);
    }

    public function revoke(string $id): JsonResponse
    {
        abort_unless((string) auth()->id() === '1', 403);
        $task = DB::table(self::TABLE)->find($id);
        $access = $this->drive($task->node)->access();
        foreach ($access->grants($task->node) as $grant) {
            if ((string) $grant->subject->id === $task->reviewer) {
                $access->revoke($task->node, $grant);
            }
        }

        return response()->json([]);
    }
}

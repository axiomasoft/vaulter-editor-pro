<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Vaulter\Collaboration\RoomOwnership;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\Contracts\AtomicDocumentMutation;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Documents\State\CollaborativeState;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Enums\Access\GrantScope;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Exchange\Enums\ExchangeJobState;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeJobRepository;

function pilotInitialDocument(string $lead = 'Реквизиты: счёт А.'): array
{
    return [
        'type' => 'doc',
        'content' => [
            [
                'type' => 'paragraph',
                'attrs' => ['blockId' => 'blk_pilot_1'],
                'content' => [
                    ['type' => 'text', 'text' => $lead],
                ],
            ],
        ],
    ];
}

function pilotD4Bytes(): string
{
    $path = dirname(__DIR__, 4).'/tests/corpus/docx/d4-revisions.docx';
    $bytes = file_get_contents($path);
    expect($bytes)->toBeString();
    expect(hash('sha256', $bytes))->toBe('215eef4a1f565907e2eb1509040804867942e770fd28be966841a6a6d1ea6d23');

    return $bytes;
}

function transitionToJournal(string $nodeId): void
{
    $db = app(VaulterDatabase::class);
    $tables = app(DatabaseOptions::class);
    $roomOwner = (string) Str::uuid();

    $db->transaction(static function () use ($db, $tables, $nodeId, $roomOwner): void {
        $db->connection()->table($tables->table('documents'))
            ->where('node_id', $nodeId)
            ->update(['write_mode' => 'journal']);

        $locked = app(CollaborativeState::class)->lock($nodeId);
        app(RoomOwnership::class)->selectProfile($locked, strict: true);
        app(RoomOwnership::class)->acquire($locked, $roomOwner);
    });
}

it('executes D4 revisions import, idempotent registration/apply, lost-response replay, and 3-report export/re-import roundtrip', function (): void {
    config()->set('vaulter-editor-pro-exchange.pilot_snapshot_only', true);

    $owner = AccessTestHelpers::user(1);
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);

    $drive = app(Vaulter::class)->drive($storage)->actingAs($owner);
    $docs = app(DocumentsManager::class)->in($drive);
    $docNode = $docs->create('pilot-d4-contract', 'vaulter/rich-text', pilotInitialDocument());
    $initialHead = $docs->content($docNode);

    $d4Bytes = pilotD4Bytes();
    $upload = UploadedFile::fake()->createWithContent('d4-revisions.docx', $d4Bytes);

    $this->actingAs($owner);
    $jobsUrl = 'api/vaulter/v1/documents/'.$docNode->id.'/exchange-jobs';

    // 1. Register D4 import with source generation/position and multipart file.
    $reg = $this->withHeaders(['Idempotency-Key' => 'pilot-d4-reg-http-1'])
        ->post($jobsUrl, [
            'request_key' => 'contract-d4-1',
            'kind' => 'import',
            'format' => 'docx',
            'profile_id' => 'revisions',
            'source_generation' => $initialHead->epoch,
            'source_position' => $initialHead->stateVersion,
            'file' => $upload,
        ], ['Accept' => 'application/json']);

    $reg->assertStatus(202)
        ->assertJsonPath('data.kind', 'import')
        ->assertJsonPath('data.format', 'docx')
        ->assertJsonPath('data.profile_id', 'revisions')
        ->assertJsonPath('data.source_generation', $initialHead->epoch)
        ->assertJsonPath('data.source_position', $initialHead->stateVersion);

    $jobId = (string) $reg->json('data.id');
    expect($jobId)->not->toBe('');

    // Same request_key + same params (fresh Idempotency-Key) returns the same job.
    $regReplay = $this->withHeaders(['Idempotency-Key' => 'pilot-d4-reg-http-2'])
        ->post($jobsUrl, [
            'request_key' => 'contract-d4-1',
            'kind' => 'import',
            'format' => 'docx',
            'profile_id' => 'revisions',
            'source_generation' => $initialHead->epoch,
            'source_position' => $initialHead->stateVersion,
            'file' => UploadedFile::fake()->createWithContent('d4-revisions.docx', $d4Bytes),
        ], ['Accept' => 'application/json']);

    $regReplay->assertOk()
        ->assertHeader('Idempotent-Replayed', 'true')
        ->assertJsonPath('data.id', $jobId);

    // Same request_key + different profile -> 409 exchange_idempotency_conflict.
    $this->withHeaders(['Idempotency-Key' => 'pilot-d4-reg-http-3'])
        ->post($jobsUrl, [
            'request_key' => 'contract-d4-1',
            'kind' => 'import',
            'format' => 'docx',
            'profile_id' => 'strict-ooxml',
            'source_generation' => $initialHead->epoch,
            'source_position' => $initialHead->stateVersion,
            'file' => UploadedFile::fake()->createWithContent('d4-revisions.docx', $d4Bytes),
        ], ['Accept' => 'application/json'])
        ->assertStatus(409)
        ->assertJsonPath('code', 'exchange_idempotency_conflict');

    // 2. Poll preview and check Report #1 (initial D4 import -> NATIVE_FORMATTING_REVISION, blocked=false).
    $jobUrl = $jobsUrl.'/'.$jobId;
    $previewRes = $this->getJson($jobUrl)
        ->assertOk()
        ->assertJsonPath('data.state', ExchangeJobState::PreviewReady->value)
        ->assertJsonPath('data.diagnostics_report.blocked', false)
        ->assertJsonPath('data.source_generation', $initialHead->epoch)
        ->assertJsonPath('data.source_position', $initialHead->stateVersion);

    $initialCodes = array_values(array_unique(array_column($previewRes->json('data.diagnostics_report.diagnostics') ?? [], 'code')));
    expect($initialCodes)->toContain('NATIVE_FORMATTING_REVISION')
        ->and($docs->content($docNode)->stateVersion)->toBe($initialHead->stateVersion);

    // 3. Apply with human confirmation (different header Idempotency-Key; body apply_command_id takes priority).
    $previewMarker = ['expected_generation' => $initialHead->epoch, 'expected_position' => $initialHead->stateVersion];
    $applyRes = $this->withHeaders(['Idempotency-Key' => 'http-apply-header-different'])
        ->postJson($jobUrl.'/apply', [
            'apply_command_id' => 'contract-d4-apply-1',
        ] + $previewMarker);

    $applyRes->assertOk()
        ->assertJsonPath('data.state', ExchangeJobState::Applied->value)
        ->assertJsonPath('data.apply_command_id', 'contract-d4-apply-1')
        ->assertJsonPath('data.write_mode', 'snapshot')
        ->assertJsonPath('data.replayed', false);

    $receiptId = (string) $applyRes->json('data.apply_receipt_id');
    expect($receiptId)->not->toBe('');

    $afterApply = $docs->content($docNode);
    expect($afterApply->stateVersion)->toBe($initialHead->stateVersion + 1);

    $tables = app(DatabaseOptions::class);
    $suggestions = DB::table($tables->table('document_suggestions'))
        ->where('document_id', $afterApply->documentId)
        ->where('generation', $afterApply->epoch)
        ->get();
    expect($suggestions)->toHaveCount(5);

    $groupPairs = $suggestions->filter(static fn (object $row): bool => str_contains((string) $row->provenance_json, 'grp-term-42'));
    expect($groupPairs)->toHaveCount(1);
    $replaceRow = $groupPairs->first();
    expect($replaceRow->kind)->toBe('replace')
        ->and(json_decode((string) $replaceRow->payload, true, 512, JSON_THROW_ON_ERROR))
        ->toMatchArray(['before' => '15', 'after' => '30']);

    // 4. Lost-response replay with SAME apply_command_id and ORIGINAL V (now head is V+1) + fresh Idempotency-Key.
    $replayApply = $this->withHeaders(['Idempotency-Key' => 'http-apply-lost-response-retry'])
        ->postJson($jobUrl.'/apply', [
            'apply_command_id' => 'contract-d4-apply-1',
        ] + $previewMarker);

    $replayApply->assertOk()
        ->assertHeader('Idempotent-Replayed', 'true')
        ->assertJsonPath('data.state', ExchangeJobState::Applied->value)
        ->assertJsonPath('data.apply_command_id', 'contract-d4-apply-1')
        ->assertJsonPath('data.apply_receipt_id', $receiptId)
        ->assertJsonPath('data.replayed', true);

    expect($docs->content($docNode)->stateVersion)->toBe($initialHead->stateVersion + 1);

    // Different apply_command_id on already-applied job -> 409 exchange_already_applied.
    $this->withHeaders(['Idempotency-Key' => 'http-apply-different-cmd'])
        ->postJson($jobUrl.'/apply', [
            'apply_command_id' => 'contract-d4-apply-other',
        ] + $previewMarker)
        ->assertStatus(409)
        ->assertJsonPath('code', 'exchange_already_applied');

    // 5. Export normalized document with new request_key, check Report #2 (empty diagnostic codes), download, and re-import (Report #3: empty codes).
    $exportRes = $this->withHeaders(['Idempotency-Key' => 'pilot-d4-export-http'])
        ->postJson($jobsUrl, [
            'request_key' => 'contract-d4-export-1',
            'kind' => 'export',
            'format' => 'docx',
            'profile_id' => 'revisions',
        ])
        ->assertStatus(202)
        ->assertJsonPath('data.state', ExchangeJobState::Completed->value);

    $exportJobId = (string) $exportRes->json('data.id');
    $exportStatus = $this->getJson($jobsUrl.'/'.$exportJobId)
        ->assertOk()
        ->assertJsonPath('data.diagnostics_report.blocked', false);
    $exportCodes = array_values(array_unique(array_column($exportStatus->json('data.diagnostics_report.diagnostics') ?? [], 'code')));
    expect($exportCodes)->toBe([]);

    $downloadRes = $this->get($jobsUrl.'/'.$exportJobId.'/file');
    $downloadRes->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    $exportedBytes = $downloadRes->streamedContent();
    $downloadedSha256 = hash('sha256', $exportedBytes);
    expect($downloadedSha256)->toBe((string) $exportStatus->json('data.diagnostics_report.output_sha256'))
        ->and(substr($exportedBytes, 0, 2))->toBe('PK');

    // Re-import downloaded artifact into a fresh test document.
    $reimportTarget = $docs->create('pilot-d4-reimport', 'vaulter/rich-text', pilotInitialDocument('Target'));
    $reimportHead = $docs->content($reimportTarget);
    $reimportJobsUrl = 'api/vaulter/v1/documents/'.$reimportTarget->id.'/exchange-jobs';

    $reimportReg = $this->withHeaders(['Idempotency-Key' => 'pilot-d4-reimport-http'])
        ->post($reimportJobsUrl, [
            'request_key' => 'contract-d4-reimport-1',
            'kind' => 'import',
            'format' => 'docx',
            'profile_id' => 'revisions',
            'source_generation' => $reimportHead->epoch,
            'source_position' => $reimportHead->stateVersion,
            'file' => UploadedFile::fake()->createWithContent('reimport-d4.docx', $exportedBytes),
        ], ['Accept' => 'application/json'])
        ->assertStatus(202);

    $reimportStatus = $this->getJson($reimportJobsUrl.'/'.$reimportReg->json('data.id'))
        ->assertOk()
        ->assertJsonPath('data.state', ExchangeJobState::PreviewReady->value)
        ->assertJsonPath('data.diagnostics_report.blocked', false);

    $reimportCodes = array_values(array_unique(array_column($reimportStatus->json('data.diagnostics_report.diagnostics') ?? [], 'code')));
    expect($reimportCodes)->toBe([]);

    $reimportPreviewJson = json_encode($reimportStatus->json('data.preview'), JSON_THROW_ON_ERROR);
    expect($reimportPreviewJson)->toContain('Payment term')
        ->and($reimportPreviewJson)->toContain('Bold formatting proposal');

    // Also verify review-projected export preserves all 5 D4 revisions & replacement group across re-import.
    $reviewExportRes = $this->postJson($jobsUrl, [
        'request_key' => 'contract-d4-export-review-1',
        'kind' => 'export',
        'format' => 'docx',
        'profile_id' => 'revisions',
        'options' => ['projection' => 'review'],
    ], ['Idempotency-Key' => 'pilot-d4-export-review-http'])
        ->assertStatus(202)
        ->assertJsonPath('data.state', ExchangeJobState::Completed->value);
    $reviewBytes = $this->get($jobsUrl.'/'.$reviewExportRes->json('data.id').'/file')->assertOk()->streamedContent();
    $reviewReimport = $this->postJson($reimportJobsUrl, [
        'request_key' => 'contract-d4-reimport-review-1',
        'kind' => 'import',
        'format' => 'docx',
        'profile_id' => 'revisions',
        'docx_b64' => base64_encode($reviewBytes),
    ], ['Idempotency-Key' => 'pilot-d4-reimport-review-http'])
        ->assertStatus(202);
    $reviewPreview = $this->getJson($reimportJobsUrl.'/'.$reviewReimport->json('data.id'))
        ->assertOk()
        ->assertJsonPath('data.diagnostics_report.blocked', false);
    expect($reviewPreview->json('data.diagnostics_report.semantic.revisions.replacementGroups.0.groupId'))
        ->toBe('grp-term-42')
        ->and($reviewPreview->json('data.diagnostics_report.semantic.revisions.formattingRevisions'))
        ->toBe(1);
});

it('enforces apply_command_id and request_key fallback precedence and rejects missing keys', function (): void {
    config()->set('vaulter-editor-pro-exchange.pilot_snapshot_only', true);

    $owner = AccessTestHelpers::user(1);
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);

    $drive = app(Vaulter::class)->drive($storage)->actingAs($owner);
    $docs = app(DocumentsManager::class)->in($drive);
    $d4Bytes = pilotD4Bytes();

    $this->actingAs($owner);

    $registerImport = function (string $docName, array $payload, array $headers) use ($docs, $d4Bytes) {
        $doc = $docs->create($docName, 'vaulter/rich-text', pilotInitialDocument());
        $url = 'api/vaulter/v1/documents/'.$doc->id.'/exchange-jobs';
        $res = $this->postJson($url, $payload + [
            'kind' => 'import',
            'profile_id' => 'revisions',
            'docx_b64' => base64_encode($d4Bytes),
        ], $headers);

        return [$url, $res];
    };

    // Missing both request_key and Idempotency-Key -> 422 exchange_invalid_command.
    [, $missingReg] = $registerImport('prec-missing-reg', [], []);
    $missingReg->assertStatus(422)->assertJsonPath('code', 'exchange_invalid_command');

    // body.apply_command_id > body.command_id > Idempotency-Key.
    [$url1, $reg1] = $registerImport('prec-1', ['request_key' => 'req-1'], ['Idempotency-Key' => 'hdr-reg-1']);
    $reg1->assertStatus(202);
    $job1 = $url1.'/'.$reg1->json('data.id');
    $this->postJson($job1.'/apply', [])
        ->assertStatus(422)
        ->assertJsonPath('code', 'exchange_invalid_command');
    $this->postJson($job1.'/apply', ['apply_command_id' => 'body-apply-id', 'command_id' => 'body-cmd-id'], ['Idempotency-Key' => 'hdr-apply-1'])
        ->assertOk()
        ->assertJsonPath('data.apply_command_id', 'body-apply-id');

    // body.command_id > Idempotency-Key when apply_command_id is omitted.
    [$url2, $reg2] = $registerImport('prec-2', [], ['Idempotency-Key' => 'hdr-reg-2']);
    $reg2->assertStatus(202);
    $job2 = $url2.'/'.$reg2->json('data.id');
    $this->postJson($job2.'/apply', ['command_id' => 'body-cmd-only'], ['Idempotency-Key' => 'hdr-apply-2'])
        ->assertOk()
        ->assertJsonPath('data.apply_command_id', 'body-cmd-only');

    // Idempotency-Key fallback when both body fields are omitted.
    [$url3, $reg3] = $registerImport('prec-3', ['request_key' => 'req-3'], ['Idempotency-Key' => 'hdr-reg-3']);
    $reg3->assertStatus(202);
    $job3 = $url3.'/'.$reg3->json('data.id');
    $this->postJson($job3.'/apply', [], ['Idempotency-Key' => 'hdr-apply-only'])
        ->assertOk()
        ->assertJsonPath('data.apply_command_id', 'hdr-apply-only');
});

it('blocks strict-ooxml D4 import with NATIVE_FORMATTING_REVISION_UNSUPPORTED and refuses apply with 422', function (): void {
    config()->set('vaulter-editor-pro-exchange.pilot_snapshot_only', true);

    $owner = AccessTestHelpers::user(1);
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);

    $drive = app(Vaulter::class)->drive($storage)->actingAs($owner);
    $docs = app(DocumentsManager::class)->in($drive);
    $docNode = $docs->create('pilot-d4-strict', 'vaulter/rich-text', pilotInitialDocument());
    $before = $docs->content($docNode);
    $d4Bytes = pilotD4Bytes();

    $this->actingAs($owner);
    $jobsUrl = 'api/vaulter/v1/documents/'.$docNode->id.'/exchange-jobs';

    $reg = $this->withHeaders(['Idempotency-Key' => 'strict-reg-1'])
        ->post($jobsUrl, [
            'request_key' => 'strict-d4-1',
            'kind' => 'import',
            'format' => 'docx',
            'profile_id' => 'strict-ooxml',
            'source_generation' => $before->epoch,
            'source_position' => $before->stateVersion,
            'file' => UploadedFile::fake()->createWithContent('d4-revisions.docx', $d4Bytes),
        ], ['Accept' => 'application/json'])
        ->assertStatus(202);

    $jobUrl = $jobsUrl.'/'.$reg->json('data.id');
    $status = $this->getJson($jobUrl)
        ->assertOk()
        ->assertJsonPath('data.state', ExchangeJobState::PreviewReady->value)
        ->assertJsonPath('data.diagnostics_report.blocked', true);

    $codes = array_values(array_unique(array_column($status->json('data.diagnostics_report.diagnostics') ?? [], 'code')));
    expect($codes)->toContain('NATIVE_FORMATTING_REVISION_UNSUPPORTED');
    $diagnostics = array_column($status->json('data.diagnostics_report.diagnostics'), null, 'code');
    expect($diagnostics['NATIVE_FORMATTING_REVISION_UNSUPPORTED'])
        ->toMatchArray(['category' => 'revision', 'approval_impact' => 'blocked', 'severity' => 'error'])
        ->toHaveKeys(['example', 'location']);

    $this->withHeaders(['Idempotency-Key' => 'strict-apply-1'])
        ->postJson($jobUrl.'/apply', [
            'apply_command_id' => 'strict-apply-cmd-1',
            'expected_generation' => $before->epoch,
            'expected_position' => $before->stateVersion,
        ])
        ->assertStatus(422)
        ->assertJsonPath('code', 'exchange_profile_blocked');

    $after = $docs->content($docNode);
    expect($after->stateVersion)->toBe($before->stateVersion)
        ->and($after->content->toArray())->toBe($before->content->toArray())
        ->and(DB::table(app(DatabaseOptions::class)->table('document_suggestions'))->count())->toBe(0);
});

it('rejects stale preview with 409 exchange_stale_preview even when fresh coordinates are substituted', function (): void {
    config()->set('vaulter-editor-pro-exchange.pilot_snapshot_only', true);

    $owner = AccessTestHelpers::user(1);
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);

    $drive = app(Vaulter::class)->drive($storage)->actingAs($owner);
    $docs = app(DocumentsManager::class)->in($drive);
    $docNode = $docs->create('pilot-stale-preview', 'vaulter/rich-text', pilotInitialDocument('Реквизиты: счёт А.'));
    $v1 = $docs->content($docNode);
    $d4Bytes = pilotD4Bytes();

    $this->actingAs($owner);
    $jobsUrl = 'api/vaulter/v1/documents/'.$docNode->id.'/exchange-jobs';
    $reg = $this->withHeaders(['Idempotency-Key' => 'stale-reg-d4'])
        ->post($jobsUrl, [
            'request_key' => 'stale-d4-1',
            'kind' => 'import',
            'format' => 'docx',
            'profile_id' => 'revisions',
            'source_generation' => $v1->epoch,
            'source_position' => $v1->stateVersion,
            'file' => UploadedFile::fake()->createWithContent('d4-revisions.docx', $d4Bytes),
        ], ['Accept' => 'application/json'])
        ->assertStatus(202);

    $jobUrl = $jobsUrl.'/'.$reg->json('data.id');
    $this->getJson($jobUrl)->assertOk()->assertJsonPath('data.state', ExchangeJobState::PreviewReady->value);

    // Human edits document after preview.
    $v2 = $docs->update($docNode, pilotInitialDocument('Реквизиты: счёт Б.'), expectedStateVersion: $v1->stateVersion);

    // Attempt with original preview coordinates -> 409 exchange_stale_preview.
    $this->withHeaders(['Idempotency-Key' => 'stale-apply-old-marker'])
        ->postJson($jobUrl.'/apply', [
            'apply_command_id' => 'stale-apply-cmd-1',
            'expected_generation' => $v1->epoch,
            'expected_position' => $v1->stateVersion,
        ])
        ->assertStatus(409)
        ->assertJsonPath('code', 'exchange_stale_preview');

    // Substituting fresh coordinates into the same job still fails against the job's baseline -> 409 exchange_stale_preview.
    $this->withHeaders(['Idempotency-Key' => 'stale-apply-fresh-marker'])
        ->postJson($jobUrl.'/apply', [
            'apply_command_id' => 'stale-apply-cmd-2',
            'expected_generation' => $v2->epoch,
            'expected_position' => $v2->stateVersion,
        ])
        ->assertStatus(409)
        ->assertJsonPath('code', 'exchange_stale_preview');

    $retained = $docs->content($docNode);
    expect($retained->stateVersion)->toBe($v2->stateVersion)
        ->and(json_encode($retained->content->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))
        ->toContain('Реквизиты: счёт Б.');
});

it('denies download and apply when permissions are downgraded or revoked mid-flight', function (): void {
    config()->set('vaulter-editor-pro-exchange.pilot_snapshot_only', true);

    $owner = AccessTestHelpers::user(1);
    $collab = AccessTestHelpers::user(2);
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);

    $ownerDrive = app(Vaulter::class)->drive($storage)->actingAs($owner);
    $docNode = app(DocumentsManager::class)->in($ownerDrive)->create('pilot-acl-doc', 'vaulter/rich-text', pilotInitialDocument());
    $writerGrant = AccessTestHelpers::grant($docNode, RoleRegistry::WRITER, scope: GrantScope::Item, subjectId: 2);

    $d4Bytes = pilotD4Bytes();
    $jobsUrl = 'api/vaulter/v1/documents/'.$docNode->id.'/exchange-jobs';

    $this->actingAs($collab);
    $impRes = $this->withHeaders(['Idempotency-Key' => 'pilot-acl-imp'])
        ->post($jobsUrl, [
            'request_key' => 'pilot-acl-imp',
            'kind' => 'import',
            'profile_id' => 'revisions',
            'file' => UploadedFile::fake()->createWithContent('d4.docx', $d4Bytes),
        ], ['Accept' => 'application/json'])
        ->assertStatus(202);
    $importJobId = (string) $impRes->json('data.id');

    $expRes = $this->withHeaders(['Idempotency-Key' => 'pilot-acl-exp'])
        ->postJson($jobsUrl, [
            'request_key' => 'pilot-acl-exp',
            'kind' => 'export',
            'profile_id' => 'revisions',
        ])
        ->assertStatus(202);
    $exportJobId = (string) $expRes->json('data.id');

    // Downgrade collaborator from Writer to Reader -> apply must fail with 403.
    $ownerDrive->access()->revoke($docNode->id, $writerGrant->id);
    $readerGrant = AccessTestHelpers::grant($docNode, RoleRegistry::READER, scope: GrantScope::Item, subjectId: 2);

    $this->withHeaders(['Idempotency-Key' => 'pilot-acl-apply-downgraded'])
        ->postJson($jobsUrl.'/'.$importJobId.'/apply', ['apply_command_id' => 'pilot-acl-cmd'])
        ->assertForbidden();

    // Full revocation -> download and status both fail cleanly with 404.
    $ownerDrive->access()->revoke($docNode->id, $readerGrant->id);
    $this->get($jobsUrl.'/'.$exportJobId.'/file')->assertNotFound();
    $this->getJson($jobsUrl.'/'.$importJobId)->assertNotFound();
});

it('enforces PilotDocxSnapshotPolicy on journal registration, unapplied apply, owner-lock transition race, and applied replay', function (): void {
    config()->set('vaulter-editor-pro-exchange.pilot_snapshot_only', true);

    $owner = AccessTestHelpers::user(1);
    $reader = AccessTestHelpers::user(2);
    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);

    $drive = app(Vaulter::class)->drive($storage)->actingAs($owner);
    $docs = app(DocumentsManager::class)->in($drive);
    $tables = app(DatabaseOptions::class);
    $d4Bytes = pilotD4Bytes();

    // 1. Journal document: unauthorized reader gets 403 before policy; authorized owner gets 409 pilot_docx_snapshot_required.
    $journalDoc = $docs->create('pilot-journal-doc', 'vaulter/rich-text', pilotInitialDocument());
    AccessTestHelpers::grant($journalDoc, RoleRegistry::READER, scope: GrantScope::Item, subjectId: 2);
    transitionToJournal($journalDoc->id);

    $journalUrl = 'api/vaulter/v1/documents/'.$journalDoc->id.'/exchange-jobs';

    $this->actingAs($reader)
        ->withHeaders(['Idempotency-Key' => 'pilot-journal-reader-reg'])
        ->postJson($journalUrl, [
            'request_key' => 'pilot-journal-reader-reg',
            'kind' => 'import',
            'profile_id' => 'revisions',
            'docx_b64' => base64_encode($d4Bytes),
        ])
        ->assertForbidden();

    $this->actingAs($owner)
        ->withHeaders(['Idempotency-Key' => 'pilot-journal-owner-reg'])
        ->postJson($journalUrl, [
            'request_key' => 'pilot-journal-owner-reg',
            'kind' => 'import',
            'profile_id' => 'revisions',
            'docx_b64' => base64_encode($d4Bytes),
        ])
        ->assertStatus(409)
        ->assertJsonPath('code', 'pilot_docx_snapshot_required');

    expect(DB::table($tables->table('document_exchange_jobs'))->count())->toBe(0)
        ->and(DB::table($tables->table('collaboration_commands'))->count())->toBe(0);

    // Export in journal mode remains permitted.
    $this->actingAs($owner)
        ->withHeaders(['Idempotency-Key' => 'pilot-journal-export'])
        ->postJson($journalUrl, [
            'request_key' => 'pilot-journal-export',
            'kind' => 'export',
            'profile_id' => 'revisions',
        ])
        ->assertStatus(202)
        ->assertJsonPath('data.state', ExchangeJobState::Completed->value);

    // 2. Unapplied preview registered in snapshot mode, then document enters journal mode -> apply returns 409 pilot_docx_snapshot_required.
    $transitionDoc = $docs->create('pilot-transition-doc', 'vaulter/rich-text', pilotInitialDocument());
    $transitionHead = $docs->content($transitionDoc);
    $transitionUrl = 'api/vaulter/v1/documents/'.$transitionDoc->id.'/exchange-jobs';

    $unappliedReg = $this->actingAs($owner)
        ->withHeaders(['Idempotency-Key' => 'pilot-unapplied-reg'])
        ->postJson($transitionUrl, [
            'request_key' => 'pilot-unapplied-reg',
            'kind' => 'import',
            'profile_id' => 'revisions',
            'source_generation' => $transitionHead->epoch,
            'source_position' => $transitionHead->stateVersion,
            'docx_b64' => base64_encode($d4Bytes),
        ])
        ->assertStatus(202);
    $unappliedJobId = (string) $unappliedReg->json('data.id');

    transitionToJournal($transitionDoc->id);

    $this->actingAs($owner)
        ->withHeaders(['Idempotency-Key' => 'pilot-unapplied-apply'])
        ->postJson($transitionUrl.'/'.$unappliedJobId.'/apply', [
            'apply_command_id' => 'pilot-unapplied-cmd',
            'expected_generation' => $transitionHead->epoch,
            'expected_position' => $transitionHead->stateVersion,
        ])
        ->assertStatus(409)
        ->assertJsonPath('code', 'pilot_docx_snapshot_required');

    expect($docs->content($transitionDoc)->stateVersion)->toBe($transitionHead->stateVersion)
        ->and(app(ExchangeJobRepository::class)->findById($unappliedJobId)?->state)->toBe(ExchangeJobState::PreviewReady)
        ->and(DB::table($tables->table('collaboration_commands'))->count())->toBe(0);

    // 3. Race inside owner lock: write_mode switches to journal right before AtomicDocumentMutation locks document.
    $raceDoc = $docs->create('pilot-race-doc', 'vaulter/rich-text', pilotInitialDocument());
    $raceHead = $docs->content($raceDoc);
    $raceUrl = 'api/vaulter/v1/documents/'.$raceDoc->id.'/exchange-jobs';

    $raceReg = $this->actingAs($owner)
        ->withHeaders(['Idempotency-Key' => 'pilot-race-reg'])
        ->postJson($raceUrl, [
            'request_key' => 'pilot-race-reg',
            'kind' => 'import',
            'profile_id' => 'revisions',
            'source_generation' => $raceHead->epoch,
            'source_position' => $raceHead->stateVersion,
            'docx_b64' => base64_encode($d4Bytes),
        ])
        ->assertStatus(202);
    $raceJobId = (string) $raceReg->json('data.id');

    $realMutation = app(AtomicDocumentMutation::class);
    app()->instance(AtomicDocumentMutation::class, new class($realMutation, $raceDoc->id) implements AtomicDocumentMutation
    {
        public function __construct(
            private AtomicDocumentMutation $inner,
            private string $nodeId,
        ) {}

        public function run(DriveContext $context, string|int $nodeId, Closure $operation): mixed
        {
            if ((string) $nodeId === $this->nodeId) {
                transitionToJournal((string) $nodeId);
            }

            return $this->inner->run($context, $nodeId, $operation);
        }
    });

    try {
        $this->actingAs($owner)
            ->withHeaders(['Idempotency-Key' => 'pilot-race-apply'])
            ->postJson($raceUrl.'/'.$raceJobId.'/apply', [
                'apply_command_id' => 'pilot-race-cmd',
                'expected_generation' => $raceHead->epoch,
                'expected_position' => $raceHead->stateVersion,
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'pilot_docx_snapshot_required');
    } finally {
        app()->instance(AtomicDocumentMutation::class, $realMutation);
    }

    expect($docs->content($raceDoc)->stateVersion)->toBe($raceHead->stateVersion)
        ->and(DB::table($tables->table('collaboration_commands'))->count())->toBe(0);

    // 4. Valid apply in snapshot mode, followed by transition to journal -> replay returns 200 and original receipt.
    $appliedDoc = $docs->create('pilot-applied-doc', 'vaulter/rich-text', pilotInitialDocument());
    $appliedHead = $docs->content($appliedDoc);
    $appliedUrl = 'api/vaulter/v1/documents/'.$appliedDoc->id.'/exchange-jobs';

    $appliedReg = $this->actingAs($owner)
        ->withHeaders(['Idempotency-Key' => 'pilot-applied-reg'])
        ->postJson($appliedUrl, [
            'request_key' => 'pilot-applied-reg',
            'kind' => 'import',
            'profile_id' => 'revisions',
            'source_generation' => $appliedHead->epoch,
            'source_position' => $appliedHead->stateVersion,
            'docx_b64' => base64_encode($d4Bytes),
        ])
        ->assertStatus(202);
    $appliedJobId = (string) $appliedReg->json('data.id');

    $firstApply = $this->actingAs($owner)
        ->withHeaders(['Idempotency-Key' => 'pilot-applied-apply-1'])
        ->postJson($appliedUrl.'/'.$appliedJobId.'/apply', [
            'apply_command_id' => 'pilot-applied-cmd',
            'expected_generation' => $appliedHead->epoch,
            'expected_position' => $appliedHead->stateVersion,
        ])
        ->assertOk()
        ->assertJsonPath('data.replayed', false);
    $originalReceipt = (string) $firstApply->json('data.apply_receipt_id');
    $settledPos = $docs->content($appliedDoc)->stateVersion;

    transitionToJournal($appliedDoc->id);

    $this->actingAs($owner)
        ->withHeaders(['Idempotency-Key' => 'pilot-applied-apply-replay-in-journal'])
        ->postJson($appliedUrl.'/'.$appliedJobId.'/apply', [
            'apply_command_id' => 'pilot-applied-cmd',
            'expected_generation' => $appliedHead->epoch,
            'expected_position' => $appliedHead->stateVersion,
        ])
        ->assertOk()
        ->assertHeader('Idempotent-Replayed', 'true')
        ->assertJsonPath('data.state', ExchangeJobState::Applied->value)
        ->assertJsonPath('data.apply_command_id', 'pilot-applied-cmd')
        ->assertJsonPath('data.apply_receipt_id', $originalReceipt)
        ->assertJsonPath('data.replayed', true);

    expect($docs->content($appliedDoc)->stateVersion)->toBe($settledPos)
        ->and(DB::table($tables->table('collaboration_commands'))->count())->toBe(0);

    // Different apply_command_id after journal transition still returns 409 exchange_already_applied.
    $this->actingAs($owner)
        ->withHeaders(['Idempotency-Key' => 'pilot-applied-apply-other-in-journal'])
        ->postJson($appliedUrl.'/'.$appliedJobId.'/apply', [
            'apply_command_id' => 'pilot-applied-other-cmd',
        ])
        ->assertStatus(409)
        ->assertJsonPath('code', 'exchange_already_applied');
});

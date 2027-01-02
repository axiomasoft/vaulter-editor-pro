<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Vaulter\EditorPro\Exchange\Data\DocumentReleaseData;
use Vaulter\EditorPro\Exchange\Data\DocumentReleaseSourceData;
use Vaulter\EditorPro\Exchange\Data\ExchangeJobData;
use Vaulter\EditorPro\Exchange\Enums\ExchangeFormat;
use Vaulter\EditorPro\Exchange\Enums\ExchangeJobKind;
use Vaulter\EditorPro\Exchange\Enums\ExchangeJobState;
use Vaulter\EditorPro\Exchange\Idempotency\DocumentReleaseReceiptCodec;
use Vaulter\EditorPro\Exchange\Idempotency\ExchangeJobReceiptCodec;

it('round-trips DocumentReleaseData and ExchangeJobData receipts and rejects unknown versions', function (): void {
    $now = CarbonImmutable::parse('2027-01-01T12:00:00.123456+00:00');
    $release = new DocumentReleaseData(
        id: 'rel-1',
        documentId: 'doc-1',
        revisionId: 'rev-1',
        holdId: 'hold-1',
        approvalId: null,
        title: 'Contract v1',
        format: ExchangeFormat::Docx,
        profileId: 'discussions',
        artifactBlobId: 'blob-1',
        artifactSha256: str_repeat('a', 64),
        artifactBytes: 2048,
        sourceGeneration: 3,
        sourcePosition: 10,
        sourceManifestSha256: str_repeat('b', 64),
        createdBySubject: 'user:1',
        createdAt: $now,
        sources: [
            new DocumentReleaseSourceData(
                id: 'src-1',
                releaseId: 'rel-1',
                sourceKind: 'sheet_cell',
                sourceNodeId: 'node-2',
                sourceRevisionId: null,
                sourceSelector: ['cell' => 'A1'],
                displayText: '42',
                resolvedPayload: ['value' => 42],
                valueSha256: str_repeat('c', 64),
                createdAt: $now,
            ),
        ],
    );

    $releaseCodec = new DocumentReleaseReceiptCodec('node-1');
    $decodedRelease = $releaseCodec->decode($releaseCodec->encode($release), 1);
    expect($decodedRelease->id)->toBe('rel-1')
        ->and($decodedRelease->sources)->toHaveCount(1)
        ->and($decodedRelease->sources[0]->resolvedPayload)->toBe(['value' => 42])
        ->and($decodedRelease->withoutSources()->sources)->toBe([]);
    expect(fn (): DocumentReleaseData => $releaseCodec->decode($releaseCodec->encode($release), 2))
        ->toThrow(LogicException::class);

    $job = new ExchangeJobData(
        id: 'job-1',
        documentId: 'doc-1',
        requestKey: 'req-1',
        kind: ExchangeJobKind::Export,
        format: ExchangeFormat::Docx,
        profileId: 'discussions',
        state: ExchangeJobState::Completed,
        sourceBlobId: null,
        sourceRevisionId: 'rev-1',
        sourceGeneration: 1,
        sourcePosition: 2,
        outputBlobId: 'blob-2',
        applyCommandId: null,
        applyReceiptId: null,
        diagnosticsReport: ['warnings' => 0],
        errorCode: null,
        createdAt: $now,
        updatedAt: $now,
        finishedAt: $now,
    );

    $jobCodec = new ExchangeJobReceiptCodec('node-1');
    $decodedJob = $jobCodec->decode($jobCodec->encode(['created' => true, 'job' => $job]), 1);
    expect($decodedJob['job']->id)->toBe('job-1')
        ->and($decodedJob['job']->diagnosticsReport)->toBe(['warnings' => 0])
        ->and($decodedJob['job']->withDiagnosticsReport(['warnings' => 1])->diagnosticsReport)->toBe(['warnings' => 1]);
    expect(fn (): array => $jobCodec->decode($jobCodec->encode($job), 99))
        ->toThrow(LogicException::class);
});

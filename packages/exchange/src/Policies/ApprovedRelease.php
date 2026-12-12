<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Policies;

use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Internal;
use Vaulter\Documents\Data\Snapshots\DocumentRevisionSnapshot;
use Vaulter\EditorPro\Contracts\ResolvedEmbeddedSource;
use Vaulter\EditorPro\Exchange\Exceptions\ExchangeException;
use Vaulter\EditorPro\Exchange\Runtime\CanonicalJson;
use Vaulter\EditorPro\Review\Repositories\RevisionApprovalRepository;

/** The approval owns the source set. Compare the entire multiset including selectors and formatted values. */
#[Internal]
final readonly class ApprovedRelease
{
    public function __construct(private Container $container) {}

    /** @param list<ResolvedEmbeddedSource> $sources */
    public function hold(string $approvalId, DocumentRevisionSnapshot $revision, array $sources, bool $lock): string
    {
        if (! $this->container->bound(RevisionApprovalRepository::class)) {
            throw ExchangeException::sourceUnavailable('review_unavailable');
        }
        $decision = $this->container->make(RevisionApprovalRepository::class)->approvedForRelease(
            $approvalId, $revision->documentId, $revision->id, $revision->contentHash, $lock,
        );
        if ($decision === null || $decision->holdId === null || count($decision->sources) !== count($sources)) {
            throw ExchangeException::sourceUnavailable('approval_unavailable');
        }
        $expected = [];
        foreach ($decision->sources as $item) {
            $expected[] = CanonicalJson::sha256Hex([
                $item->sourceKind, $item->sourceNodeId, $item->sourceRevisionId,
                $item->sourceSelector, $item->valueSha256, $item->resolvedValue,
            ]);
        }
        $actual = [];
        foreach ($sources as $item) {
            $actual[] = CanonicalJson::sha256Hex([
                $item->sourceKind, $item->sourceNodeId, $item->sourceRevisionId,
                $item->sourceSelector, $item->valueSha256, $item->resolvedPayload,
            ]);
        }
        sort($expected, SORT_STRING);
        sort($actual, SORT_STRING);
        if ($expected !== $actual) {
            throw ExchangeException::sourceUnavailable('approval_source_mismatch');
        }

        return $decision->holdId;
    }
}

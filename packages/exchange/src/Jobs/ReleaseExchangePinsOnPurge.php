<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Jobs;

use Packman\Attributes\Internal;
use Vaulter\Drive\Events\Nodes\NodePurged;
use Vaulter\EditorPro\Exchange\Repositories\DocumentReleaseRepository;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeJobRepository;
use Vaulter\Events\DomainEvent;
use Vaulter\Events\EventSink;
use Vaulter\Events\SinkResult;
use Vaulter\Events\SinkWriter;

/**
 * Releases Media blob pins (`editor_pro.exchange_source`, `editor_pro.exchange_output`,
 * and `editor_pro.release_artifact`) for rows cascade-deleted when a node is permanently purged.
 */
#[Internal]
final readonly class ReleaseExchangePinsOnPurge implements EventSink
{
    public function __construct(
        private ExchangeJobRepository $jobs,
        private DocumentReleaseRepository $releases,
    ) {}

    public function record(DomainEvent $event, SinkWriter $writer): SinkResult
    {
        if ($event instanceof NodePurged) {
            $conn = $writer->connection();
            $this->jobs->releasePinsForDeletedJobs($conn);
            $this->releases->releasePinsForDeletedReleases($conn);
        }

        return SinkResult::Skipped;
    }
}

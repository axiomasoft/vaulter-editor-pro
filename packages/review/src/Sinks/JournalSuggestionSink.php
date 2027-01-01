<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Sinks;

use Packman\Attributes\Internal;
use Throwable;
use Vaulter\Collaboration\Persistence\CommandCommitted;
use Vaulter\Collaboration\Persistence\CommandRejected;
use Vaulter\Database\VaulterDatabase;
use Vaulter\EditorPro\Review\Operations\FinalizeJournalSuggestions;
use Vaulter\Events\DomainEvent;
use Vaulter\Events\EventSink;
use Vaulter\Events\SinkResult;
use Vaulter\Events\SinkWriter;

#[Internal]
final readonly class JournalSuggestionSink implements EventSink
{
    public function __construct(
        private VaulterDatabase $database,
        private FinalizeJournalSuggestions $suggestions,
    ) {}

    public function record(DomainEvent $event, SinkWriter $writer): SinkResult
    {
        if (! $event instanceof CommandCommitted && ! $event instanceof CommandRejected) {
            return SinkResult::Skipped;
        }

        $this->database->afterCommit(function () use ($event): void {
            try {
                $this->suggestions->recover(1, $event);
            } catch (Throwable $error) {
                // Journal settlement is durable. A later sync can retry the review transaction.
                report($error);
            }
        });

        return SinkResult::Skipped;
    }
}

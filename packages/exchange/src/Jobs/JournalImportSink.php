<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Jobs;

use Packman\Attributes\Internal;
use Throwable;
use Vaulter\Collaboration\Persistence\CommandCommitted;
use Vaulter\Collaboration\Persistence\CommandRejected;
use Vaulter\Database\VaulterDatabase;
use Vaulter\EditorPro\Exchange\Operations\FinalizeJournalImport;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeJobRepository;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeLookup;
use Vaulter\Events\DomainEvent;
use Vaulter\Events\EventSink;
use Vaulter\Events\SinkResult;
use Vaulter\Events\SinkWriter;

#[Internal]
final readonly class JournalImportSink implements EventSink
{
    public function __construct(
        private VaulterDatabase $database,
        private ExchangeJobRepository $jobs,
        private FinalizeJournalImport $imports,
    ) {}

    public function record(DomainEvent $event, SinkWriter $writer): SinkResult
    {
        if (! $event instanceof CommandCommitted && ! $event instanceof CommandRejected) {
            return SinkResult::Skipped;
        }

        $this->database->afterCommit(function () use ($event): void {
            try {
                $data = $event->data();
                $subject = ExchangeLookup::subjectFor($event->actor);
                $key = $data['command_id'] ?? null;
                // The event does not expose the command's project or effective subject.
                $reservationId = $event instanceof CommandRejected ? $event->correlationId : null;
                foreach ($this->jobs->pendingJournalImports($data['document_id'], $key, $subject, $reservationId) as $job) {
                    if ($event instanceof CommandRejected) {
                        $record = $data + ['state' => 'rejected', 'command_id' => $job->applyCommandId];
                    } else {
                        $record = $this->imports->settlement($job->id);
                        if (($record['state'] ?? null) !== 'committed' || ($record['receipt_id'] ?? null) !== $data['receipt_id']) {
                            continue;
                        }
                    }
                    $this->imports->finalize($job, $record);
                }
            } catch (Throwable $error) {
                // Settlement is already durable. Leave the preview pinned for recovery or a status retry.
                report($error);
            }
        });

        return SinkResult::Skipped;
    }
}

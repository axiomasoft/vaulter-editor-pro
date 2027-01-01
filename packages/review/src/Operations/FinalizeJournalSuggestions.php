<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Operations;

use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Connection;
use Packman\Attributes\Internal;
use Packman\Context\Exceptions\ScopeUnavailableException;
use Throwable;
use Vaulter\Collaboration\Persistence\CommandCommitted;
use Vaulter\Collaboration\Persistence\CommandRejected;
use Vaulter\Configuration\TenancyOptions;
use Vaulter\Contracts\Tenancy\HostTenantResolver;
use Vaulter\Contracts\Tenancy\TenantResolver;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\Exceptions\CollaborationUnavailableException;
use Vaulter\Documents\State\CollaborativeState;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Review\Repositories\SuggestionRepository;
use Vaulter\EditorPro\Review\Suggestions\SuggestionJournalBridge;
use Vaulter\Tenancy\RestoreTenantContext;
use Vaulter\Tenancy\Tenancy;

#[Internal]
final readonly class FinalizeJournalSuggestions
{
    public function __construct(
        private VaulterDatabase $database,
        private CollaborativeState $documents,
        private SuggestionRepository $suggestions,
        private SuggestionJournalBridge $journal,
        private Vaulter $vaulter,
        private RestoreTenantContext $context,
        private Container $container,
    ) {}

    public function recover(int $limit, CommandCommitted|CommandRejected|null $event = null): int
    {
        if ($limit < 1 || (! $event instanceof CommandRejected && ! $this->journal->hasReader())) {
            return 0;
        }

        $tenancy = $this->container->make(TenancyOptions::class);
        $resolver = $tenancy->enabled || $tenancy->resolver !== null || $this->container->resolved(TenantResolver::class)
            ? $this->container->make(TenantResolver::class) : null;
        try {
            $current = $resolver?->current();
        } catch (ScopeUnavailableException) {
            return 0;
        }
        $hydrated = RestoreTenantContext::current();
        if (($resolver instanceof HostTenantResolver && $current === null)
            || ($current !== null && $hydrated !== null && (string) $current !== $hydrated)) {
            return 0;
        }
        $active = $current === null ? $hydrated : (string) $current;
        if ($event !== null) {
            $batch = [[$event->data()['document_id'], $event->scope()->tenantId]];
        } else {
            // Only scheduler discovery may cross tenants. Restore the actual nullable document tenant for each write.
            $discover = fn (): array => $this->database->transaction(fn (Connection $conn): array => $this->suggestions->journalRecoveryBatch($conn, $limit, $active));
            $batch = $tenancy->enabled && $tenancy->rls && $active === null ? Tenancy::without($discover) : $discover();
        }

        $count = 0;
        foreach ($batch as [$documentId, $tenant]) {
            if (($active !== null && $active !== $tenant) || ($tenant === null && $tenancy->enabled)) {
                continue;
            }
            try {
                $recover = fn (): int => $this->recoverOne($documentId, $tenant, $event);
                $count += $tenant === null ? $recover() : $this->context->run($tenant, $recover);
            } catch (CollaborationUnavailableException|NodeNotFoundException|PermissionDeniedException) {
                continue;
            } catch (Throwable $error) {
                if ($this->database->connection()->transactionLevel() > 0) {
                    throw $error;
                }
                report($error);
            }
        }

        return $count;
    }

    private function recoverOne(string $documentId, ?string $tenant, CommandCommitted|CommandRejected|null $event): int
    {
        return $this->database->transaction(function (Connection $conn) use ($documentId, $tenant, $event): int {
            if ($event !== null && ! $this->suggestions->pendingJournal($conn)
                ->where('document_id', $documentId)->where('generation', $event->data()['generation'])->exists()) {
                return 0;
            }

            $document = $this->documents->lockByDocumentId($documentId);
            if ($document === null || $document->tenantId !== $tenant
                || ($event !== null && ($event->scope()->driveId !== $document->driveId
                    || $event->subject()->id !== $document->nodeId || $event->data()['generation'] !== $document->generation))) {
                return 0;
            }

            // The drive supplies the operation scope. Decisions remain attributed to the original decider.
            $drive = $this->vaulter->findDriveById($document->driveId);
            $operations = $drive?->asSystem('review.journal_settlement')->extension(SuggestionOperations::class);

            return $operations?->syncPendingJournalLocked($conn, $document, $event, includeStaleGenerations: $event === null) ?? 0;
        });
    }
}

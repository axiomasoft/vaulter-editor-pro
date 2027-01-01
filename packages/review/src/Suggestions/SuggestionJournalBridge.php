<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Suggestions;

use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Internal;
use Throwable;
use Vaulter\Collaboration\Configuration\CollaborationOptions;
use Vaulter\Collaboration\Contracts\CommandSettlementReader;
use Vaulter\Collaboration\Persistence\CommandActor;
use Vaulter\Collaboration\Persistence\CommandCommitted;
use Vaulter\Collaboration\Persistence\CommandJournal;
use Vaulter\Collaboration\Persistence\CommandRejected;
use Vaulter\Collaboration\Persistence\CompactionLeases;
use Vaulter\Collaboration\Persistence\LogSnapshot;
use Vaulter\Collaboration\Persistence\RoomWriteConflict;
use Vaulter\Collaboration\Persistence\UpdateLog;
use Vaulter\Documents\State\PendingMarker;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\EditorPro\Review\Exceptions\SuggestionConflictException;
use Vaulter\Support\Identity;
use Vaulter\ValueObjects\Access\ActorRef;

/**
 * Optional runtime bridge to `vaulter-collaboration` (`CommandJournal` + `UpdateLog`)
 * without importing `#[Internal]` foreign classes.
 */
#[Internal]
final readonly class SuggestionJournalBridge
{
    public function __construct(private Container $container) {}

    public function isAvailable(): bool
    {
        return $this->journal() !== null;
    }

    public function journal(): ?CommandJournal
    {
        if (! class_exists(CommandJournal::class) || ! class_exists(CollaborationOptions::class)) {
            return null;
        }
        if (! $this->container->bound(CommandJournal::class) && ! $this->container->bound(CollaborationOptions::class)) {
            return null;
        }

        try {
            return $this->container->make(CommandJournal::class);
        } catch (Throwable) {
            return null;
        }
    }

    public function updateLog(): ?UpdateLog
    {
        if (! class_exists(UpdateLog::class)) {
            return null;
        }
        if (! $this->container->bound(UpdateLog::class) && ! $this->container->bound(CollaborationOptions::class)) {
            return null;
        }

        try {
            return $this->container->make(UpdateLog::class);
        } catch (Throwable) {
            return null;
        }
    }

    public function snapshot(int|string $nodeId, int $generation): ?LogSnapshot
    {
        $log = $this->updateLog();
        if ($log === null) {
            return null;
        }

        return $log->snapshot((string) $nodeId, $generation);
    }

    public function requestProjection(PendingMarker $marker): void
    {
        $this->container->make(CompactionLeases::class)->requestDrain($marker);
    }

    public function actor(DriveContext $context, int|string $nodeId, string $subject, ?ActorRef $principal = null): CommandActor
    {
        $driveTenant = $context->operation->tenant->id;
        $trimmedTenant = is_string($driveTenant) ? trim($driveTenant) : '';
        $commandTenant = $trimmedTenant !== '' ? $trimmedTenant : null;

        return new CommandActor(
            principal: $principal ?? $context->actor->ref(),
            tenant: $commandTenant,
            project: $context->operation->scope->kind.':'.$context->operation->scope->id,
            subject: $subject,
            driveId: $context->operation->scope->id,
            resourceId: Identity::stringify($nodeId),
        );
    }

    /** Older pending decisions only stored the reversible, escaped subject. */
    public static function decider(string $subject, mixed $principalId): ?ActorRef
    {
        $parts = explode(':', $subject, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }
        [$type, $id] = array_map(rawurldecode(...), $parts);
        $principalId ??= $id;
        if ((! is_int($principalId) && ! is_string($principalId)) || (string) $principalId !== $id || $type === ActorRef::SYSTEM_TYPE) {
            return null;
        }

        return new ActorRef($type, $principalId);
    }

    public function hasReader(): bool
    {
        return interface_exists(CommandSettlementReader::class) && $this->container->bound(CommandSettlementReader::class);
    }

    /**
     * @param  array<string, mixed>  $intent
     * @return array<string, mixed>
     */
    public function register(
        CommandActor $actor,
        string $commandId,
        string $proposalUuid,
        string $digestHex,
        int $generation,
        int $schemaVersion,
        int $readPosition,
        array $intent,
    ): array {
        $journal = $this->journal();
        if ($journal === null) {
            throw SuggestionConflictException::because('Collaboration CommandJournal is unavailable.', 'journal_unavailable');
        }

        try {
            return $this->stringMap($journal->register(
                scope: $actor,
                key: $commandId,
                proposal: $proposalUuid,
                digest: $digestHex,
                generation: $generation,
                schema: $schemaVersion,
                readPosition: $readPosition,
                intent: $intent,
            ));
        } catch (RoomWriteConflict $conflict) {
            throw SuggestionConflictException::because(
                sprintf('Collaboration journal refused command (%s).', $conflict->reason),
                $conflict->reason,
            );
        }
    }

    /** @return array<string, mixed>|null */
    public function status(CommandActor $actor, string $commandId): ?array
    {
        $journal = $this->journal();
        if ($journal === null) {
            return null;
        }

        try {
            $res = $journal->status($actor, $commandId);

            return is_array($res) ? $this->stringMap($res) : null;
        } catch (RoomWriteConflict $conflict) {
            return $conflict->reason === 'key_expired' ? ['state' => 'expired'] : null;
        }
    }

    public static function matchesEvent(CommandActor $actor, string $key, CommandCommitted|CommandRejected $event): bool
    {
        return ($event->data()['command_id'] ?? $key) === $key && $event->actor->type === $actor->principal->type
            && (string) $event->actor->id === (string) $actor->principal->id;
    }

    /**
     * @param  array<array-key, mixed>  $pending
     * @param  list<string>  $authors
     * @return array<string, mixed>|null
     */
    public function outcome(
        DriveContext $context,
        CommandActor $actor,
        string $documentId,
        int $generation,
        string $key,
        array $pending,
        ?CommandRejected $rejection,
        array $authors,
    ): ?array {
        // A revoked user may no longer be able to read status. The rejection names the exact journal row.
        if ($rejection !== null) {
            return self::matchesEvent($actor, $key, $rejection) && $rejection->correlationId === ($pending['command_row_id'] ?? null)
                ? $rejection->data() + ['state' => 'rejected', 'id' => $rejection->correlationId] : null;
        }

        try {
            return $this->verifiedStatus($actor, $documentId, $generation, $key, $pending);
        } catch (NodeNotFoundException|PermissionDeniedException) {
            // Change only the reader. The journal rechecks View for the caller or, during system
            // recovery, a suggestion author. Keep the original subject for lookup and attribution.
            if (! $context->actor->isSystem()) {
                $viewer = $this->actor($context, $actor->resourceId, $actor->subject);

                return $this->verifiedStatus($viewer, $documentId, $generation, $key, $pending);
            }
            foreach (array_unique($authors) as $author) {
                $principal = self::decider($author, null);
                if ($principal === null || $author === $actor->subject) {
                    continue;
                }
                $viewer = $this->actor($context, $actor->resourceId, $actor->subject, $principal);
                try {
                    return $this->verifiedStatus($viewer, $documentId, $generation, $key, $pending);
                } catch (NodeNotFoundException|PermissionDeniedException) {
                    continue;
                }
            }

            return null;
        }
    }

    /**
     * @param  array<array-key, mixed>  $pending
     * @return array<string, mixed>|null
     */
    private function verifiedStatus(
        CommandActor $actor,
        string $documentId,
        int $generation,
        string $key,
        array $pending,
    ): ?array {
        $terminal = null;
        if ($this->hasReader()) {
            $terminal = $this->container->make(CommandSettlementReader::class)->settlement($actor, $key);
            if ($terminal === null || $terminal['document_id'] !== $documentId
                || $terminal['generation'] !== $generation || $terminal['command_id'] !== $key) {
                return null;
            }
        }
        $record = $this->status($actor, $key);
        if (($record['state'] ?? null) === 'expired') {
            // Expiry alone also covers live commands. Only the scoped terminal lookup releases the marker.
            return ($terminal['state'] ?? null) === 'rejected'
                ? ['state' => 'rejected', 'id' => $pending['command_row_id'] ?? null, 'rejection_code' => 'key_expired'] : null;
        }

        // Full status retains the original row, fingerprint and base sequence needed for ordered rebases.
        if (($record['command_id'] ?? null) !== $key || ($record['generation'] ?? null) !== $generation
            || ($record['id'] ?? null) !== ($pending['command_row_id'] ?? null)
            || ($record['fingerprint'] ?? null) !== ($pending['fingerprint'] ?? null)
            || ! in_array($record['state'] ?? null, ['committed', 'rejected'], true)
            || ($record['state'] === 'committed' && (! is_string($record['receipt_id'] ?? null) || $record['receipt_id'] === ''))
            || ($terminal !== null && ($terminal['state'] !== $record['state'] || $terminal['receipt_id'] !== ($record['receipt_id'] ?? null)))) {
            return null;
        }

        return $record;
    }

    /**
     * @param  array<array-key, mixed>  $raw
     * @return array<string, mixed>
     */
    private function stringMap(array $raw): array
    {
        $out = [];
        foreach ($raw as $k => $v) {
            $out[(string) $k] = $v;
        }

        return $out;
    }

    public static function canonicalDigest(mixed $value): string
    {
        return hash('sha256', json_encode(self::canonical($value), JSON_THROW_ON_ERROR));
    }

    public static function deterministicUuid(string $seed): string
    {
        $hash = hash('sha256', $seed);
        $b = substr($hash, 0, 32);
        $timeHi = (hexdec(substr($b, 12, 4)) & 0x0FFF) | 0x4000;
        $clockSeq = (hexdec(substr($b, 16, 4)) & 0x3FFF) | 0x8000;

        return sprintf(
            '%s-%s-%04x-%04x-%s',
            substr($b, 0, 8),
            substr($b, 8, 4),
            $timeHi,
            $clockSeq,
            substr($b, 20, 12),
        );
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::canonical(...), $value);
    }
}

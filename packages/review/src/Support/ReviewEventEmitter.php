<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Support;

use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Internal;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\EditorPro\Review\Enums\ReviewEventType;
use Vaulter\EditorPro\Review\Events\ReviewDomainEvent;
use Vaulter\EditorPro\Review\Repositories\ReviewLookup;
use Vaulter\Events\EventRecorder;
use Vaulter\ValueObjects\Access\ActorRef;
use Vaulter\ValueObjects\Events\EventScope;
use Vaulter\ValueObjects\Events\EventSubject;

/**
 * Safely emits review outbox domain events inside an active `VaulterDatabase` transaction.
 */
#[Internal]
final readonly class ReviewEventEmitter
{
    public function __construct(
        private VaulterDatabase $database,
        private ReviewLookup $lookup,
        private ?Container $container = null,
    ) {}

    /** @param array<string, mixed> $payload */
    public function emit(
        DriveContext $context,
        ReviewEventType $type,
        int|string $nodeId,
        array $payload,
        ?ActorRef $actor = null,
        ?string $correlationId = null,
    ): void {
        if ($this->container === null || ! $this->container->bound(EventRecorder::class)) {
            return;
        }
        if ($this->database->connection()->transactionLevel() === 0) {
            return;
        }

        $recorder = $this->container->make(EventRecorder::class);
        $profile = $this->lookup->driveProfile($context->operation->scope->id);
        $recorder->record(new ReviewDomainEvent(
            eventType: $type,
            eventScope: new EventScope(
                tenantId: $context->operation->tenant->id,
                driveId: $context->operation->scope->id,
                profile: $profile,
            ),
            eventSubject: new EventSubject('node', $nodeId),
            payload: $payload,
            actor: $actor ?? $context->actor->ref(),
            correlationId: $correlationId ?? $context->correlationId,
        ));
    }
}

<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Events;

use Carbon\CarbonImmutable;
use Override;
use Packman\Attributes\Internal;
use Vaulter\EditorPro\Review\Enums\ReviewEventType;
use Vaulter\Events\DomainEvent;
use Vaulter\ValueObjects\Access\ActorRef;
use Vaulter\ValueObjects\Events\EventScope;
use Vaulter\ValueObjects\Events\EventSubject;

/** Outbox domain event emitted synchronously inside Review write transactions. */
#[Internal]
final readonly class ReviewDomainEvent extends DomainEvent
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        private ReviewEventType $eventType,
        private EventScope $eventScope,
        private EventSubject $eventSubject,
        private array $payload,
        ActorRef $actor,
        string $correlationId,
        ?string $eventId = null,
        ?CarbonImmutable $occurredAt = null,
    ) {
        parent::__construct(
            actor: $actor,
            correlationId: $correlationId,
            eventId: $eventId,
            occurredAt: $occurredAt,
        );
    }

    #[Override]
    public function type(): ReviewEventType
    {
        return $this->eventType;
    }

    #[Override]
    public function scope(): EventScope
    {
        return $this->eventScope;
    }

    #[Override]
    public function subject(): EventSubject
    {
        return $this->eventSubject;
    }

    /** @return array<string, mixed> */
    #[Override]
    public function data(): array
    {
        return $this->payload;
    }
}

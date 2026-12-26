<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Data;

use DateTimeImmutable;
use Packman\Attributes\Api;
use Vaulter\EditorPro\Exchange\Enums\ExchangeFormat;

/**
 * Input command for creating a verifiable immutable document release artifact.
 */
#[Api(since: '1.0')]
final readonly class CreateReleaseInput
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        public ExchangeFormat|string $format = ExchangeFormat::Docx,
        public ?string $profileId = null,
        public ?string $title = null,
        public ?string $approvalId = null,
        public ?DateTimeImmutable $expiresAt = null,
        public array $options = [],
        public ?string $recipientSubject = null,
    ) {}

    public function formatName(): string
    {
        return $this->format instanceof ExchangeFormat
            ? $this->format->value
            : strtolower(trim($this->format));
    }
}

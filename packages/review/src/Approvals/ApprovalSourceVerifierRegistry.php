<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Approvals;

use InvalidArgumentException;
use Packman\Attributes\Api;
use Vaulter\EditorPro\Review\Contracts\ApprovalSourceVerifier;

/**
 * Registry of {@see ApprovalSourceVerifier} implementations keyed by `source_kind`.
 */
#[Api(since: '1.0')]
final class ApprovalSourceVerifierRegistry
{
    public const string TAG = 'vaulter.review.approval_source_verifiers';

    /** @var array<string, ApprovalSourceVerifier> */
    private array $verifiers = [];

    /** @param iterable<ApprovalSourceVerifier> $verifiers */
    public function __construct(iterable $verifiers = [])
    {
        foreach ($verifiers as $verifier) {
            $this->register($verifier);
        }
    }

    public function register(ApprovalSourceVerifier $verifier): void
    {
        $kind = trim($verifier->sourceKind());
        if ($kind === '' || strlen($kind) > 48) {
            throw new InvalidArgumentException(sprintf(
                '[Vaulter Review] Approval source kind "%s" must be 1..48 bytes.',
                $verifier->sourceKind(),
            ));
        }

        $this->verifiers[$kind] = $verifier;
    }

    public function forKind(string $sourceKind): ?ApprovalSourceVerifier
    {
        return $this->verifiers[$sourceKind] ?? null;
    }

    public function has(string $sourceKind): bool
    {
        return isset($this->verifiers[$sourceKind]);
    }

    /** @return list<string> */
    public function kinds(): array
    {
        return array_keys($this->verifiers);
    }

    /** @return array<string, ApprovalSourceVerifier> */
    public function all(): array
    {
        return $this->verifiers;
    }
}

<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Support;

use DateTimeImmutable;
use Packman\Attributes\Internal;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\EditorPro\Review\Enums\HoldReason;
use Vaulter\EditorPro\Review\Enums\PinReason;

#[Internal]
final class RevisionRetentionGuard
{
    public static function requiredAbility(PinReason|HoldReason $reason): Ability
    {
        return match ($reason instanceof PinReason ? HoldReason::fromPinReason($reason) : $reason) {
            HoldReason::ReviewBase, HoldReason::CommentHistory => Ability::Comment,
            HoldReason::ManualVersion, HoldReason::ExchangeSource, HoldReason::ApprovalAssignment, HoldReason::ReleasedReport => Ability::Edit,
        };
    }

    public static function commenterExpiry(
        PinReason|HoldReason $reason,
        string $owner,
        string $actor,
        ?DateTimeImmutable $current,
        ?DateTimeImmutable $requested,
    ): ?DateTimeImmutable {
        if ($owner !== $actor || self::requiredAbility($reason) === Ability::Edit) {
            throw PermissionDeniedException::forAbility(Ability::Edit->value);
        }

        return $current === null || $requested === null ? null : max($current, $requested);
    }
}

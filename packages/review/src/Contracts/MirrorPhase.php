<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Contracts;

enum MirrorPhase: string
{
    case Prepared = 'prepared';
    case Approved = 'approved';
    case Committed = 'committed';
    case Declined = 'declined';
    case Expired = 'expired';
    case Conflict = 'conflict';
    case Unavailable = 'unavailable';

    public function terminal(): bool
    {
        return $this !== self::Prepared && $this !== self::Approved;
    }
}

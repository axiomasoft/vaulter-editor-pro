<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Contracts;

enum LegacyAttachResult: string
{
    case Attached = 'attached';
    case Duplicate = 'duplicate';
    case ScopeMismatch = 'scope_mismatch';
    case NotFound = 'not_found';
}

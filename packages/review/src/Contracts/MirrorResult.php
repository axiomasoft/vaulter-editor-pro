<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Contracts;

enum MirrorResult: string
{
    case Projected = 'projected';
    case AlreadyApplied = 'already_applied';
    case WorkspaceOnly = 'workspace_only';
    case IdentityMismatch = 'mirror_identity_mismatch';
}

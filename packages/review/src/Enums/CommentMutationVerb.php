<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Enums;

use Packman\Attributes\Internal;

/** Mutation verbs for anchored-comment idempotency replay authorization. */
#[Internal]
enum CommentMutationVerb: string
{
    case Add = 'add';
    case Edit = 'edit';
    case Archive = 'archive';
    case Resolve = 'resolve';
    case Reopen = 'reopen';
    case Reanchor = 'reanchor';
}

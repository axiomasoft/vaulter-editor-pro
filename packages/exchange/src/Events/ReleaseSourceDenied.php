<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Events;

use Packman\Attributes\Api;

/** Audit a refused delivery without logging the document, workbook, selector or source value. */
#[Api(since: '1.0')]
final readonly class ReleaseSourceDenied
{
    public function __construct(public ?string $releaseId, public string $operation) {}
}

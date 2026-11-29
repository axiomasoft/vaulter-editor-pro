<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Contracts;

use Vaulter\Drive\Operations\DriveContext;

interface ProposalMirrorPort
{
    public const CONTRACT_VERSION = 1;

    public function contractVersion(): int;

    public function project(OfficeMirrorState $event, ?DriveContext $editContext): MirrorResult;

    public function scanLegacyProposals(string $tenantId, ?string $cursor, int $limit): LegacyMirrorPage;

    public function attachLegacySuggestion(LegacyMirrorKey $key, OfficeMirrorState $authoritative): LegacyAttachResult;
}

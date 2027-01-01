<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Vaulter\Drive\Data\Snapshots\NodeSnapshot;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\EditorPro\Review\Data\BindRevisionApprovalInput;
use Vaulter\EditorPro\Review\Data\RecordApprovalOutcomeInput;
use Vaulter\EditorPro\Review\Data\RevisionApprovalData;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ApprovalDecisionPolicy
{
    public function canBind(DriveContext $context, NodeSnapshot $node, BindRevisionApprovalInput $input): bool;

    public function canDecide(DriveContext $context, RevisionApprovalData $approval, RecordApprovalOutcomeInput $input): bool;
}

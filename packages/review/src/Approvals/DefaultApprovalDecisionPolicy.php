<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Approvals;

use Override;
use Packman\Attributes\Internal;
use Vaulter\Drive\Data\Snapshots\NodeSnapshot;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\EditorPro\Review\Contracts\ApprovalDecisionPolicy;
use Vaulter\EditorPro\Review\Data\BindRevisionApprovalInput;
use Vaulter\EditorPro\Review\Data\RecordApprovalOutcomeInput;
use Vaulter\EditorPro\Review\Data\RevisionApprovalData;
use Vaulter\Support\Identity;

#[Internal]
final class DefaultApprovalDecisionPolicy implements ApprovalDecisionPolicy
{
    #[Override]
    public function canBind(DriveContext $context, NodeSnapshot $node, BindRevisionApprovalInput $input): bool
    {
        // The operation already requires Edit.
        return true;
    }

    #[Override]
    public function canDecide(DriveContext $context, RevisionApprovalData $approval, RecordApprovalOutcomeInput $input): bool
    {
        if ($context->actor->isSystem()) {
            return true;
        }

        $ref = $context->actor->ref();
        if ($ref->id === null) {
            return false;
        }

        $subject = ($ref->type ?? 'user').':'.Identity::stringify($ref->id);
        if (strlen($subject) > 255) {
            return false;
        }

        return $approval->assigneeSubject === $subject
            && $approval->requestedBySubject !== $subject
            && ($input->assigneeSubject === null || $input->assigneeSubject === $approval->assigneeSubject);
    }

    public static function actorSubject(DriveContext $context): string
    {
        $ref = $context->actor->ref();
        if ($context->actor->isSystem()) {
            return mb_strcut('system:'.($ref->reason ?? 'review'), 0, 255, 'UTF-8');
        }

        return mb_strcut(($ref->type ?? 'user').':'.Identity::stringify($ref->id), 0, 255, 'UTF-8');
    }
}

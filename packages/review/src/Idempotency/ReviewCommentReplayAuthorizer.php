<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Idempotency;

use Packman\Attributes\Internal;
use Vaulter\Documents\Configuration\DocumentsOptions;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Exceptions\Profiles\ProfileRestrictionException;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Review\Data\AnchoredCommentData;
use Vaulter\EditorPro\Review\Enums\CommentMutationVerb;
use Vaulter\EditorPro\Review\Support\ReviewDriveHandle;
use Vaulter\Idempotency\ReplayAuthorizer;
use Vaulter\Idempotency\ResourceRef;
use Vaulter\Support\Identity;

/**
 * Re-authorizes idempotent replay for review comment mutations (`add`, `edit`, `archive`, `resolve`, `reopen`, `reanchor`).
 */
#[Internal]
final class ReviewCommentReplayAuthorizer implements ReplayAuthorizer
{
    public const string AUTHORED = 'node-author';

    public const string VERB_ADD = CommentMutationVerb::Add->value;

    public const string VERB_EDIT = CommentMutationVerb::Edit->value;

    public const string VERB_ARCHIVE = CommentMutationVerb::Archive->value;

    public const string VERB_RESOLVE = CommentMutationVerb::Resolve->value;

    public const string VERB_REOPEN = CommentMutationVerb::Reopen->value;

    public const string VERB_REANCHOR = CommentMutationVerb::Reanchor->value;

    private bool $provedByAuthorship = false;

    private readonly CommentMutationVerb $verb;

    public function __construct(
        private readonly DriveContext $context,
        private readonly Vaulter $vaulter,
        private readonly DocumentsOptions $documentsOptions,
        CommentMutationVerb|string $verb,
        private readonly string $nodeId,
    ) {
        $this->verb = $verb instanceof CommentMutationVerb ? $verb : CommentMutationVerb::from($verb);
    }

    public function provedByAuthorship(): void
    {
        if ($this->verb !== CommentMutationVerb::Add) {
            $this->provedByAuthorship = true;
        }
    }

    public function scope(mixed $result): ResourceRef
    {
        if ($result instanceof AnchoredCommentData) {
            $isAuthor = $this->verb !== CommentMutationVerb::Add && $this->isActorAuthor($result->comment->authorType, $result->comment->authorId);

            return new ResourceRef($isAuthor ? self::AUTHORED : 'node', $result->comment->nodeId);
        }

        return new ResourceRef($this->provedByAuthorship ? self::AUTHORED : 'node', $this->nodeId);
    }

    public function authorize(?ResourceRef $resource, ?ResourceRef $scope): void
    {
        $targetNodeId = $resource?->kind === 'node'
            ? $resource->id
            : ($scope !== null && in_array($scope->kind, ['node', self::AUTHORED], true) ? $scope->id : $this->nodeId);

        $drive = ReviewDriveHandle::activeFromContext($this->vaulter, $this->context);

        // Enforces View + live node existence (trashed/hidden -> NodeNotFoundException).
        $drive->nodes()->find($targetNodeId);

        if (! $this->documentsOptions->comments->enabled || ! $drive->profile()->commentsEnabled()) {
            throw ProfileRestrictionException::forOperation('comments');
        }

        $abilities = $drive->nodes()->abilities($targetNodeId)->flags;
        if (! ($abilities[Ability::Comment->value] ?? false)) {
            throw PermissionDeniedException::forAbility(Ability::Comment->value);
        }

        $authored = $scope?->kind === self::AUTHORED;
        if ($this->verb === CommentMutationVerb::Edit && ! $authored) {
            throw PermissionDeniedException::forAction('comment.edit');
        }
        if ($this->verb !== CommentMutationVerb::Add && ! $authored && ! ($abilities[Ability::Edit->value] ?? false)) {
            throw PermissionDeniedException::forAbility(Ability::Edit->value);
        }
    }

    private function isActorAuthor(string $authorType, string $authorId): bool
    {
        $actor = $this->context->actor->ref();

        return ! $this->context->actor->isSystem()
            && $actor->id !== null
            && $actor->type === $authorType
            && Identity::stringify($actor->id) === $authorId;
    }
}

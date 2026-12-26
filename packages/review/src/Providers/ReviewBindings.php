<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Providers;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use Packman\Config\Exceptions\InvalidConfiguration;
use Packman\Config\Laravel\ConfigSectionRegistration;
use Vaulter\Documents\Merge\ReviewMergeGuard as ReviewMergeGuardContract;
use Vaulter\EditorPro\Review\Anchors\SelectorValidator;
use Vaulter\EditorPro\Review\Anchors\SnapshotAnchorResolver;
use Vaulter\EditorPro\Review\Configuration\ReviewOptions;
use Vaulter\EditorPro\Review\Contracts\ApprovedReleaseLookup;
use Vaulter\EditorPro\Review\Contracts\ProposalMirrorPort;
use Vaulter\EditorPro\Review\Contracts\RevisionApprovalPort;
use Vaulter\EditorPro\Review\Http\Support\ReviewPreconditions;
use Vaulter\EditorPro\Review\Operations\AnchoredCommentOperations;
use Vaulter\EditorPro\Review\Operations\ProjectOfficeProposal;
use Vaulter\EditorPro\Review\Operations\RevisionApprovalOperations;
use Vaulter\EditorPro\Review\Operations\RevisionHoldOperations;
use Vaulter\EditorPro\Review\Operations\RevisionPinOperations;
use Vaulter\EditorPro\Review\Operations\SuggestionOperations;
use Vaulter\EditorPro\Review\Repositories\CommentAnchorRepository;
use Vaulter\EditorPro\Review\Repositories\ReviewLookup;
use Vaulter\EditorPro\Review\Repositories\RevisionApprovalRepository;
use Vaulter\EditorPro\Review\Repositories\RevisionHoldRepository;
use Vaulter\EditorPro\Review\Repositories\RevisionPinRepository;
use Vaulter\EditorPro\Review\Repositories\SuggestionRepository;
use Vaulter\EditorPro\Review\ReviewManager;
use Vaulter\EditorPro\Review\Suggestions\ReviewCapabilities;
use Vaulter\EditorPro\Review\Suggestions\ReviewMergeGuard;
use Vaulter\EditorPro\Review\Suggestions\SnapshotStructuralEdit;
use Vaulter\EditorPro\Review\Suggestions\SuggestionJournalBridge;
use Vaulter\EditorPro\Review\Suggestions\SuggestionOverlapDetector;
use Vaulter\EditorPro\Review\Support\ReviewEventEmitter;
use Vaulter\Modules\ModuleBindings;

/** Container bindings and configuration validator for `vaulter.review`. */
#[Internal]
final class ReviewBindings implements ModuleBindings
{
    public function register(Application $app): void
    {
        $config = $app->make(Repository::class);
        $marks = $config->get('vaulter-documents.tiptap.extra_marks', []);
        $attributes = $config->get('vaulter-documents.tiptap.extra_attributes', []);
        if (is_array($marks) && array_is_list($marks)) {
            $dedupedMarks = [];
            foreach ([...$marks, 'reviewSuggestion'] as $mark) {
                if (! in_array($mark, $dedupedMarks, true)) {
                    $dedupedMarks[] = $mark;
                }
            }
            $config->set('vaulter-documents.tiptap.extra_marks', $dedupedMarks);
        }
        $requiredSuggestionAttrs = [
            'suggestionId', 'kind', 'parentId', 'groupId', 'author', 'markName', 'markAttrs', 'operation',
        ];
        if (is_array($attributes) && is_array($allowed = $attributes['reviewSuggestion'] ?? []) && array_is_list($allowed)) {
            $dedupedAttrs = [];
            foreach ([...$allowed, ...$requiredSuggestionAttrs] as $attr) {
                if (! in_array($attr, $dedupedAttrs, true)) {
                    $dedupedAttrs[] = $attr;
                }
            }
            $attributes['reviewSuggestion'] = $dedupedAttrs;
            $config->set('vaulter-documents.tiptap.extra_attributes', $attributes);
        }

        $app->bind(ReviewOptions::class, static function (Container $container): ReviewOptions {
            $raw = $container->bound(Repository::class)
                ? $container->make(Repository::class)->get('vaulter-editor-pro-review', [])
                : [];

            if (! is_array($raw)) {
                throw InvalidConfiguration::forMessage('vaulter-editor-pro-review: must be an array.');
            }

            return ReviewOptions::fromArray($raw);
        });

        $validate = static function () use ($app): void {
            $app->make(ReviewOptions::class);
        };
        $app->instance('vaulter.config_validator.review', $validate);
        $app->tag('vaulter.config_validator.review', 'vaulter.config_validators');
        ConfigSectionRegistration::registerValidator($app, 'vaulter.editor-pro-review', $validate);

        $app->scoped(SelectorValidator::class);
        $app->scoped(SnapshotAnchorResolver::class);
        $app->scoped(ReviewLookup::class);
        $app->scoped(ReviewEventEmitter::class);
        $app->scoped(RevisionPinRepository::class);
        $app->scoped(RevisionHoldRepository::class);
        $app->scoped(RevisionApprovalRepository::class);
        $app->scoped(ApprovedReleaseLookup::class, RevisionApprovalRepository::class);
        $app->scoped(CommentAnchorRepository::class);
        $app->scoped(SuggestionRepository::class);
        $app->scopedIf(ProposalMirrorPort::class, ProjectOfficeProposal::class);
        $app->scoped(RevisionApprovalOperations::class);
        $app->scoped(RevisionApprovalPort::class, RevisionApprovalOperations::class);
        $app->scoped(ReviewCapabilities::class);
        $app->scoped(ReviewMergeGuardContract::class, ReviewMergeGuard::class);
        $app->scoped(SnapshotStructuralEdit::class);
        $app->scoped(SuggestionOverlapDetector::class);
        $app->scoped(SuggestionJournalBridge::class);
        $app->scoped(ReviewPreconditions::class);
        $app->scoped(ReviewManager::class);
        $app->alias(ReviewManager::class, 'vaulter.review');

        $app->bind(RevisionPinOperations::class);
        $app->bind(RevisionHoldOperations::class);
        $app->bind(AnchoredCommentOperations::class);
        $app->bind(SuggestionOperations::class);
    }

    public function boot(Application $app): void {}
}

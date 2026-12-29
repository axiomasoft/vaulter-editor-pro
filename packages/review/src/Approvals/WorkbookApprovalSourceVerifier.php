<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Approvals;

use Illuminate\Contracts\Container\Container;
use Override;
use Packman\Attributes\Internal;
use RuntimeException;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\EditorPro\Review\Configuration\ReviewOptions;
use Vaulter\EditorPro\Review\Contracts\ApprovalSourceVerifier;
use Vaulter\EditorPro\Review\Data\ApprovalSourceData;
use Vaulter\EditorPro\Review\Data\ApprovalSourceInput;
use Vaulter\EditorPro\Review\Exceptions\RevisionApprovalConflictException;
use Vaulter\EditorPro\Review\Repositories\ReviewLookup;
use Vaulter\EditorPro\Review\Repositories\RevisionApprovalRepository;
use Vaulter\EditorPro\Review\Repositories\RevisionHoldRepository;
use Vaulter\Support\Identity;

/**
 * Default {@see ApprovalSourceVerifier} adapter for pinned Vaulter Sheets workbook checkpoints
 * (`sheets.workbook_revision`).
 */
#[Internal]
final readonly class WorkbookApprovalSourceVerifier implements ApprovalSourceVerifier
{
    public function __construct(
        private DocumentsManager $documents,
        private ReviewLookup $lookup,
        private RevisionApprovalRepository $approvals,
        private ReviewOptions $options,
        private ?Container $container = null,
    ) {}

    #[Override]
    public function sourceKind(): string
    {
        return RevisionHoldRepository::WORKBOOK;
    }

    /** @param list<ApprovalSourceInput> $sources */
    #[Override]
    public function lockAndVerify(
        DriveContext $context,
        DriveHandle $drive,
        string $sourceNodeId,
        array $sources,
    ): void {
        foreach ($sources as $source) {
            if (! $this->options->enforceRetention
                || $source->sourceRevisionId === null
                || ! $this->lookup->fitsKey($source->sourceNodeId)
                || ! $this->lookup->fitsKey($source->sourceRevisionId)) {
                throw RevisionApprovalConflictException::because('Workbook retention is unavailable.', 'workbook_revision_unavailable');
            }
        }

        $this->documents->forContext($context)->lockForRelatedWrite($sourceNodeId);
        $node = $drive->nodes()->find($sourceNodeId);
        if ($node->trashedAt !== null || ! ($drive->nodes()->abilities($node)->flags[Ability::Download->value] ?? false)) {
            throw PermissionDeniedException::forAbility(Ability::Download->value);
        }

        $document = $this->lookup->documentForNode($sourceNodeId);
        foreach ($sources as $source) {
            $id = $this->lookup->connection()->table($this->lookup->table('document_revisions'))
                ->where('document_id', $document['id'])
                ->where('id', $source->sourceRevisionId)
                ->where('type', 'vaulter/spreadsheet')
                ->sharedLock()
                ->value('id');
            if ($node->id !== $source->sourceNodeId || $id === null || Identity::stringify($id) !== $source->sourceRevisionId) {
                throw RevisionApprovalConflictException::because('The selected workbook revision is unavailable.', 'workbook_revision_unavailable');
            }
            $this->verifyWorkbookValue($context, $source);
        }
    }

    #[Override]
    public function assertVisible(
        DriveContext $context,
        DriveHandle $drive,
        ApprovalSourceData $source,
    ): void {
        $node = $drive->nodes()->find($source->sourceNodeId);
        if ($node->trashedAt !== null || ! ($drive->nodes()->abilities($node)->flags[Ability::Download->value] ?? false)) {
            throw PermissionDeniedException::forAbility(Ability::Download->value);
        }
    }

    private function verifyWorkbookValue(DriveContext $context, ApprovalSourceInput $source): void
    {
        $selector = $source->sourceSelector;
        $sheet = $selector['sheet_id'] ?? null;
        $table = $selector['table_id'] ?? null;
        $rows = $selector['row_ids'] ?? null;
        $columns = $selector['column_ids'] ?? null;
        $reader = 'Vaulter\\Sheets\\Operations\\WorkbookReviewSource';
        if (! is_string($sheet)
            || ! is_string($table)
            || ! is_array($rows)
            || ! array_is_list($rows)
            || ! is_array($columns)
            || ! array_is_list($columns)
            || $rows === []
            || $columns === []
            || array_any([...$rows, ...$columns], static fn (mixed $id): bool => ! is_string($id) || $id === '')
            || $this->container === null
            || ! class_exists($reader)) {
            throw RevisionApprovalConflictException::because('Provide a pinned Sheets selector and install Sheets.', 'workbook_selector_unavailable');
        }
        $freeze = [$this->container->make($reader), 'freeze'];
        if (! is_callable($freeze)) {
            throw RevisionApprovalConflictException::because('Sheets cannot resolve this revision.', 'workbook_selector_unavailable');
        }
        try {
            $actual = $freeze($context, $source->sourceNodeId, $source->sourceRevisionId, $sheet, $table, $rows, $columns);
        } catch (RuntimeException $error) {
            if (! is_a($error, 'Vaulter\\Sheets\\Data\\WorkbookProblem')) {
                throw $error;
            }

            throw RevisionApprovalConflictException::because('Sheets cannot resolve this revision.', 'workbook_selector_unavailable');
        }
        if (! is_array($actual) || ! $this->approvals->matchesFrozenSource($source, $actual)) {
            throw RevisionApprovalConflictException::because('The selected cells differ from the checkpoint.', 'workbook_value_mismatch');
        }
    }
}

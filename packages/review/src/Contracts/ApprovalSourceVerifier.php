<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\EditorPro\Review\Data\ApprovalSourceData;
use Vaulter\EditorPro\Review\Data\ApprovalSourceInput;

/**
 * SPI for locking, verifying, and authorizing typed external sources attached to a revision approval
 * (e.g. Sheets workbook checkpoints, Slides decks, Board diagrams, HTML or PDF revisions).
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ApprovalSourceVerifier
{
    /** Unique `source_kind` identifier handled by this verifier (e.g. `sheets.workbook_revision`). */
    public function sourceKind(): string;

    /**
     * Lock and verify all approval sources of this kind targeting `$sourceNodeId` during approval binding.
     *
     * Invoked in deterministic ascending `$sourceNodeId` order after locking the primary document.
     *
     * @param  list<ApprovalSourceInput>  $sources
     */
    public function lockAndVerify(
        DriveContext $context,
        DriveHandle $drive,
        string $sourceNodeId,
        array $sources,
    ): void;

    /**
     * Assert that the acting caller is permitted to read the stored approval source evidence.
     */
    public function assertVisible(
        DriveContext $context,
        DriveHandle $drive,
        ApprovalSourceData $source,
    ): void;
}

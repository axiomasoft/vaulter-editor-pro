<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Vaulter\EditorPro\Review\Schema\ReviewSchema;
use Vaulter\Schema\VaulterMigration;

return new class extends VaulterMigration
{
    public function up(): void
    {
        Container::getInstance()->make(ReviewSchema::class)->widenCommentAnchorSelectorKind();
    }

    public function down(): void
    {
        // Selector kind widening is backwards-compatible with existing snapshot_utf16 and yjs_relative anchors.
    }
};

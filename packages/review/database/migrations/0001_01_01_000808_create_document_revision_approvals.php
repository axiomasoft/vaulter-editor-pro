<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Vaulter\EditorPro\Review\Schema\ReviewSchema;
use Vaulter\Schema\VaulterMigration;

return new class extends VaulterMigration
{
    public function up(): void
    {
        $schema = Container::getInstance()->make(ReviewSchema::class);
        $schema->create('document_revision_approvals');
        $schema->create('document_revision_approval_sources');
    }

    public function down(): void
    {
        $schema = Container::getInstance()->make(ReviewSchema::class);
        $schema->drop('document_revision_approval_sources');
        $schema->drop('document_revision_approvals');
    }
};

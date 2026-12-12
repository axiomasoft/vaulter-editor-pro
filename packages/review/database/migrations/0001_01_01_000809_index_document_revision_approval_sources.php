<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Database\Schema\Blueprint;
use Vaulter\Schema\SchemaHelpers;
use Vaulter\Schema\VaulterMigration;

return new class extends VaulterMigration
{
    public function up(): void
    {
        $helpers = Container::getInstance()->make(SchemaHelpers::class);
        $table = $helpers->table('document_revision_approval_sources');
        $helpers->schemaConnection()->table($table, static function (Blueprint $blueprint) use ($table): void {
            $blueprint->index(['source_node_id', 'source_kind', 'source_revision_id'], $table.'_checkpoint');
        });
    }

    public function down(): void
    {
        $helpers = Container::getInstance()->make(SchemaHelpers::class);
        $table = $helpers->table('document_revision_approval_sources');
        $helpers->schemaConnection()->table($table, static function (Blueprint $blueprint) use ($table): void {
            $blueprint->dropIndex($table.'_checkpoint');
        });
    }
};

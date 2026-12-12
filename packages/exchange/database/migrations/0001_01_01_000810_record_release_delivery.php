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
        $helpers->schemaConnection()->table($helpers->table('document_releases'), static function (Blueprint $table): void {
            $table->string('recipient_subject', 255)->nullable();
            $table->string('converter_version', 128)->nullable();
            $table->string('template_version', 128)->nullable();
            $table->char('docx_sha256', 64)->nullable();
        });
    }

    public function down(): void
    {
        $helpers = Container::getInstance()->make(SchemaHelpers::class);
        $name = $helpers->table('document_releases');
        if ($helpers->dbConnection()->table($name)->whereNotNull('recipient_subject')->whereNull('revoked_at')->exists()) {
            throw new LogicException('Revoke recipient-restricted releases before removing their access restrictions.');
        }
        $helpers->schemaConnection()->table($name, static function (Blueprint $table): void {
            $table->dropColumn(['recipient_subject', 'converter_version', 'template_version', 'docx_sha256']);
        });
    }
};

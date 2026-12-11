<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Vaulter\EditorPro\Exchange\Schema\ExchangeSchema;
use Vaulter\Schema\VaulterMigration;

return new class extends VaulterMigration
{
    public function up(): void
    {
        $schema = Container::getInstance()->make(ExchangeSchema::class);
        $schema->create('document_releases');
        $schema->create('document_release_sources');
    }

    public function down(): void
    {
        $schema = Container::getInstance()->make(ExchangeSchema::class);
        $schema->drop('document_release_sources');
        $schema->drop('document_releases');
    }
};

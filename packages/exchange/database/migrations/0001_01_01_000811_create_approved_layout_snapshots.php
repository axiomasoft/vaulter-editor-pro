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
        $schema->create('approved_layout_snapshots');
    }

    public function down(): void
    {
        $schema = Container::getInstance()->make(ExchangeSchema::class);
        $schema->drop('approved_layout_snapshots');
    }
};

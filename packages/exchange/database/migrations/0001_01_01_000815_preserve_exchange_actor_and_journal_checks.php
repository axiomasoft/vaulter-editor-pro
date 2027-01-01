<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Vaulter\EditorPro\Exchange\Schema\ExchangeSchema;
use Vaulter\Schema\VaulterMigration;

return new class extends VaulterMigration
{
    public function up(): void
    {
        Container::getInstance()->make(ExchangeSchema::class)->addJournalRecoveryMetadata();
    }

    public function down(): void
    {
        // Retain the identities of in-flight jobs across rollbacks.
    }
};

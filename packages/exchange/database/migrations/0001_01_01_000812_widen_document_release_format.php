<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Vaulter\EditorPro\Exchange\Schema\ExchangeSchema;
use Vaulter\Schema\VaulterMigration;

return new class extends VaulterMigration
{
    public function up(): void
    {
        Container::getInstance()->make(ExchangeSchema::class)->widenReleaseFormatConstraint();
    }

    public function down(): void
    {
        // Release format widening is backwards-compatible with existing docx and pdf releases.
    }
};

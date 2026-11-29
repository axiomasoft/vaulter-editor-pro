<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Vaulter\EditorPro\Review\Schema\ReviewSchema;
use Vaulter\Schema\VaulterMigration;

return new class extends VaulterMigration
{
    public function up(): void
    {
        Container::getInstance()->make(ReviewSchema::class)->create('review_proposal_mirrors');
    }

    public function down(): void
    {
        Container::getInstance()->make(ReviewSchema::class)->drop('review_proposal_mirrors');
    }
};

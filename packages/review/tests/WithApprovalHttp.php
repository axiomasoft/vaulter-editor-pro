<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Tests;

trait WithApprovalHttp
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('vaulter-editor-pro-review.approvals.http', 'assignee');
    }
}

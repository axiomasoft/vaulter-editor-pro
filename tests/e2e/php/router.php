<?php

declare(strict_types=1);

use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\Foundation\Application as Testbench;
use Vaulter\Collaboration\VaulterCollaborationServiceProvider;
use Vaulter\Documents\VaulterDocumentsServiceProvider;
use Vaulter\Drive\VaulterDriveServiceProvider;
use Vaulter\EditorPro\Exchange\EditorProExchangeServiceProvider;
use Vaulter\EditorPro\Review\EditorProReviewServiceProvider;
use Vaulter\EditorPro\Tests\E2E\E2eServiceProvider;
use Vaulter\Media\VaulterMediaServiceProvider;
use Vaulter\VaulterServiceProvider;

$root = dirname(__DIR__, 3);
require_once $root.'/vendor/autoload.php';
require_once __DIR__.'/E2eActingAs.php';
require_once __DIR__.'/ReviewInbox.php';
require_once __DIR__.'/E2eServiceProvider.php';

/** @var Application|null $app */
static $app = null;

if ($app === null) {
    $app = Testbench::create(
        basePath: $root.'/vendor/orchestra/testbench-core/laravel',
        options: [
            'enabled_package_discoveries' => false,
            'extra' => [
                'dont-discover' => ['*'],
                'providers' => [
                    E2eServiceProvider::class,
                    VaulterServiceProvider::class,
                    VaulterMediaServiceProvider::class,
                    VaulterDriveServiceProvider::class,
                    VaulterDocumentsServiceProvider::class,
                    VaulterCollaborationServiceProvider::class,
                    EditorProReviewServiceProvider::class,
                    EditorProExchangeServiceProvider::class,
                ],
            ],
        ],
    );

    // Only the test host delivers decisions through the PHP port.
    Gate::define('use-direct-approval-routes', static fn (): bool => false);
    foreach (['index', 'store', 'outcome'] as $action) {
        Route::getRoutes()->getByName('vaulter.v1.review.approvals.'.$action)
            ?->middleware(Authorize::using('use-direct-approval-routes'));
    }
}

$request = Request::capture();
$app->handleRequest($request);

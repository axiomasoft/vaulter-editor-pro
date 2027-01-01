<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Container\Container;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\EditorPro\Contracts\ContentProtectionPolicy;
use Vaulter\EditorPro\Review\Support\ContentProtectionGuard;

it('autoloads and enforces the host write policy without Exchange', function (): void {
    $contracts = 'axiomasoft/vaulter-editor-pro-contracts';
    $review = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    expect(data_get($review, 'require'))->toHaveKey($contracts);
    expect(data_get($review, 'require.axiomasoft/vaulter-editor-pro-exchange'))->toBeNull();

    // The monorepo autoloader also sees Exchange, so check which package actually supplied the interface.
    $source = InstalledVersions::getInstallPath($contracts).'/src/ContentProtectionPolicy.php';
    expect(interface_exists(ContentProtectionPolicy::class))->toBeTrue()
        ->and((new ReflectionClass(ContentProtectionPolicy::class))->getFileName())->toBe(realpath($source));

    $container = new Container;
    $context = DriveContext::system(AccessTestHelpers::storage(), 'review-protection');
    $write = fn () => ContentProtectionGuard::assertWriteAllowed($container, $context, 'node', 'review.comments.add');
    $write();

    $policy = Mockery::mock(ContentProtectionPolicy::class);
    $policy->shouldReceive('allowsWrite')->once()->with($context, 'node', 'review.comments.add')->andReturnFalse();
    $container->instance(ContentProtectionPolicy::class, $policy);

    expect($write)->toThrow(PermissionDeniedException::class);
});

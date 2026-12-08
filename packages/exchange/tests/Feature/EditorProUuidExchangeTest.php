<?php

declare(strict_types=1);

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Str;
use Vaulter\Collaboration\Persistence\CommandActor;
use Vaulter\Configuration\TenancyOptions;
use Vaulter\Contracts\Tenancy\TenantResolver;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Exchange\Operations\ExchangeOperations;
use Vaulter\EditorPro\Exchange\Tests\TestCase;
use Vaulter\EditorPro\Review\Suggestions\SuggestionJournalBridge;
use Vaulter\Tenancy\Tenancy;
use Vaulter\Testing\Fixtures\TestUser;
use Vaulter\Testing\Tenancy\MutableTenantResolver;

uses(TestCase::class, DatabaseMigrations::class);

afterEach(function (): void {
    MutableTenantResolver::clearFixtureStamps();
});

it('preserves full UUID tenant_id across buildCommandActor and SuggestionJournalBridge without integer truncation', function (): void {
    $tenantUuid = '01950000-0000-7000-8000-0000000000ab';
    $subjectUuid = (string) Str::uuid7();

    config()->set('vaulter.tenancy.enabled', true);
    config()->set('vaulter.tenancy.resolver', MutableTenantResolver::class);
    app()->forgetInstance(TenancyOptions::class);
    app()->forgetInstance(Tenancy::class);
    $resolver = new MutableTenantResolver;
    $resolver->tenant = $tenantUuid;
    app()->instance(TenantResolver::class, $resolver);

    $owner = (new class extends Authenticatable
    {
        protected $table = 'users';

        protected $keyType = 'string';

        public $incrementing = false;

        public function getMorphClass(): string
        {
            return (new TestUser)->getMorphClass();
        }
    })->forceFill([
        'id' => $subjectUuid,
        'name' => 'UUID Editor Actor',
        'email' => 'uuid-editor@vaulter.test',
    ]);
    $owner->exists = true;

    $storage = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: $subjectUuid);

    $drive = app(Vaulter::class)->drive($storage)->actingAs($owner);
    $docNode = app(DocumentsManager::class)->in($drive)->create('uuid-tenant-doc', 'vaulter/rich-text', [
        'type' => 'doc',
        'content' => [['type' => 'paragraph', 'attrs' => ['blockId' => 'blk_1'], 'content' => [['type' => 'text', 'text' => 'UUID actor test']]]],
    ]);

    $exchangeOps = $drive->extension(ExchangeOperations::class);
    $method = new ReflectionMethod(ExchangeOperations::class, 'buildCommandActor');
    $method->setAccessible(true);

    /** @var CommandActor $exchangeActor */
    $exchangeActor = $method->invoke($exchangeOps, $docNode->id, $tenantUuid);
    expect($exchangeActor->tenant)->toBe($tenantUuid)
        ->and($exchangeActor->subject)->toContain($subjectUuid);

    /** @var CommandActor $fallbackZeroActor */
    $fallbackZeroActor = $method->invoke($exchangeOps, $docNode->id, 0);
    expect($fallbackZeroActor->tenant)->toBe($tenantUuid);

    $ctxProp = new ReflectionProperty(ExchangeOperations::class, 'context');
    $ctxProp->setAccessible(true);
    /** @var DriveContext $uuidBridgeContext */
    $uuidBridgeContext = $ctxProp->getValue($exchangeOps);

    $bridge = new SuggestionJournalBridge(app());
    $uuidBridgeActor = $bridge->actor($uuidBridgeContext, $docNode->id, 'user/'.$subjectUuid);
    expect($uuidBridgeActor->tenant)->toBe($tenantUuid);

    config()->set('vaulter.tenancy.enabled', false);
    app()->forgetInstance(TenancyOptions::class);
    app()->forgetInstance(Tenancy::class);
    $storageNoTenant = AccessTestHelpers::storage();
    AccessTestHelpers::grant($storageNoTenant->rootNode, RoleRegistry::OWNER, subjectId: $subjectUuid);
    $driveNoTenant = app(Vaulter::class)->drive($storageNoTenant)->actingAs($owner);
    $noTenantOps = $driveNoTenant->extension(ExchangeOperations::class);
    /** @var DriveContext $contextWithoutTenant */
    $contextWithoutTenant = $ctxProp->getValue($noTenantOps);
    $blankBridgeActor = $bridge->actor($contextWithoutTenant, $docNode->id, 'user/'.$subjectUuid);
    expect($blankBridgeActor->tenant)->toBeNull();

    /** @var CommandActor $nilSentinelUuidActor */
    $nilSentinelUuidActor = $method->invoke($noTenantOps, $docNode->id, '00000000-0000-0000-0000-000000000000');
    /** @var CommandActor $nilSentinelIntActor */
    $nilSentinelIntActor = $method->invoke($noTenantOps, $docNode->id, 0);
    expect($nilSentinelUuidActor->tenant)->toBeNull()
        ->and($nilSentinelIntActor->tenant)->toBeNull();
});

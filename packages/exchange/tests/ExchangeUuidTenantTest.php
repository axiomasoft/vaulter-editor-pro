<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Exchange\Operations\ExchangeOperations;
use Vaulter\EditorPro\Exchange\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('passes the normalized document tenant to the command actor when the drive has no tenant', function (string $tenant): void {
    $drive = app(Vaulter::class)->drive(AccessTestHelpers::storage())->actingAs(AccessTestHelpers::user());
    $operations = $drive->extension(ExchangeOperations::class);
    $actor = (new ReflectionMethod($operations, 'buildCommandActor'))->invoke($operations, '1', ' '.$tenant.' ');
    expect($actor->tenant)->toBe($tenant);
})->with(['01950000-0000-7000-8000-0000000000ab', 'workspace-west']);

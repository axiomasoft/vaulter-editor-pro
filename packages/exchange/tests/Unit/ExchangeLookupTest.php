<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Configuration\IdsOptions;
use Vaulter\Database\VaulterDatabase;
use Vaulter\EditorPro\Exchange\Repositories\ExchangeLookup;
use Vaulter\EditorPro\Exchange\Support\Payload;

it('enforces driver-specific 64-bit BIGINT bounds in ExchangeLookup::fitsKey()', function (string $driver, string $max, string $overflow): void {
    $conn = Mockery::mock(Connection::class);
    $conn->shouldReceive('getDriverName')->andReturn($driver);
    $manager = Mockery::mock(DatabaseManager::class);
    $manager->shouldReceive('connection')->andReturn($conn);
    $db = new VaulterDatabase(new DatabaseOptions, $manager, new Container);

    $lookup = new ExchangeLookup($db, new DatabaseOptions, new IdsOptions(strategy: 'bigint'));

    expect($lookup->fitsKey('0'))->toBeTrue()
        ->and($lookup->fitsKey($max))->toBeTrue()
        ->and($lookup->fitsKey($overflow))->toBeFalse()
        ->and($lookup->fitsKey('-1'))->toBeFalse()
        ->and($lookup->fitsKey(''))->toBeFalse();
})->with([
    'pgsql signed bigint' => ['pgsql', '9223372036854775807', '9223372036854775808'],
    'sqlite signed bigint' => ['sqlite', '9223372036854775807', '9223372036854775808'],
    'mysql unsigned bigint' => ['mysql', '18446744073709551615', '18446744073709551616'],
    'mariadb unsigned bigint' => ['mariadb', '18446744073709551615', '18446744073709551616'],
]);

it('validates uuid7 and ulid keys and produces deterministic UUIDv4 proposal IDs', function (): void {
    $db = new VaulterDatabase(new DatabaseOptions, Mockery::mock(DatabaseManager::class), new Container);
    $uuidLookup = new ExchangeLookup($db, new DatabaseOptions, new IdsOptions(strategy: 'uuid7'));
    $ulidLookup = new ExchangeLookup($db, new DatabaseOptions, new IdsOptions(strategy: 'ulid'));
    $uuid = (string) Str::uuid7();
    $ulid = (string) Str::ulid();

    expect($uuidLookup->fitsKey($uuid))->toBeTrue()
        ->and($uuidLookup->fitsKey('not-a-uuid'))->toBeFalse()
        ->and($ulidLookup->fitsKey($ulid))->toBeTrue()
        ->and($ulidLookup->fitsKey('not-a-ulid'))->toBeFalse();

    $p1 = ExchangeLookup::journalProposalId('job-1', 'cmd-1');
    $p2 = ExchangeLookup::journalProposalId('job-1', 'cmd-1');
    expect($p1)->toBe($p2)
        ->and($p1)->toBe(Payload::deterministicUuid('proposal:job-1:cmd-1'))
        ->and(Str::isUuid($p1))->toBeTrue();
});

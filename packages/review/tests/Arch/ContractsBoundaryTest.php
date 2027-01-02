<?php

declare(strict_types=1);

use Packman\Attributes\Api;
use Packman\Attributes\Spi;
use Symfony\Component\Finder\Finder;

it('marks every contract type in packages/contracts/src as Api or Spi without Internal or Eloquent leaks', function (): void {
    $contractsDir = dirname(__DIR__, 3).'/contracts/src';
    $files = iterator_to_array((new Finder)->files()->in($contractsDir)->name('*.php'));

    expect($files)->not->toBeEmpty();

    foreach ($files as $file) {
        $contents = $file->getContents();
        expect($contents)->not->toContain('Illuminate\\Database\\Eloquent')
            ->and($contents)->not->toContain('#[Internal');

        $className = 'Vaulter\\EditorPro\\Contracts\\'.$file->getBasename('.php');
        $ref = new ReflectionClass($className);
        $hasPublicAttr = $ref->getAttributes(Api::class) !== [] || $ref->getAttributes(Spi::class) !== [];

        expect($hasPublicAttr)->toBeTrue("Expected {$className} to be marked #[Api] or #[Spi].");
    }
});

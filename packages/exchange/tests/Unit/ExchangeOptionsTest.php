<?php

declare(strict_types=1);

use Packman\Config\Exceptions\InvalidConfiguration;
use Vaulter\EditorPro\Exchange\Configuration\ExchangeOptions;

it('validates defaults and rejects unknown keys in ExchangeOptions', function (): void {
    $options = ExchangeOptions::fromArray([]);

    expect($options->formats)->toBe(['docx'])
        ->and($options->defaultProfile)->toBe('discussions')
        ->and($options->maxPreviewBytes)->toBe($options->maxImportBytes)
        ->and($options->jobTimeoutSeconds)->toBeGreaterThanOrEqual(60)
        ->and($options->leaseSeconds)->toBe($options->jobTimeoutSeconds + 10);

    expect(fn (): ExchangeOptions => ExchangeOptions::fromArray(['unknown_key' => true]))
        ->toThrow(InvalidConfiguration::class);
});

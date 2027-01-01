<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\File;
use Vaulter\EditorPro\Exchange\Configuration\ExchangeOptions;
use Vaulter\EditorPro\Exchange\Exceptions\ExchangeException;
use Vaulter\EditorPro\Exchange\Runtime\NodeDocxExchangeRuntime;
use Vaulter\EditorPro\Exchange\Tests\TestCase;

uses(TestCase::class, DatabaseMigrations::class);

beforeEach(function (): void {
    $this->root = sys_get_temp_dir().'/exchange-test-'.bin2hex(random_bytes(12));
    mkdir($this->root, 0700);
    config()->set('vaulter-editor-pro-exchange.temp_dir', $this->root.'/private');
});

afterEach(function (): void {
    File::deleteDirectory($this->root);
});

it('isolates DOCX transfers and the Node environment in each worker mode', function (bool $persistent): void {
    $script = $this->root.'/probe.mjs';
    file_put_contents($script, <<<'JS'
        import { statSync } from 'node:fs';
        import { createInterface } from 'node:readline';
        for await (const line of createInterface({input: process.stdin})) {
            const request = JSON.parse(line);
            const path = request.docx_path ?? request.output_path;
            const report = {
                path, mode: statSync(path).mode & 0o777, keys: Object.keys(process.env),
                tmp: process.env.TMPDIR, options: process.env.NODE_OPTIONS
            };
            console.log(JSON.stringify({version: 1, request_id: request.request_id, ok: true,
                document: {}, blocked: true, report}));
        }
        JS);
    $options = ExchangeOptions::fromArray([
        'cli_path' => $script, 'persistent_worker' => $persistent,
        'temp_dir' => $this->root.'/private', 'node_heap_mb' => 128,
    ]);
    $runtime = new NodeDocxExchangeRuntime($options);
    $parent = getenv();
    $previous = $_ENV;
    try {
        foreach (['APP_KEY', 'DB_PASSWORD', 'AWS_SECRET_ACCESS_KEY', 'NODE_OPTIONS'] as $name) {
            $_ENV[$name] = 'parent-only';
            putenv($name.'=parent-only');
        }
        $import = $runtime->importDocx('private bytes', 'standard');
        $export = $runtime->exportDocx([], 'standard');
        expect(fileperms($options->tempDir) & 0777)->toBe(0700);
        foreach ([$import->report, $export->report] as $report) {
            expect(dirname($report['path']))->toBe($options->tempDir)
                ->and($report['mode'])->toBe(0600)
                ->and(file_exists($report['path']))->toBeFalse()
                ->and($report['tmp'])->toBe($options->tempDir)
                ->and($report['options'])->toBe('--max-old-space-size=128')
                ->and(array_diff($report['keys'], ['PATH', 'LANG', 'LC_ALL', 'TMPDIR', 'NODE_OPTIONS']))->toBe([]);
        }
    } finally {
        $runtime->shutdown();
        $_ENV = $previous;
        foreach (['APP_KEY', 'DB_PASSWORD', 'AWS_SECRET_ACCESS_KEY', 'NODE_OPTIONS'] as $name) {
            putenv(isset($parent[$name]) ? $name.'='.$parent[$name] : $name);
        }
    }
})->with([false, true]);

it('sweeps only stale DOCX files after the effective lease during recovery', function (): void {
    config()->set('vaulter-editor-pro-exchange.lease_seconds', 5);
    $options = app(ExchangeOptions::class);
    $dir = $options->tempDir;
    mkdir($dir, 0700);
    $old = time() - $options->leaseSeconds - 5;
    touch($dir.'/vedx-in-old', $old);
    touch($dir.'/vedx-out-old', $old);
    touch($dir.'/vedx-out-fresh', time() - 15);
    touch($dir.'/unrelated', $old);
    touch($this->root.'/vedx-in-outside', $old);
    symlink($this->root.'/vedx-in-outside', $dir.'/vedx-in-link');

    $this->artisan('vaulter-editor-pro-exchange:recover')
        ->expectsOutputToContain('Recovered 0 exchange job(s)')
        ->expectsOutputToContain('Swept 2 stale DOCX temp file(s).')
        ->assertSuccessful();

    expect(scandir($dir))->toBe(['.', '..', 'unrelated', 'vedx-in-link', 'vedx-out-fresh'])
        ->and(is_link($dir.'/vedx-in-link'))->toBeTrue()
        ->and(file_exists($this->root.'/vedx-in-outside'))->toBeTrue();
});

it('refuses a symlinked temp directory for both allocation and recovery', function (): void {
    mkdir($this->root.'/outside', 0700);
    touch($this->root.'/outside/vedx-in-old', time() - 3600);
    symlink($this->root.'/outside', $this->root.'/private');
    $runtime = app(NodeDocxExchangeRuntime::class);
    expect(fn () => $runtime->importDocx('private', 'standard'))->toThrow(ExchangeException::class, 'unsafe');
    $this->artisan('vaulter-editor-pro-exchange:recover')->expectsOutputToContain('Swept 0')->assertSuccessful();
    expect(file_exists($this->root.'/outside/vedx-in-old'))->toBeTrue();
});

it('handles an unreadable temp directory gracefully during recovery and scopes default temp dir per application', function (): void {
    $dir = $this->root.'/unreadable';
    mkdir($dir, 0300);
    try {
        config()->set('vaulter-editor-pro-exchange.temp_dir', $dir);
        $this->artisan('vaulter-editor-pro-exchange:recover')->expectsOutputToContain('Swept 0')->assertSuccessful();
    } finally {
        chmod($dir, 0700);
    }

    expect((new ExchangeOptions)->tempDir)->not->toBe(sys_get_temp_dir().'/vaulter-exchange')
        ->and((new ExchangeOptions)->tempDir)->toStartWith(sys_get_temp_dir().'/vaulter-exchange-');
});

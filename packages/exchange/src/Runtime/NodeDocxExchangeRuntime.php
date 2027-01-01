<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Runtime;

use Illuminate\Support\Str;
use JsonException;
use Packman\Attributes\Internal;
use Symfony\Component\Process\Process;
use Vaulter\EditorPro\Exchange\Configuration\ExchangeOptions;
use Vaulter\EditorPro\Exchange\Contracts\DocxExchangeRuntime;
use Vaulter\EditorPro\Exchange\Data\ExchangeRuntimeExportResult;
use Vaulter\EditorPro\Exchange\Data\ExchangeRuntimeImportResult;
use Vaulter\EditorPro\Exchange\Exceptions\ExchangeException;
use Vaulter\Support\CheckedStream;

/**
 * Executes `@vaulter/editor-pro-docx` in an isolated Node subprocess using temp-file binary
 * transfer (`0600`) and optional persistent `--persistent` NDJSON worker mode.
 */
#[Internal]
final class NodeDocxExchangeRuntime implements DocxExchangeRuntime
{
    /** @var resource|null */
    private mixed $workerProcess = null;

    /** @var array{0: resource, 1: resource, 2: resource}|null */
    private ?array $workerPipes = null;

    private readonly DocxTempFiles $tempFiles;

    public function __construct(private readonly ExchangeOptions $options)
    {
        $this->tempFiles = new DocxTempFiles($options);
    }

    public function __destruct()
    {
        $this->shutdown();
    }

    public function shutdown(): void
    {
        if ($this->workerPipes !== null) {
            foreach ($this->workerPipes as $pipe) {
                if (is_resource($pipe)) {
                    @fclose($pipe);
                }
            }
            $this->workerPipes = null;
        }
        if (is_resource($this->workerProcess)) {
            $status = proc_get_status($this->workerProcess);
            if ($status['running']) {
                // This worker belongs exclusively to this bridge. A stuck CLI
                // can ignore SIGTERM and otherwise hold proc_close indefinitely.
                @proc_terminate($this->workerProcess, 9);
            }
            @proc_close($this->workerProcess);
        }
        $this->workerProcess = null;
    }

    public function importDocx(
        string $docxBytes,
        string $profileId,
        ?array $sourceMarker = null,
        array $options = [],
    ): ExchangeRuntimeImportResult {
        $requestId = (string) Str::uuid();
        $inputPath = $this->tempFiles->create('in');

        try {
            CheckedStream::writeFile($inputPath, $docxBytes);

            $effectiveOptions = $options + ['stripSectionAndReviewMetadata' => true];
            $payload = [
                'version' => 1,
                'request_id' => $requestId,
                'operation' => 'import',
                'profile_id' => $profileId,
                'docx_path' => $inputPath,
                'quotas' => [
                    'maxEntries' => $this->options->zipMaxEntries,
                    'maxFileBytes' => $this->options->zipMaxEntryBytes,
                    'maxTotalBytes' => $this->options->zipMaxTotalBytes,
                    'maxCompressionRatio' => $this->options->zipMaxRatio,
                ],
                ...($sourceMarker !== null ? ['source_marker' => $sourceMarker] : []),
                'options' => $effectiveOptions,
            ];

            $response = $this->invoke($payload, $requestId);
        } finally {
            @unlink($inputPath);
        }

        $rawDoc = $response['document'] ?? null;
        $rawReport = $response['report'] ?? null;
        if (! is_array($rawDoc) || ! is_array($rawReport)) {
            throw ExchangeException::runtimeFailed('malformed_import_response');
        }

        /** @var array<string, mixed> $docMap */
        $docMap = self::stringKeyMap($rawDoc);
        /** @var array<string, mixed> $reportMap */
        $reportMap = self::stringKeyMap($rawReport);
        $rawSemantic = $response['semantic'] ?? null;

        return new ExchangeRuntimeImportResult(
            blocked: (bool) ($response['blocked'] ?? false),
            sourceSha256: is_string($response['source_sha256'] ?? null)
                ? $response['source_sha256']
                : hash('sha256', $docxBytes),
            document: $docMap,
            report: $reportMap,
            semantic: is_array($rawSemantic) ? self::stringKeyMap($rawSemantic) : null,
            sections: self::listOfStringMaps($response['sections'] ?? null),
            discussions: self::listOfStringMaps($response['discussions'] ?? null),
            revisions: self::listOfStringMaps($response['revisions'] ?? null),
        );
    }

    public function exportDocx(
        array $document,
        string $profileId,
        ?array $sourceMarker = null,
        array $discussions = [],
        array $options = [],
        array $sections = [],
        array $revisions = [],
    ): ExchangeRuntimeExportResult {
        $requestId = (string) Str::uuid();
        $projection = is_string($options['projection'] ?? null) ? $options['projection'] : null;
        $title = is_string($options['title'] ?? null) ? $options['title'] : null;
        $creator = is_string($options['creator'] ?? null) ? $options['creator'] : null;
        $resolvedSources = is_array($options['resolved_sources'] ?? null) ? $options['resolved_sources'] : null;

        $outputPath = $this->tempFiles->create('out');

        try {
            $payload = [
                'version' => 1,
                'request_id' => $requestId,
                'operation' => 'export',
                'profile_id' => $profileId,
                'output_path' => $outputPath,
                'document' => $document,
                ...($projection !== null ? ['projection' => $projection] : []),
                ...($sourceMarker !== null ? ['source_marker' => $sourceMarker] : []),
                ...($sections !== [] ? ['sections' => $sections] : []),
                ...($discussions !== [] ? ['discussions' => $discussions] : []),
                ...($revisions !== [] ? ['revisions' => $revisions] : []),
                ...($resolvedSources !== null ? ['resolved_sources' => $resolvedSources] : []),
                ...($title !== null ? ['title' => $title] : []),
                ...($creator !== null ? ['creator' => $creator] : []),
                ...($options !== [] ? ['options' => $options] : []),
            ];

            try {
                $response = $this->invoke($payload, $requestId);
            } catch (ExchangeException $blocked) {
                if ($blocked->problemCode() === 'exchange_profile_blocked') {
                    return new ExchangeRuntimeExportResult(
                        blocked: true,
                        docxBytes: null,
                        docxSha256: null,
                        report: ['blocked' => true, 'blocking_reasons' => [$blocked->getMessage()]],
                        semantic: null,
                    );
                }
                throw $blocked;
            }

            $rawReport = $response['report'] ?? null;
            $rawSemantic = $response['semantic'] ?? null;
            if ((bool) ($response['blocked'] ?? false)) {
                return new ExchangeRuntimeExportResult(
                    blocked: true,
                    docxBytes: null,
                    docxSha256: null,
                    report: is_array($rawReport) ? self::stringKeyMap($rawReport) : ['blocked' => true],
                    semantic: is_array($rawSemantic) ? self::stringKeyMap($rawSemantic) : null,
                );
            }

            $returnedPath = is_string($response['docx_path'] ?? null) ? $response['docx_path'] : '';
            $expectedSha = is_string($response['docx_sha256'] ?? null) ? $response['docx_sha256'] : '';
            if ($returnedPath !== $outputPath || preg_match('/\A[0-9a-f]{64}\z/', $expectedSha) !== 1 || ! is_array($rawReport)) {
                throw ExchangeException::runtimeFailed('malformed_export_response');
            }

            clearstatcache(true, $outputPath);
            $size = @filesize($outputPath);
            if (! is_int($size) || $size <= 0) {
                throw ExchangeException::runtimeFailed('malformed_export_response');
            }
            if ($size > $this->options->maxExportBytes) {
                throw ExchangeException::zipLimitExceeded('export_size_limit');
            }

            $bytes = @file_get_contents($outputPath);
            if (! is_string($bytes) || ! hash_equals($expectedSha, hash('sha256', $bytes))) {
                throw ExchangeException::runtimeFailed('checksum_mismatch');
            }

            return new ExchangeRuntimeExportResult(
                blocked: false,
                docxBytes: $bytes,
                docxSha256: $expectedSha,
                report: self::stringKeyMap($rawReport),
                semantic: is_array($rawSemantic) ? self::stringKeyMap($rawSemantic) : null,
            );
        } finally {
            @unlink($outputPath);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function invoke(array $payload, string $requestId): array
    {
        if (! is_file($this->options->cliPath)) {
            throw ExchangeException::runtimeFailed('cli_missing', 'DOCX CLI binary not found at configured path.');
        }

        try {
            $stdin = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $e) {
            throw ExchangeException::invalidCommand('Failed to serialize exchange runtime request.', previous: $e);
        }

        if ($this->options->persistentWorker) {
            $stdout = $this->invokePersistent($stdin."\n");
        } else {
            // Symfony merges the parent environment unless inherited keys are explicitly disabled.
            $inherited = array_filter(array_keys(getenv() + $_ENV + $_SERVER), 'is_string');
            $env = $this->nodeEnvironment() + array_fill_keys($inherited, false);
            $process = new Process($this->command(), env: $env);
            $process->setInput($stdin."\n");
            $process->setTimeout((float) $this->options->runtimeTimeoutSeconds);
            $stdout = '';
            $stderr = '';
            $overflow = false;
            $process->disableOutput();
            $process->run(function (string $stream, string $chunk) use (&$stdout, &$stderr, &$overflow): void {
                if ($stream === Process::ERR) {
                    $stderr .= substr($chunk, 0, 2048 - strlen($stderr));
                } elseif ($overflow || strlen($stdout) + strlen($chunk) > $this->options->runtimeResponseBytes) {
                    $overflow = true;
                } else {
                    $stdout .= $chunk;
                }
            });
            if ($overflow) {
                throw ExchangeException::zipLimitExceeded('runtime_response_bytes');
            }
            $stdout = trim($stdout);
            if (! $process->isSuccessful() || $stdout === '') {
                $stderr = trim($stderr);
                throw ExchangeException::runtimeFailed(
                    'process_failed',
                    $stderr !== '' ? $stderr : 'DOCX runtime exited without a completed response (code '.$process->getExitCode().').',
                );
            }
        }

        try {
            $decoded = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw ExchangeException::runtimeFailed('invalid_json_output', 'DOCX runtime emitted invalid JSON.', $e);
        }

        if (! is_array($decoded)
            || ($decoded['version'] ?? null) !== 1
            || ($decoded['request_id'] ?? null) !== $requestId
            || ! is_bool($decoded['ok'] ?? null)) {
            throw ExchangeException::runtimeFailed('invalid_envelope');
        }

        if ($decoded['ok'] === false) {
            $error = is_array($decoded['error'] ?? null) ? $decoded['error'] : [];
            $code = is_string($error['code'] ?? null) ? $error['code'] : 'runtime_failed';
            $message = is_string($error['message'] ?? null) ? $error['message'] : 'DOCX conversion failed.';

            throw match ($code) {
                'zip_quota_exceeded', 'zip_bomb_ratio', 'limit_exceeded', 'media_quota_exceeded' => ExchangeException::zipLimitExceeded($code),
                'zip_invalid_archive',
                'zip_slip',
                'zip_symlink',
                'zip_special_file',
                'zip_duplicate_entry',
                'zip_overlapping_ranges',
                'xml_xxe_forbidden',
                'xml_malformed',
                'xml_depth_exceeded',
                'external_rel_forbidden',
                'media_invalid_format',
                'media_svg_unsafe' => ExchangeException::unsafeArchive($code, detailMessage: $message),
                'profile_blocked' => ExchangeException::profileBlocked($code),
                'invalid_request', 'invalid_profile' => ExchangeException::invalidCommand($message, $code),
                default => ExchangeException::runtimeFailed($code, $message),
            };
        }

        return self::stringKeyMap($decoded);
    }

    /** @return list<string> */
    private function command(): array
    {
        return [$this->options->nodeBinary, '--max-old-space-size='.$this->options->nodeHeapMb, $this->options->cliPath];
    }

    /** @return array<string, string> */
    private function nodeEnvironment(): array
    {
        $env = [
            'TMPDIR' => $this->options->tempDir,
            'NODE_OPTIONS' => '--max-old-space-size='.$this->options->nodeHeapMb,
        ];
        foreach (['PATH', 'LANG', 'LC_ALL'] as $key) {
            $value = getenv($key);
            if ($value !== false) {
                $env[$key] = $value;
            }
        }

        return $env;
    }

    private function invokePersistent(string $line): string
    {
        $deadline = hrtime(true) / 1e9 + $this->options->runtimeTimeoutSeconds;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $reused = is_resource($this->workerProcess);
            $pipes = $this->ensurePersistentWorker();
            $sent = 0;
            $stderr = '';
            $buffer = '';
            while (true) {
                $remaining = $deadline - hrtime(true) / 1e9;
                if ($remaining <= 0.0) {
                    $this->shutdown();
                    throw ExchangeException::runtimeFailed('process_timeout', 'Persistent DOCX worker timed out.');
                }

                $read = [$pipes[1]];
                if (! feof($pipes[2])) {
                    $read[] = $pipes[2];
                }
                $write = $sent < strlen($line) ? [$pipes[0]] : [];
                $except = null;
                $sec = (int) floor($remaining);
                $usec = (int) (($remaining - $sec) * 1_000_000);
                $ready = @stream_select($read, $write, $except, $sec, $usec);
                if ($ready === false) {
                    $this->shutdown();
                    throw ExchangeException::runtimeFailed('process_failed', 'stream_select failed on persistent DOCX worker.');
                }
                if ($ready === 0) {
                    $this->shutdown();
                    throw ExchangeException::runtimeFailed('process_timeout', 'Persistent DOCX worker timed out.');
                }

                if (in_array($pipes[2], $read, true)) {
                    $err = @fread($pipes[2], 65536);
                    if (is_string($err)) {
                        $stderr .= substr($err, 0, 2048 - strlen($stderr));
                    }
                }
                if ($write !== []) {
                    $written = @fwrite($pipes[0], substr($line, $sent, 65536));
                    if ($written === false) {
                        $this->shutdown();
                        if ($reused && $attempt === 0) {
                            break;
                        }
                        throw ExchangeException::runtimeFailed('process_failed', 'Failed to write to persistent DOCX worker.');
                    }
                    $sent += $written;
                }
                if (! in_array($pipes[1], $read, true)) {
                    continue;
                }
                $chunk = @fgets($pipes[1], 65537);
                if ($chunk === false) {
                    $this->shutdown();
                    if ($reused && $attempt === 0) {
                        break;
                    }
                    $detail = trim($stderr) !== '' ? trim($stderr) : 'Persistent DOCX worker exited unexpectedly.';
                    throw ExchangeException::runtimeFailed('process_failed', $detail);
                }

                if (strlen($buffer) + strlen($chunk) > $this->options->runtimeResponseBytes) {
                    $this->shutdown();
                    throw ExchangeException::zipLimitExceeded('runtime_response_bytes');
                }
                $buffer .= $chunk;
                if (str_ends_with($buffer, "\n")) {
                    $trimmed = trim($buffer);
                    if ($trimmed !== '') {
                        return $trimmed;
                    }
                    $buffer = '';
                }
            }
        }

        throw ExchangeException::runtimeFailed('process_failed', 'Persistent DOCX worker failed.');
    }

    /** @return array{0: resource, 1: resource, 2: resource} */
    private function ensurePersistentWorker(): array
    {
        if (is_resource($this->workerProcess) && $this->workerPipes !== null) {
            $status = proc_get_status($this->workerProcess);
            if ($status['running']) {
                return $this->workerPipes;
            }
            $this->shutdown();
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        $process = @proc_open(
            [...$this->command(), '--persistent'],
            $descriptors,
            $pipes,
            env_vars: $this->nodeEnvironment(),
        );
        if (! is_resource($process)
            || ! isset($pipes[0], $pipes[1], $pipes[2])
            || ! is_resource($pipes[0])
            || ! is_resource($pipes[1])
            || ! is_resource($pipes[2])) {
            if (is_resource($process)) {
                @proc_close($process);
            }
            throw ExchangeException::runtimeFailed('process_failed', 'Unable to start persistent DOCX worker.');
        }

        stream_set_blocking($pipes[0], false);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $this->workerProcess = $process;
        $this->workerPipes = [$pipes[0], $pipes[1], $pipes[2]];

        return $this->workerPipes;
    }

    /**
     * @param  array<array-key, mixed>  $raw
     * @return array<string, mixed>
     */
    private static function stringKeyMap(array $raw): array
    {
        $out = [];
        foreach ($raw as $k => $v) {
            $out[(string) $k] = $v;
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private static function listOfStringMaps(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $item) {
            if (is_array($item)) {
                $out[] = self::stringKeyMap($item);
            }
        }

        return $out;
    }
}

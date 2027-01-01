<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Configuration;

use Packman\Attributes\Api;
use Packman\Config\Contracts\OptionsFactory;
use Packman\Config\Laravel\ConfigurationValidator;

/**
 * Validated runtime configuration options for `vaulter-editor-pro-exchange`.
 */
#[Api(since: '1.0')]
final readonly class ExchangeOptions implements OptionsFactory
{
    /** @var int<1, max> */
    public int $leaseSeconds;

    public int $jobTimeoutSeconds;

    public string $tempDir;

    /** @var int<1, max> */
    public int $maxPreviewBytes;

    /**
     * @param  list<string>  $formats
     * @param  list<string>  $profiles
     * @param  int<1, max>  $maxImportBytes
     * @param  int<1, max>|null  $maxPreviewBytes
     * @param  int<1, max>  $maxExportBytes
     * @param  int<1, max>  $zipMaxEntries
     * @param  int<1, max>  $zipMaxEntryBytes
     * @param  int<1, max>  $zipMaxTotalBytes
     * @param  int<1, max>  $zipMaxRatio
     * @param  int<1, max>  $zipMaxRelsBytes
     * @param  int<1, max>  $leaseSeconds
     * @param  int<1, max>  $maxAttempts
     * @param  int<1, max>  $jobRetentionSeconds
     * @param  int<1, max>  $runtimeTimeoutSeconds
     * @param  int<1, max>  $runtimeResponseBytes
     * @param  int<1, max>  $nodeHeapMb
     */
    public function __construct(
        public array $formats = ['docx'],
        public string $defaultProfile = 'discussions',
        public array $profiles = ['standard', 'discussions', 'legacy-discussions', 'revisions', 'strict-ooxml'],
        public int $maxImportBytes = 50 * 1024 * 1024,
        public int $maxExportBytes = 50 * 1024 * 1024,
        public int $zipMaxEntries = 2_000,
        public int $zipMaxEntryBytes = 50 * 1024 * 1024,
        public int $zipMaxTotalBytes = 150 * 1024 * 1024,
        public int $zipMaxRatio = 100,
        public int $zipMaxRelsBytes = 256 * 1024,
        int $leaseSeconds = 60,
        public int $jobRetentionSeconds = 7 * 86_400,
        public bool $autoDispatch = true,
        public ?string $queueConnection = null,
        public string $queueName = 'default',
        public string $nodeBinary = 'node',
        public string $cliPath = '',
        public int $runtimeTimeoutSeconds = 30,
        public bool $persistentWorker = false,
        public bool $pilotSnapshotOnly = false,
        public int $runtimeResponseBytes = 50 * 1024 * 1024,
        public int $nodeHeapMb = 512,
        public int $maxAttempts = 5,
        ?string $tempDir = null,
        ?int $maxPreviewBytes = null,
    ) {
        $this->maxPreviewBytes = $maxPreviewBytes ?? $maxImportBytes;
        $this->tempDir = $tempDir ?? sys_get_temp_dir().'/vaulter-exchange-'.substr(hash('sha256', __DIR__.':'.(function_exists('posix_geteuid') ? (string) posix_geteuid() : '0')), 0, 16);
        $this->jobTimeoutSeconds = max($leaseSeconds, $runtimeTimeoutSeconds + 15);
        $this->leaseSeconds = $this->jobTimeoutSeconds + 10;
    }

    /** @param array<array-key, mixed> $config */
    public static function fromArray(array $config, string $path = 'vaulter-editor-pro-exchange'): self
    {
        $validator = new ConfigurationValidator;
        $validator->rejectUnknownKeys($config, [
            'formats',
            'default_profile',
            'profiles',
            'max_import_bytes',
            'max_preview_bytes',
            'max_export_bytes',
            'zip',
            'lease_seconds',
            'max_attempts',
            'job_retention_seconds',
            'auto_dispatch',
            'queue_connection',
            'queue_name',
            'temp_dir',
            'node_binary',
            'cli_path',
            'runtime_timeout_seconds',
            'runtime_response_bytes',
            'node_heap_mb',
            'persistent_worker',
            'pilot_snapshot_only',
        ], $path);

        $rawFormats = is_array($config['formats'] ?? null) ? $config['formats'] : ['docx'];
        $formats = [];
        foreach ($rawFormats as $item) {
            if (is_string($item) && trim($item) !== '') {
                $norm = strtolower(trim($item));
                if (! in_array($norm, $formats, true)) {
                    $formats[] = $norm;
                }
            }
        }

        $rawProfiles = is_array($config['profiles'] ?? null)
            ? $config['profiles']
            : ['standard', 'discussions', 'legacy-discussions', 'revisions', 'strict-ooxml'];
        $profiles = [];
        foreach ($rawProfiles as $item) {
            if (is_string($item) && trim($item) !== '') {
                $norm = trim($item);
                if (! in_array($norm, $profiles, true)) {
                    $profiles[] = $norm;
                }
            }
        }
        if ($profiles === []) {
            $profiles = ['discussions'];
        }

        $defaultProfile = is_string($config['default_profile'] ?? null) && $config['default_profile'] !== ''
            ? trim($config['default_profile'])
            : 'discussions';
        if (! in_array($defaultProfile, $profiles, true)) {
            $validator->add($path.'.default_profile', sprintf('must be one of the configured profiles (%s).', implode(', ', $profiles)));
        }

        $zipRaw = $config['zip'] ?? [];
        if (! is_array($zipRaw)) {
            $validator->add($path.'.zip', 'must be an array.');
            $zip = [];
        } else {
            $validator->rejectUnknownKeys($zipRaw, [
                'max_entries',
                'max_entry_bytes',
                'max_total_bytes',
                'max_ratio',
                'max_rels_bytes',
            ], $path.'.zip');
            $zip = $zipRaw;
        }

        $defaultCli = dirname(__DIR__, 3).'/docx/dist/cli.js';
        if (! is_file($defaultCli) && function_exists('base_path')) {
            $publishedCli = base_path('node_modules/@vaulter/editor-pro-docx/dist/cli.js');
            if (is_file($publishedCli)) {
                $defaultCli = $publishedCli;
            }
        }
        $cliPath = is_string($config['cli_path'] ?? null) && trim($config['cli_path']) !== ''
            ? trim($config['cli_path'])
            : $defaultCli;
        $nodeBinary = is_string($config['node_binary'] ?? null) && trim($config['node_binary']) !== ''
            ? trim($config['node_binary'])
            : 'node';
        $queueConn = is_string($config['queue_connection'] ?? null) && trim($config['queue_connection']) !== ''
            ? trim($config['queue_connection'])
            : null;
        $queueName = is_string($config['queue_name'] ?? null) && trim($config['queue_name']) !== ''
            ? trim($config['queue_name'])
            : 'default';

        $persistentWorker = self::boolFlag($config['persistent_worker'] ?? false);
        $pilotSnapshotOnly = self::boolFlag($config['pilot_snapshot_only'] ?? false);

        $tempDir = $config['temp_dir'] ?? null;
        if ($tempDir !== null && (! is_string($tempDir) || trim($tempDir) === '')) {
            $validator->add($path.'.temp_dir', 'must be a non-empty directory path.');
        }

        $validator->failIfAny();

        $maxImportBytes = self::positiveInt($config['max_import_bytes'] ?? null, 50 * 1024 * 1024);

        return new self(
            formats: $formats,
            defaultProfile: $defaultProfile,
            profiles: $profiles,
            maxImportBytes: $maxImportBytes,
            maxExportBytes: self::positiveInt($config['max_export_bytes'] ?? null, 50 * 1024 * 1024),
            zipMaxEntries: self::positiveInt($zip['max_entries'] ?? null, 2_000),
            zipMaxEntryBytes: self::positiveInt($zip['max_entry_bytes'] ?? null, 50 * 1024 * 1024),
            zipMaxTotalBytes: self::positiveInt($zip['max_total_bytes'] ?? null, 150 * 1024 * 1024),
            zipMaxRatio: self::positiveInt($zip['max_ratio'] ?? null, 100),
            zipMaxRelsBytes: self::positiveInt($zip['max_rels_bytes'] ?? null, 256 * 1024),
            leaseSeconds: self::positiveInt($config['lease_seconds'] ?? null, 60),
            jobRetentionSeconds: self::positiveInt($config['job_retention_seconds'] ?? null, 7 * 86_400),
            autoDispatch: (bool) ($config['auto_dispatch'] ?? true),
            queueConnection: $queueConn,
            queueName: $queueName,
            nodeBinary: $nodeBinary,
            cliPath: $cliPath,
            runtimeTimeoutSeconds: self::positiveInt($config['runtime_timeout_seconds'] ?? null, 30),
            persistentWorker: $persistentWorker,
            pilotSnapshotOnly: $pilotSnapshotOnly,
            runtimeResponseBytes: self::positiveInt($config['runtime_response_bytes'] ?? null, 50 * 1024 * 1024),
            nodeHeapMb: self::positiveInt($config['node_heap_mb'] ?? null, 512),
            // PostgreSQL stores unsignedSmallInteger as a signed smallint.
            maxAttempts: min(32767, self::positiveInt($config['max_attempts'] ?? null, 5)),
            tempDir: is_string($tempDir) ? $tempDir : null,
            maxPreviewBytes: self::positiveInt($config['max_preview_bytes'] ?? null, $maxImportBytes),
        );
    }

    private static function boolFlag(mixed $raw): bool
    {
        return is_bool($raw)
            ? $raw
            : (is_string($raw) && in_array(strtolower(trim($raw)), ['1', 'true', 'yes', 'on'], true))
            || (is_int($raw) && $raw === 1);
    }

    /** @return int<1, max> */
    private static function positiveInt(mixed $value, int $default): int
    {
        if (is_int($value) && $value >= 1) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value) && (int) $value >= 1) {
            return (int) $value;
        }

        return max(1, $default);
    }
}

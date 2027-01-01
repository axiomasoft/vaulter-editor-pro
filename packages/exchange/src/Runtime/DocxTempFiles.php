<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Runtime;

use DirectoryIterator;
use Packman\Attributes\Internal;
use UnexpectedValueException;
use Vaulter\EditorPro\Exchange\Configuration\ExchangeOptions;
use Vaulter\EditorPro\Exchange\Exceptions\ExchangeException;

#[Internal]
final readonly class DocxTempFiles
{
    public function __construct(private ExchangeOptions $options) {}

    /** @param 'in'|'out' $direction */
    public function create(string $direction): string
    {
        if (! $this->privateDirectory(create: true)) {
            throw ExchangeException::runtimeFailed('temp_file_failed', 'DOCX temp directory is unavailable or unsafe.');
        }

        // Exclusive creation cannot fall back to the system temp directory like tempnam().
        $path = $this->options->tempDir.'/vedx-'.$direction.'-'.bin2hex(random_bytes(16));
        $file = @fopen($path, 'xb');
        if ($file === false) {
            throw ExchangeException::runtimeFailed('temp_file_failed', 'Unable to allocate temporary DOCX file.');
        }
        fclose($file);
        if (! @chmod($path, 0o600)) {
            @unlink($path);
            throw ExchangeException::runtimeFailed('temp_file_failed', 'Unable to set permissions on temporary DOCX file.');
        }

        return $path;
    }

    public function sweep(): int
    {
        if (! $this->privateDirectory(create: false) || ! is_readable($this->options->tempDir)) {
            return 0;
        }

        $cutoff = time() - $this->options->leaseSeconds;
        $swept = 0;
        try {
            $entries = new DirectoryIterator($this->options->tempDir);
        } catch (UnexpectedValueException) {
            return 0;
        }

        foreach ($entries as $entry) {
            if (! str_starts_with($entry->getFilename(), 'vedx-in-') && ! str_starts_with($entry->getFilename(), 'vedx-out-')) {
                continue;
            }

            $path = $entry->getPathname();
            $stat = @lstat($path);
            if ($stat !== false && ($stat['mode'] & 0o170000) === 0o100000 && $stat['mtime'] < $cutoff && @unlink($path)) {
                $swept++;
            }
        }

        return $swept;
    }

    private function privateDirectory(bool $create): bool
    {
        $dir = rtrim($this->options->tempDir, '/');
        if (! str_starts_with($dir, '/')) {
            return false;
        }

        // Check each component before descending, including parents of a missing directory.
        clearstatcache(true);
        $path = '';
        foreach (explode('/', substr($dir, 1)) as $part) {
            if (in_array($part, ['..', '.', ''], true)) {
                return false;
            }
            $path .= '/'.$part;
            $stat = @lstat($path);
            if ($stat === false && $create) {
                @mkdir($path, 0o700);
                $stat = @lstat($path);
            }
            if ($stat === false || ($stat['mode'] & 0o170000) !== 0o040000) {
                return false;
            }
            if ($path === $dir) {
                return ($stat['mode'] & 0o077) === 0
                    && (! function_exists('posix_geteuid') || $stat['uid'] === posix_geteuid());
            }
        }

        return false;
    }
}

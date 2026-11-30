<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Operations;

use Packman\Attributes\Internal;
use Vaulter\EditorPro\Exchange\Exceptions\ExchangeException;
use Vaulter\Media\Contracts\Cas\BlobStore;
use Vaulter\Media\Data\Snapshots\BlobSnapshot;
use Vaulter\Media\ValueObjects\Cas\BlobScope;
use Vaulter\Support\CheckedStream;

/**
 * Writes raw byte payloads into CAS via checked temp-stream flushes (PHP 8.6 flush-safe).
 */
#[Internal]
final class ExchangeBlobWriter
{
    public static function commitBytes(BlobStore $blobs, BlobScope $scope, string $bytes, string $context): BlobSnapshot
    {
        $stream = fopen('php://temp', 'w+b');
        if (! is_resource($stream)) {
            throw ExchangeException::runtimeFailed('stream_open_failed');
        }

        try {
            $written = fwrite($stream, $bytes);
            if (! is_int($written) || $written !== strlen($bytes) || ! rewind($stream)) {
                throw ExchangeException::runtimeFailed('stream_write_failed');
            }

            $snapshot = $blobs->commit($stream, $scope);
            CheckedStream::closeWrite($stream, $context);
            $stream = null;

            return $snapshot;
        } finally {
            if (is_resource($stream)) {
                @fclose($stream);
            }
        }
    }
}

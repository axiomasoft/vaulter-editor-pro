<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Operations;

use JsonException;
use Packman\Attributes\Internal;
use Throwable;
use Vaulter\Database\VaulterDatabase;
use Vaulter\EditorPro\Exchange\Configuration\ExchangeOptions;
use Vaulter\EditorPro\Exchange\Exceptions\ExchangeException;
use Vaulter\Media\Contracts\Cas\BlobStore;

#[Internal]
final readonly class ImportPreviewReader
{
    public function __construct(
        private BlobStore $blobs,
        private ExchangeOptions $options,
        private VaulterDatabase $database,
    ) {}

    /** @return array<string, mixed> */
    public function read(string $blobId): array
    {
        $maxBytes = $this->options->maxPreviewBytes;
        try {
            $stream = $this->database->transaction(fn () => $this->blobs->read($blobId));
            if (! is_resource($stream)) {
                throw ExchangeException::sourceUnavailable('preview_blob_missing');
            }
            try {
                $raw = stream_get_contents($stream, $maxBytes + 1);
            } finally {
                fclose($stream);
            }
        } catch (ExchangeException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw ExchangeException::sourceUnavailable('preview_blob_unreadable', $error);
        }

        try {
            if (! is_string($raw) || strlen($raw) > $maxBytes) {
                throw ExchangeException::sourceUnavailable('preview_blob_unreadable');
            }
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($decoded)) {
                throw ExchangeException::sourceUnavailable('preview_blob_invalid');
            }

            $preview = [];
            foreach ($decoded as $key => $value) {
                $preview[(string) $key] = $value;
            }

            return $preview;
        } catch (JsonException $e) {
            throw ExchangeException::sourceUnavailable('preview_blob_invalid_json', $e);
        }
    }
}

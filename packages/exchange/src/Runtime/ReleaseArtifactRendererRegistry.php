<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Runtime;

use InvalidArgumentException;
use Packman\Attributes\Api;
use Vaulter\EditorPro\Contracts\ReleaseArtifactRenderer;

/**
 * Registry of {@see ReleaseArtifactRenderer} implementations keyed by `(documentType, format)`.
 */
#[Api(since: '1.0')]
final class ReleaseArtifactRendererRegistry
{
    public const string TAG = 'vaulter.exchange.release_artifact_renderers';

    private const string DOCX_MIME = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    /** @var array<string, string> */
    private const array BUILTIN_MIME_TYPES = [
        'docx' => self::DOCX_MIME,
        'pdf' => 'application/pdf',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'svg' => 'image/svg+xml',
        'vsdx' => 'application/vnd.ms-visio.drawing',
        'vboard' => 'application/vnd.vaulter.board+json',
        'html' => 'text/html; charset=utf-8',
        'md' => 'text/markdown; charset=utf-8',
    ];

    /** @var array<string, array<string, ReleaseArtifactRenderer>> */
    private array $renderers = [];

    /** @param iterable<ReleaseArtifactRenderer> $renderers */
    public function __construct(iterable $renderers = [])
    {
        foreach ($renderers as $renderer) {
            $this->register($renderer);
        }
    }

    public function register(ReleaseArtifactRenderer $renderer): void
    {
        $documentType = trim($renderer->documentType());
        $format = strtolower(trim($renderer->format()));
        if ($documentType === '') {
            throw new InvalidArgumentException('[Vaulter Exchange] ReleaseArtifactRenderer documentType must be non-empty.');
        }
        if (preg_match('/^[a-z0-9][a-z0-9._-]{0,31}$/D', $format) !== 1) {
            throw new InvalidArgumentException(sprintf(
                '[Vaulter Exchange] ReleaseArtifactRenderer format "%s" must be 1..32 lowercase ASCII identifier bytes.',
                $renderer->format(),
            ));
        }

        $this->renderers[$documentType][$format] = $renderer;
    }

    public function resolve(string $documentType, string $format): ?ReleaseArtifactRenderer
    {
        $normFormat = strtolower(trim($format));

        return $this->renderers[trim($documentType)][$normFormat] ?? null;
    }

    public function has(string $documentType, string $format): bool
    {
        return $this->resolve($documentType, $format) !== null;
    }

    public function hasFormat(string $format): bool
    {
        $normFormat = strtolower(trim($format));
        foreach ($this->renderers as $byFormat) {
            if (isset($byFormat[$normFormat])) {
                return true;
            }
        }

        return false;
    }

    /**
     * List all registered release formats, optionally scoped to a single `$documentType`.
     *
     * @return list<string>
     */
    public function formats(?string $documentType = null): array
    {
        if ($documentType !== null) {
            return array_keys($this->renderers[trim($documentType)] ?? []);
        }

        $formats = [];
        foreach ($this->renderers as $byFormat) {
            foreach (array_keys($byFormat) as $format) {
                if (! in_array($format, $formats, true)) {
                    $formats[] = $format;
                }
            }
        }

        return $formats;
    }

    public function mimeTypeForFormat(string $format, ?string $documentType = null): string
    {
        $normFormat = strtolower(trim($format));
        if ($documentType !== null) {
            $exact = $this->resolve($documentType, $normFormat);
            if ($exact !== null && trim($exact->mimeType()) !== '') {
                return trim($exact->mimeType());
            }
        }
        foreach ($this->renderers as $byFormat) {
            if (isset($byFormat[$normFormat]) && trim($byFormat[$normFormat]->mimeType()) !== '') {
                return trim($byFormat[$normFormat]->mimeType());
            }
        }

        return self::BUILTIN_MIME_TYPES[$normFormat] ?? 'application/octet-stream';
    }

    public function extensionForFormat(string $format, ?string $documentType = null): string
    {
        $normFormat = strtolower(trim($format));
        if ($documentType !== null) {
            $exact = $this->resolve($documentType, $normFormat);
            if ($exact !== null && trim($exact->extension()) !== '') {
                return ltrim(trim($exact->extension()), '.');
            }
        }
        foreach ($this->renderers as $byFormat) {
            if (isset($byFormat[$normFormat]) && trim($byFormat[$normFormat]->extension()) !== '') {
                return ltrim(trim($byFormat[$normFormat]->extension()), '.');
            }
        }

        return $normFormat;
    }

    /** @return list<ReleaseArtifactRenderer> */
    public function all(): array
    {
        $list = [];
        foreach ($this->renderers as $byFormat) {
            foreach ($byFormat as $renderer) {
                $list[] = $renderer;
            }
        }

        return $list;
    }
}

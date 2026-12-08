<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Testing\Access\AccessTestHelpers;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Contracts\ContentProtectionPolicy;
use Vaulter\EditorPro\Exchange\Operations\ExchangeBlobWriter;
use Vaulter\EditorPro\Exchange\Operations\ExchangeOperations;
use Vaulter\EditorPro\Exchange\Tests\TestCase;
use Vaulter\Exceptions\Io\StreamFlushException;
use Vaulter\Media\Contracts\Cas\BlobStore;
use Vaulter\Media\ValueObjects\Cas\BlobScope;
use Vaulter\Support\CheckedStream;

uses(TestCase::class, DatabaseMigrations::class);

final class EditorProFailingStreamWrapper
{
    /** @var resource|null */
    public $context;

    public static bool $failFlush = true;

    public static bool $failWrite = false;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_write(string $data): int
    {
        return self::$failWrite ? 0 : strlen($data);
    }

    public function stream_flush(): bool
    {
        return ! self::$failFlush;
    }

    public function stream_close(): bool
    {
        return ! self::$failFlush;
    }

    /** @return array<int|string, int> */
    public function url_stat(string $path, int $flags): array
    {
        return [];
    }
}

it('throws StreamFlushException on checked stream flush/close failure and atomic write failure', function (): void {
    $scheme = 'edprofail';
    if (! in_array($scheme, stream_get_wrappers(), true)) {
        stream_wrapper_register($scheme, EditorProFailingStreamWrapper::class);
    }

    try {
        EditorProFailingStreamWrapper::$failFlush = true;
        EditorProFailingStreamWrapper::$failWrite = false;
        $stream = fopen($scheme.'://out.docx', 'wb');
        expect(is_resource($stream))->toBeTrue();

        expect(fn () => CheckedStream::closeWrite($stream, 'editor_pro.test_flush'))
            ->toThrow(StreamFlushException::class);

        EditorProFailingStreamWrapper::$failWrite = true;
        set_error_handler(static fn (): bool => true);
        try {
            expect(fn () => CheckedStream::writeFile($scheme.'://fail.docx', 'payload'))
                ->toThrow(StreamFlushException::class);
        } finally {
            restore_error_handler();
        }
        EditorProFailingStreamWrapper::$failWrite = false;

        // Verify ExchangeBlobWriter commits valid bytes cleanly and returns BlobSnapshot.
        $owner = AccessTestHelpers::user(1);
        $storage = AccessTestHelpers::storage();
        AccessTestHelpers::grant($storage->rootNode, RoleRegistry::OWNER, subjectId: 1);
        $drive = app(Vaulter::class)->drive($storage)->actingAs($owner);
        $docNode = app(DocumentsManager::class)->in($drive)->create('blob-writer', 'vaulter/rich-text', [
            'type' => 'doc',
            'content' => [['type' => 'paragraph', 'attrs' => ['blockId' => 'blk_1'], 'content' => [['type' => 'text', 'text' => 'hello']]]],
        ]);

        $snapshot = ExchangeBlobWriter::commitBytes(
            app(BlobStore::class),
            BlobScope::forUpload('tenant', $drive->snapshot()->tenantId, $drive->snapshot()->id),
            'checked-bytes-'.$docNode->id,
            'editor_pro.test_commit',
        );
        expect($snapshot->sizeBytes)->toBeGreaterThan(0);

        // Ensure ContentProtectionPolicy remains permissive unless explicitly overridden.
        $ctxProp = new ReflectionProperty(ExchangeOperations::class, 'context');
        $ctxProp->setAccessible(true);
        /** @var DriveContext $ctx */
        $ctx = $ctxProp->getValue($drive->extension(ExchangeOperations::class));
        expect(app(ContentProtectionPolicy::class)->allowsWrite($ctx, $docNode->id, 'test'))->toBeTrue();
    } finally {
        EditorProFailingStreamWrapper::$failWrite = false;
        if (in_array($scheme, stream_get_wrappers(), true)) {
            stream_wrapper_unregister($scheme);
        }
    }
});

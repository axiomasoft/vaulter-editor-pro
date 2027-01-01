<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Exchange\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Packman\Attributes\Internal;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\Drive\Http\Support\NodeRequestContext;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Exchange\Data\DocumentReleaseData;
use Vaulter\EditorPro\Exchange\ExchangeManager;
use Vaulter\EditorPro\Exchange\Http\Requests\CreateReleaseRequest;
use Vaulter\EditorPro\Exchange\Http\Requests\RevokeReleaseRequest;
use Vaulter\EditorPro\Exchange\Http\Resources\DocumentReleaseResource;
use Vaulter\EditorPro\Exchange\Http\Support\ExchangeDriveHandle;
use Vaulter\Http\Resources\PageResponse;

/** HTTP endpoints for verifiable immutable document releases. */
#[Internal]
final readonly class DocumentReleaseController
{
    public function __construct(
        private NodeRequestContext $contexts,
        private Vaulter $vaulter,
        private ExchangeManager $exchange,
    ) {}

    public function index(Request $request, string $node): JsonResponse
    {
        $drive = ExchangeDriveHandle::fromContext($this->vaulter, $this->contexts->resolve($request, $node));
        $releases = $this->exchange->releases($drive);
        $includeRevoked = $request->boolean('include_revoked', true);
        $includeExpired = $request->boolean('include_expired', true);
        $map = static fn (DocumentReleaseData $item): array => (new DocumentReleaseResource($item))->toArray($request);
        if ($request->query->has('per_page') || $request->query->has('cursor')) {
            $options = new ListOptions(perPage: PageResponse::perPage($request), cursor: PageResponse::cursor($request));

            return PageResponse::make($releases->page($node, $options, $includeRevoked, $includeExpired), $map, $options->perPage);
        }

        return response()->json(['data' => array_map($map, $releases->list($node, $includeRevoked, $includeExpired))]);
    }

    public function store(CreateReleaseRequest $request, string $node): JsonResponse
    {
        $drive = ExchangeDriveHandle::fromContext($this->vaulter, $this->contexts->resolve($request, $node), withIdempotency: true);
        $revisionId = $request->revisionId();
        $release = $this->exchange->releases($drive)->create($node, $revisionId, $request->toData());

        return (new DocumentReleaseResource($release))->response()->setStatusCode(201);
    }

    public function show(Request $request, string $node, string $release): JsonResponse
    {
        $drive = ExchangeDriveHandle::fromContext($this->vaulter, $this->contexts->resolve($request, $node));
        $found = $this->exchange->releases($drive)->find($node, $release);

        return (new DocumentReleaseResource($found))->response();
    }

    public function file(Request $request, string $node, string $release): StreamedResponse
    {
        $drive = ExchangeDriveHandle::fromContext($this->vaulter, $this->contexts->resolve($request, $node));
        $download = $this->exchange->releases($drive)->download($node, $release);

        $headers = [
            'Content-Type' => $download->mimeType,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private',
        ];
        if ($download->sha256 !== null) {
            $headers['ETag'] = '"'.$download->sha256.'"';
        }

        return response()->streamDownload(function () use ($download): void {
            try {
                fpassthru($download->stream);
            } finally {
                if (is_resource($download->stream)) {
                    fclose($download->stream);
                }
            }
        }, $download->filename, $headers);
    }

    public function revoke(RevokeReleaseRequest $request, string $node, string $release): JsonResponse
    {
        $drive = ExchangeDriveHandle::fromContext($this->vaulter, $this->contexts->resolve($request, $node), withIdempotency: true);
        $revoked = $this->exchange->releases($drive)->revoke($node, $release, $request->reason());

        return (new DocumentReleaseResource($revoked))->response();
    }
}

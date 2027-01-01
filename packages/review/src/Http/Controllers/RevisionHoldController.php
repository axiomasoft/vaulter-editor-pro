<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Packman\Attributes\Internal;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\Drive\Http\Support\NodeRequestContext;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Review\Data\RevisionHoldData;
use Vaulter\EditorPro\Review\Http\Requests\AcquireHoldRequest;
use Vaulter\EditorPro\Review\Http\Resources\RevisionHoldResource;
use Vaulter\EditorPro\Review\ReviewManager;
use Vaulter\EditorPro\Review\Support\ReviewDriveHandle;
use Vaulter\Http\Resources\PageResponse;

/** Endpoints for multi-reason revision retention holds. */
#[Internal]
final readonly class RevisionHoldController
{
    public function __construct(
        private NodeRequestContext $contexts,
        private Vaulter $vaulter,
        private ReviewManager $review,
    ) {}

    public function index(Request $request, string $node): JsonResponse
    {
        $drive = ReviewDriveHandle::fromContext($this->vaulter, $this->contexts->resolve($request, $node));
        $holds = $this->review->holds($drive);
        $includeReleased = $request->boolean('include_released');
        $includeExpired = $request->boolean('include_expired');
        $map = static fn (RevisionHoldData $item): array => (new RevisionHoldResource($item))->toArray($request);
        if ($request->query->has('per_page') || $request->query->has('cursor')) {
            $options = new ListOptions(perPage: PageResponse::perPage($request), cursor: PageResponse::cursor($request));

            return PageResponse::make($holds->page($node, $options, $includeReleased, $includeExpired), $map, $options->perPage);
        }

        return response()->json(['data' => array_map($map, $holds->list($node, $includeReleased, $includeExpired))]);
    }

    public function store(AcquireHoldRequest $request, string $node, string $revision): JsonResponse
    {
        $drive = ReviewDriveHandle::fromContext($this->vaulter, $this->contexts->resolve($request, $node), withIdempotency: true);
        $hold = $this->review->holds($drive)->acquire($node, $revision, $request->toData());

        return (new RevisionHoldResource($hold))->response()->setStatusCode(201);
    }

    public function destroy(Request $request, string $node, string $hold): JsonResponse
    {
        $drive = ReviewDriveHandle::fromContext($this->vaulter, $this->contexts->resolve($request, $node), withIdempotency: true);
        $this->review->holds($drive)->release($node, $hold, $request->boolean('release_retention'));

        return response()->json(null, 204);
    }
}

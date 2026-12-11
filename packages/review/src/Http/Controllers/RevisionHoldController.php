<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Packman\Attributes\Internal;
use Vaulter\Drive\Http\Support\NodeRequestContext;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Review\Data\RevisionHoldData;
use Vaulter\EditorPro\Review\Http\Requests\AcquireHoldRequest;
use Vaulter\EditorPro\Review\Http\Resources\RevisionHoldResource;
use Vaulter\EditorPro\Review\ReviewManager;
use Vaulter\EditorPro\Review\Support\ReviewDriveHandle;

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
        $holds = $this->review->holds($drive)->list(
            $node,
            includeReleased: $request->boolean('include_released'),
            includeExpired: $request->boolean('include_expired'),
        );

        return response()->json([
            'data' => array_map(
                static fn (RevisionHoldData $hold): array => (new RevisionHoldResource($hold))->toArray($request),
                $holds,
            ),
        ]);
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

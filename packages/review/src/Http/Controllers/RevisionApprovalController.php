<?php

declare(strict_types=1);

namespace Vaulter\EditorPro\Review\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Packman\Attributes\Internal;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\Drive\Http\Support\NodeRequestContext;
use Vaulter\Drive\Vaulter;
use Vaulter\EditorPro\Review\Data\RevisionApprovalData;
use Vaulter\EditorPro\Review\Http\Requests\BindApprovalRequest;
use Vaulter\EditorPro\Review\Http\Requests\RecordApprovalOutcomeRequest;
use Vaulter\EditorPro\Review\Http\Resources\RevisionApprovalResource;
use Vaulter\EditorPro\Review\ReviewManager;
use Vaulter\EditorPro\Review\Support\ReviewDriveHandle;
use Vaulter\Http\Resources\PageResponse;

/** Endpoints for external revision approval bindings and monotonic outcome delivery. */
#[Internal]
final readonly class RevisionApprovalController
{
    public function __construct(
        private NodeRequestContext $contexts,
        private Vaulter $vaulter,
        private ReviewManager $review,
    ) {}

    public function index(Request $request, string $node): JsonResponse
    {
        $drive = ReviewDriveHandle::fromContext($this->vaulter, $this->contexts->resolve($request, $node));
        $approvals = $this->review->approvals($drive);
        $map = static fn (RevisionApprovalData $item): array => (new RevisionApprovalResource($item))->toArray($request);
        if ($request->query->has('per_page') || $request->query->has('cursor')) {
            $options = new ListOptions(perPage: PageResponse::perPage($request), cursor: PageResponse::cursor($request));

            return PageResponse::make($approvals->page($node, $options), $map, $options->perPage);
        }

        return response()->json(['data' => array_map($map, $approvals->list($node))]);
    }

    public function store(BindApprovalRequest $request, string $node, string $revision): JsonResponse
    {
        $drive = ReviewDriveHandle::fromContext($this->vaulter, $this->contexts->resolve($request, $node), withIdempotency: true);
        $approval = $this->review->approvals($drive)->bind($node, $revision, $request->toData());

        return (new RevisionApprovalResource($approval))->response()->setStatusCode(201);
    }

    public function outcome(RecordApprovalOutcomeRequest $request, string $node, string $approval): JsonResponse
    {
        $drive = ReviewDriveHandle::fromContext($this->vaulter, $this->contexts->resolve($request, $node), withIdempotency: true);
        $updated = $this->review->approvals($drive)->recordOutcome($node, $approval, $request->toData());

        return (new RevisionApprovalResource($updated))->response();
    }
}

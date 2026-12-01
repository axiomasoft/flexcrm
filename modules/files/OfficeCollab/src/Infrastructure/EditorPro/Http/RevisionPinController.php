<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Http;

use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use FlexCrm\Modules\OfficeCollab\Domain\Review\ReviewPins;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

final readonly class RevisionPinController
{
    public function __construct(private ReviewPins $pins) {}

    public function index(ReviewPageRequest $request, string $id): AnonymousResourceCollection
    {
        [$scope, $actor] = RequireFilesScope::resolve($request);
        $page = $this->pins->page($scope, $actor, $id, $request->options());

        return RevisionPinResource::collection($page->items)->additional(['next_cursor' => $page->nextCursor]);
    }

    public function store(Request $request, string $id, string $revision): JsonResponse
    {
        [$scope, $actor] = RequireFilesScope::resolve($request);

        return RevisionPinResource::make($this->pins->pin($scope, $actor, $id, $revision))->response()->setStatusCode(201);
    }

    public function destroy(Request $request, string $id, string $revision): Response
    {
        [$scope, $actor] = RequireFilesScope::resolve($request);
        $this->pins->unpin($scope, $actor, $id, $revision);

        return response()->noContent();
    }
}

<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Http;

use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use FlexCrm\Modules\OfficeCollab\Application\Review\Actions\CreateAnchoredCommentAction;
use FlexCrm\Modules\OfficeCollab\Domain\Review\ReviewComments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final readonly class AnchoredCommentController
{
    public function __construct(private CreateAnchoredCommentAction $create, private ReviewComments $comments) {}

    public function index(ReviewPageRequest $request, string $id): AnonymousResourceCollection
    {
        [$scope, $actor] = RequireFilesScope::resolve($request);
        $page = $this->comments->page($scope, $actor, $id, $request->options());

        return AnchoredCommentResource::collection($page->items)->additional(['next_cursor' => $page->nextCursor]);
    }

    public function store(AnchoredCommentRequest $request, string $id): JsonResponse
    {
        [$scope, $actor] = RequireFilesScope::resolve($request);
        $comment = $this->create->execute($scope, $actor, $id, $request->validated('idempotency_key'),
            $request->validated('body'), $request->anchor());

        return AnchoredCommentResource::make($comment)->response()->setStatusCode(201)->withHeaders(['ETag' => $comment->etag]);
    }

    public function setArchived(CommentStateRequest $request, string $id, string $comment): AnchoredCommentResource
    {
        [$scope, $actor] = RequireFilesScope::resolve($request);

        return AnchoredCommentResource::make($this->comments->setArchived($scope, $actor, $id, $comment,
            (int) $request->validated('version'), (bool) $request->validated('value')));
    }

    public function setResolved(CommentStateRequest $request, string $id, string $comment): AnchoredCommentResource
    {
        [$scope, $actor] = RequireFilesScope::resolve($request);

        return AnchoredCommentResource::make($this->comments->setResolved($scope, $actor, $id, $comment,
            (int) $request->validated('version'), (bool) $request->validated('value')));
    }
}

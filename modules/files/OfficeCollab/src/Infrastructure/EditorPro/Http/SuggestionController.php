<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Http;

use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use FlexCrm\Modules\OfficeCollab\Application\Review\Actions\ProposeSuggestionAction;
use FlexCrm\Modules\OfficeCollab\Domain\Review\ReviewSuggestions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final readonly class SuggestionController
{
    public function __construct(private ProposeSuggestionAction $propose, private ReviewSuggestions $suggestions) {}

    public function index(ReviewPageRequest $request, string $id): AnonymousResourceCollection
    {
        [$scope, $actor] = RequireFilesScope::resolve($request);
        $page = $this->suggestions->page($scope, $actor, $id, $request->options());

        return SuggestionResource::collection($page->items)->additional(['next_cursor' => $page->nextCursor]);
    }

    public function store(ProposeSuggestionRequest $request, string $id): JsonResponse
    {
        [$scope, $actor] = RequireFilesScope::resolve($request);
        try {
            $proposal = $this->propose->execute($scope, $actor, $id, $request->validated());
        } catch (InvalidArgumentException $failure) {
            throw new UnprocessableEntityHttpException($failure->getMessage());
        }

        return SuggestionResource::make($proposal)->response()->setStatusCode(201)->withHeaders(['ETag' => $proposal->etag()]);
    }

    public function decide(DecideSuggestionRequest $request, string $id, string $suggestion): JsonResponse
    {
        [$scope, $actor] = RequireFilesScope::resolve($request);
        $decision = $this->suggestions->decide($scope, $actor, $id, $suggestion, (int) $request->validated('generation'),
            (int) $request->validated('version'), $request->validated('command_id'), $request->routeIs('files.editor-pro.suggestions.accept'));

        return SuggestionResource::make($decision)->response()->setStatusCode($decision->isPendingJournal() ? 202 : 200)
            ->withHeaders(['ETag' => $decision->etag()]);
    }
}

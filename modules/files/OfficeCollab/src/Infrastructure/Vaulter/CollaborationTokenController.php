<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter;

use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use FlexCrm\Modules\OfficeCollab\Application\Token\Actions\IssueCollaborationTokenAction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final readonly class CollaborationTokenController
{
    public function __construct(private IssueCollaborationTokenAction $issue) {}

    public function __invoke(Request $request, string $id): JsonResponse
    {
        [$scope, $actor] = RequireFilesScope::resolve($request);

        return new JsonResponse($this->issue->execute($scope, $actor, $id)->toArray(), 201, ['Cache-Control' => 'no-store']);
    }
}

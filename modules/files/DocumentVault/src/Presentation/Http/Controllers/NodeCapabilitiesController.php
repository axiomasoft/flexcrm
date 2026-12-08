<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Http\Controllers;

use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Vaulter\Drive\Access\AccessResolver;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Repositories\NodeReadRepository;

final readonly class NodeCapabilitiesController
{
    public function __construct(private NodeReadRepository $nodes, private AccessResolver $access) {}

    public function __invoke(Request $request, string $node): JsonResponse
    {
        [$scope, $actor] = RequireFilesScope::resolve($request);
        $target = $this->nodes->find($node);
        if ($target === null || $target->tenant_id !== $scope->scopeId || $target->trashed_at !== null
            || !$this->access->can($actor, Ability::Manage, $target)) {
            throw new NotFoundHttpException();
        }

        return (new JsonResource(['abilities' => $this->access->abilitiesFor($actor, $target)]))->response($request);
    }
}

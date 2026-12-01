<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Http\Controllers;

use FlexCrm\Modules\DocumentVault\Application\LegalHold\Actions\PlaceLegalHoldAction;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;

final readonly class LegalHoldController
{
    public function __construct(private PlaceLegalHoldAction $place) {}

    public function store(PlaceLegalHoldRequest $request): JsonResponse
    {
        [$scope, $actor] = RequireFilesScope::resolve($request);
        if (!$actor->can('office_files.compliance.legal_hold')) {
            throw new AuthorizationException();
        }
        $id = $this->place->execute($scope, $actor, $request->placement());

        return (new JsonResource(['legal_hold_id' => $id]))->response($request)
            ->setStatusCode(201)->withHeaders(['Cache-Control' => 'private, no-store']);
    }
}

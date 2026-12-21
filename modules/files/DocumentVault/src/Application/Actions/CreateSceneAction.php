<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Actions;

use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Application\Dtos\CreateSceneInput;
use FlexCrm\Modules\DocumentVault\Application\Dtos\DocumentVaultPayloadOutput;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Repositories\CreateSceneRepository;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

#[Operation(
    id: 'files.scenes.create',
    mutation: true,
    transactional: false,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Create a freeform canvas document (flexcrm/canvas) with an optional template.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/docs/scenes', successStatus: 201)]
#[RequiresPermission('files.objects.write')]
#[RequiresEntitlement(featureKey: 'files.vault.enabled')]
final readonly class CreateSceneAction
{
    public function __construct(
        private CreateSceneRepository $scenes,
        private Request $request,
    ) {}

    #[\NoDiscard]
    public function execute(CreateSceneInput $input, OperationContext $context): DocumentVaultPayloadOutput
    {
        [$scope, $actor] = RequireFilesScope::resolve($this->request);
        if (!$actor instanceof FilesDrivePrincipal || $actor->scope !== $scope || !$actor->can(FilesDrivePrincipal::WRITE)) {
            throw new AccessDeniedHttpException();
        }

        return new DocumentVaultPayloadOutput($this->scenes->create($actor, $input, $this->request));
    }
}

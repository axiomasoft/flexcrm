<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Actions;

use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Application\Dtos\DocumentVaultPayloadOutput;
use FlexCrm\Modules\DocumentVault\Application\Dtos\ConfirmDriveMoveInput;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Repositories\DriveMoveConfirmationRepository;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

#[Operation(id: 'files.nodes.move_preview', transactional: false, summary: 'Preview a drive move and its effective audience')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/files/nodes/{node}/move-preview')]
#[RequiresPermission('files.objects.write')]
#[RequiresEntitlement(featureKey: 'files.vault.enabled')]
final readonly class PreviewDriveMoveAction
{
    public function __construct(private DriveMoveConfirmationRepository $moves, private Request $request) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] ConfirmDriveMoveInput $input, OperationContext $context): DocumentVaultPayloadOutput
    {
        [$scope, $actor] = RequireFilesScope::resolve($this->request);
        if (!$actor instanceof FilesDrivePrincipal || $actor->scope !== $scope || !$actor->can(FilesDrivePrincipal::WRITE)) {
            throw new AccessDeniedHttpException();
        }
        $input->validateRequest($this->request, false);

        return new DocumentVaultPayloadOutput($this->moves->preview($actor, $input, $this->request));
    }
}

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
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

#[Operation(id: 'files.nodes.move_confirmed', mutation: true, idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    transactional: false, summary: 'Confirm a reviewed drive move')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/files/nodes/{node}/move-confirmed')]
#[RequiresPermission('files.objects.write')]
#[RequiresEntitlement(featureKey: 'files.vault.enabled')]
final readonly class ConfirmDriveMoveAction
{
    public function __construct(private DriveMoveConfirmationRepository $moves, private Request $request) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] ConfirmDriveMoveInput $input, OperationContext $context): DocumentVaultPayloadOutput
    {
        [$scope, $actor] = RequireFilesScope::resolve($this->request);
        if (!$actor instanceof FilesDrivePrincipal || $actor->scope !== $scope || !$actor->can(FilesDrivePrincipal::WRITE)) {
            throw new AccessDeniedHttpException();
        }
        $input->validateRequest($this->request, true);
        $key = $context->idempotencyKey;
        if ($key === null || !preg_match('/\A[A-Za-z0-9._:-]{1,200}\z/', $key)
            || $this->request->headers->all('Idempotency-Key') !== [$key]) {
            throw new UnprocessableEntityHttpException();
        }

        return new DocumentVaultPayloadOutput(['data' => $this->moves->confirm($actor, $input, $this->request, $key)]);
    }
}

<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Queries;

use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Application\Dtos\DocumentVaultPayloadOutput;
use FlexCrm\Modules\DocumentVault\Application\Dtos\ReadDrivePageInput;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Repositories\CreateSceneRepository;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

#[Operation(
    id: 'files.scenes.read',
    transactional: false,
    summary: 'Read a freeform canvas scene revision with node ACL enforcement.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/docs/scenes/{id}')]
#[RequiresPermission('files.objects.read')]
#[RequiresEntitlement(featureKey: 'files.vault.enabled')]
final readonly class ReadSceneQuery
{
    public const string INPUT = ReadSceneInput::class;

    public function __construct(
        private CreateSceneRepository $scenes,
        private Request $request,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] ReadSceneInput $input, OperationContext $context): DocumentVaultPayloadOutput
    {
        [$scope, $actor] = RequireFilesScope::resolve($this->request);
        if (!$actor instanceof FilesDrivePrincipal || $actor->scope !== $scope || !$actor->can(FilesDrivePrincipal::READ)) {
            throw new AccessDeniedHttpException();
        }
        if ($this->request->route('id') !== $input->id || $this->request->getContent() !== ''
            || array_diff(array_keys($this->request->query()), ['revisionId'])) {
            throw new UnprocessableEntityHttpException();
        }

        return new DocumentVaultPayloadOutput($this->scenes->read($actor, $input->id, $input->revisionId, $this->request));
    }
}

final readonly class ReadSceneInput
{
    public function __construct(
        #[FromRoute] public string $id,
        public ?string $revisionId = null,
    ) {
        if (!ReadDrivePageInput::uuid($id) || ($revisionId !== null && !ReadDrivePageInput::uuid($revisionId))) {
            throw new UnprocessableEntityHttpException('Invalid scene or revision UUID.');
        }
    }
}

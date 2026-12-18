<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Actions;

use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Application\Dtos\DocumentVaultPayloadOutput;
use FlexCrm\Modules\DocumentVault\Application\Dtos\ReadNodeInspectorInput;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Repositories\ReadNodeInspectorRepository;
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

#[Operation(id: 'files.nodes.inspector', transactional: false, summary: 'Read authorized node properties, access reasons and activity')]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/files/nodes/{node}/inspector')]
#[RequiresPermission('files.objects.read')]
#[RequiresEntitlement(featureKey: 'files.vault.enabled')]
final readonly class ReadNodeInspectorAction
{
    public function __construct(private ReadNodeInspectorRepository $inspector, private Request $request) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] ReadNodeInspectorInput $input, OperationContext $context): DocumentVaultPayloadOutput
    {
        [$scope, $actor] = RequireFilesScope::resolve($this->request);
        if (!$actor instanceof FilesDrivePrincipal || $actor->scope !== $scope || !$actor->can(FilesDrivePrincipal::READ)) {
            throw new AccessDeniedHttpException();
        }
        if ($this->request->route('node') !== $input->node || $this->request->getContent() !== ''
            || array_diff(array_keys($this->request->query()), ['sections', 'cursor'])) {
            throw new UnprocessableEntityHttpException();
        }

        return new DocumentVaultPayloadOutput($this->inspector->read($actor, $input, $this->request));
    }
}

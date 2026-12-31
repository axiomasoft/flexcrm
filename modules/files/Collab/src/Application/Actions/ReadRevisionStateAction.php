<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Actions;

use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\Collab\Application\Dtos\CollabPayloadOutput;
use FlexCrm\Modules\Collab\Application\Dtos\ReadRevisionStateInput;
use FlexCrm\Modules\Collab\Infrastructure\Repositories\ReadRevisionStateRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\FromQuery;
use Flex\Sdk\Attributes\FromRoute;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

#[Operation(id: 'files.docs.revision_state', transactional: false, summary: 'Read the live head or a specific pinned document checkpoint')]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/docs/{id}/revision-state')]
#[RequiresPermission('files.objects.read')]
#[RequiresEntitlement(featureKey: 'files.collab.enabled')]
final readonly class ReadRevisionStateAction
{
    public function __construct(private ReadRevisionStateRepository $revisions, private Request $request) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] #[FromQuery] ReadRevisionStateInput $input, OperationContext $context): CollabPayloadOutput
    {
        [$scope, $actor] = RequireFilesScope::resolve($this->request);
        if (!$actor instanceof FilesDrivePrincipal || $actor->scope !== $scope || !$actor->can(FilesDrivePrincipal::READ)) {
            throw new AccessDeniedHttpException();
        }
        $input->validateRequest($this->request);

        return new CollabPayloadOutput(
            payload: $this->revisions->read($actor, $input, $this->request),
            headers: ['Cache-Control' => 'private, no-store'],
        );
    }
}

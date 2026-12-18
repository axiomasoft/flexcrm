<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Actions;

use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Application\Dtos\ReadDrivePageInput;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Repositories\ReadDrivePageRepository;
use FlexCrm\Modules\DocumentVault\Application\Dtos\ReadDrivePageOutput;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromQuery;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

#[Operation(id: 'files.drive.read_page', transactional: false, summary: 'Read one authorized drive page')]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/files/drive-page')]
#[RequiresPermission('files.objects.read')]
#[RequiresEntitlement(featureKey: 'files.vault.enabled')]
final readonly class ReadDrivePageAction
{
    public function __construct(private ReadDrivePageRepository $pages, private Request $request) {}

    #[\NoDiscard]
    public function execute(#[FromQuery] ReadDrivePageInput $input, OperationContext $context): ReadDrivePageOutput
    {
        [$scope, $actor] = RequireFilesScope::resolve($this->request);
        if (!$actor instanceof FilesDrivePrincipal || $actor->scope !== $scope || !$actor->can(FilesDrivePrincipal::READ)) {
            throw new AccessDeniedHttpException();
        }

        $validated = ReadDrivePageInput::fromRequest($this->request);
        if ($input != $validated) {
            throw new \Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException();
        }

        try {
            return new ReadDrivePageOutput(...$this->pages->read($actor, $validated, $this->request));
        } catch (QueryException $error) {
            if (($error->errorInfo[0] ?? null) === '55P03') {
                throw new ServiceUnavailableHttpException(1, 'Drive busy');
            }

            throw $error;
        }
    }
}

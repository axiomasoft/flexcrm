<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Presentation\Wire;

use FlexCMS\Kernel\Scope\ScopeContext;
use FlexCMS\Wire\Server\AuthorizerInterface;
use FlexCMS\Wire\Server\EpochFenceReaderInterface;
use FlexCMS\Wire\Server\WireCommandStore;
use FlexCMS\Wire\Server\WireKernel;
use FlexCMS\Wire\WireError;
use FlexCMS\Wire\WireOperation;
use FlexCMS\Wire\WireRequest;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesWireReceiver;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Http\PrepareRenderWireCommand;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

final readonly class RenderSnapshotWireHandler
{
    public const string PATH = '/internal/v1/files/templates/render-from-snapshot';
    public const string OPERATION = 'files.templates.render_from_snapshot';

    public function __construct(private Container $container, private DatabaseManager $database) {}

    public function __invoke(Request $request): Response
    {
        if (!$this->container->bound(AuthorizerInterface::class) || !$this->container->bound(EpochFenceReaderInterface::class)) {
            return new JsonResponse(['code' => 'wire_unavailable'], 503);
        }
        $authorizer = $this->container->make(PrepareRenderWireCommand::class);
        $kernel = new WireKernel(
            FilesWireReceiver::protocol($this->container),
            $this->database->connection('pgsql'),
            new WireCommandStore('files', 'files_wire_commands', false),
            $authorizer,
            $this->container->make(EpochFenceReaderInterface::class),
            static function () use ($request): ScopeContext {
                $scope = $request->attributes->get(ScopeContext::class);
                if ($scope instanceof ScopeContext) {
                    try {
                        return OfficeFilesTransactionContext::forCompany($scope);
                    } catch (LogicException) {
                        // Only the host's verified request scope can initialize this transaction.
                    }
                }
                throw new WireError('invalid_tenant_binding', 403, 'A verified Files tenant binding is required.');
            },
        );
        $result = $kernel->handle(
            new WireRequest($request->method(), $request->getPathInfo(), $request->headers->all(), $request->getContent()),
            new WireOperation(self::OPERATION, 'POST', self::PATH),
            $authorizer->append(...),
        );

        return new Response($result->body, $result->status, $result->headers);
    }
}

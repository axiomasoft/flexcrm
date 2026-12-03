<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\Providers;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Runtime\Http\OperationRouteRegistrar;
use FlexChassis\Runtime\Http\ProblemProjector;
use FlexChassis\Runtime\Http\ProblemProjectorConfig;
use FlexCrm\Modules\DocumentTemplates\Application\Actions\CreateDocumentTemplateAction;
use FlexCrm\Modules\DocumentTemplates\Application\Actions\DeleteDocumentTemplateAction;
use FlexCrm\Modules\DocumentTemplates\Application\Actions\RenderDocumentTemplateAction;
use FlexCrm\Modules\DocumentTemplates\Application\Actions\UpdateDocumentTemplateAction;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\CreateDocumentTemplateInput;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\DeleteDocumentTemplateInput;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\GetDocumentTemplateInput;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\GetRenderJobStatusInput;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\ListDocumentTemplatesInput;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\RenderDocumentTemplateInput;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\UpdateDocumentTemplateInput;
use FlexCrm\Modules\DocumentTemplates\Application\Queries\GetDocumentTemplateQuery;
use FlexCrm\Modules\DocumentTemplates\Application\Queries\GetRenderJobStatusQuery;
use FlexCrm\Modules\DocumentTemplates\Application\Queries\ListDocumentTemplatesQuery;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use FlexCrm\Modules\DocumentTemplates\Presentation\Wire\RenderSnapshotWireHandler;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use InvalidArgumentException;
use JsonException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class DocumentTemplatesEndpointCatalog
{
    public static function register(Router $router, Application $app): void
    {
        $specs = [
            ['method' => 'GET', 'path' => '/', 'handler' => ListDocumentTemplatesQuery::class, 'input' => ListDocumentTemplatesInput::class, 'operation_id' => 'files.templates.index', 'route_name' => 'files.templates.index'],
            ['method' => 'POST', 'path' => '/', 'handler' => CreateDocumentTemplateAction::class, 'input' => CreateDocumentTemplateInput::class, 'operation_id' => 'files.templates.store', 'success_status' => 201, 'route_name' => 'files.templates.store'],
            ['method' => 'GET', 'path' => '/{id}', 'handler' => GetDocumentTemplateQuery::class, 'input' => GetDocumentTemplateInput::class, 'operation_id' => 'files.templates.show', 'where_uuid' => ['id'], 'route_name' => 'files.templates.show'],
            ['method' => 'PUT', 'path' => '/{id}', 'handler' => UpdateDocumentTemplateAction::class, 'input' => UpdateDocumentTemplateInput::class, 'operation_id' => 'files.templates.update', 'where_uuid' => ['id'], 'route_name' => 'files.templates.update'],
            ['method' => 'DELETE', 'path' => '/{id}', 'handler' => DeleteDocumentTemplateAction::class, 'input' => DeleteDocumentTemplateInput::class, 'operation_id' => 'files.templates.delete', 'success_status' => 204, 'where_uuid' => ['id'], 'route_name' => 'files.templates.delete'],
            ['method' => 'POST', 'path' => '/{id}/render', 'handler' => RenderDocumentTemplateAction::class, 'input' => RenderDocumentTemplateInput::class, 'operation_id' => 'files.templates.render', 'success_status' => 202, 'where_uuid' => ['id'], 'route_name' => 'files.templates.render'],
            ['method' => 'GET', 'path' => '/jobs/{job}', 'handler' => GetRenderJobStatusQuery::class, 'input' => GetRenderJobStatusInput::class, 'operation_id' => 'files.templates.status', 'where_uuid' => ['job'], 'route_name' => 'files.templates.status'],
        ];

        $contextFactory = static function (Request $request) use ($app): OperationContext {
            if (strlen($request->getContent()) > 1_100_000) {
                throw DocumentTemplatesProblems::fromCode('render_input_size_exceeded', 413);
            }
            [$scope] = RequireFilesScope::resolve($request);
            $app->instance(ScopeContext::class, $scope);

            $key = $request->header('Idempotency-Key');
            $zero = UuidV7::fromString('00000000-0000-7000-8000-000000000000');

            return new OperationContext(
                accountId: UuidV7::fromString($scope->accountId),
                activeCompanyId: UuidV7::fromString($scope->scopeId ?? (string) $zero),
                companyMode: 'company',
                visibleCompanyIds: [],
                actorUserId: UuidV7::fromString($scope->actorId ?? (string) $zero),
                activeRoleId: $scope->activeRoleId !== null ? UuidV7::fromString($scope->activeRoleId) : null,
                orgScopeLtree: null,
                licensedAppSlots: [],
                policyEpoch: 1,
                operationId: $zero,
                idempotencyKey: is_string($key) && $key !== '' ? $key : null,
                traceparent: (string) $request->header('traceparent', '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01'),
                deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
                channel: 'rest',
            );
        };

        $errorMapper = static function (Throwable $error): ?Response {
            $projector = new ProblemProjector(new ProblemProjectorConfig(errorUrnPrefix: 'urn:flexcrm:error:'));
            if ($error instanceof DomainProblem) {
                return $projector->toRestResponse($error, bin2hex(random_bytes(16)));
            }
            if ($error instanceof InvalidArgumentException || $error instanceof JsonException) {
                return $projector->toRestResponse(
                    DocumentTemplatesProblems::fromCode('invalid_render_request'),
                    bin2hex(random_bytes(16)),
                );
            }

            return null;
        };

        $router->prefix('api/v1/templates')
            ->middleware(['api', 'auth', RequireFilesScope::class])
            ->group(static function (Router $group) use ($app, $specs, $contextFactory, $errorMapper): void {
                OperationRouteRegistrar::registerRoutes($group, $app, $specs, $contextFactory, $errorMapper);
            });

        $router->post(RenderSnapshotWireHandler::PATH, RenderSnapshotWireHandler::class)
            ->middleware('api')
            ->name(RenderSnapshotWireHandler::OPERATION);
    }

    public static function scopeFromOperation(OperationContext $ctx): ScopeContext
    {
        return new ScopeContext(
            gucPrefix: 'flexcrm',
            accountId: (string) $ctx->accountId,
            incarnation: 'active',
            scopeId: (string) $ctx->activeCompanyId,
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: [(string) $ctx->activeCompanyId],
            actorId: (string) $ctx->actorUserId,
            activeRoleId: (string) ($ctx->activeRoleId ?? $ctx->actorUserId),
            searchPath: SchemaSearchPath::from(['files', 'ext']),
            scopeGucNoun: 'company',
        );
    }
}

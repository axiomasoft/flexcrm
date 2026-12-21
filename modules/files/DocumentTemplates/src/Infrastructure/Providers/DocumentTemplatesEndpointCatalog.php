<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\Providers;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\Http\OperationRouteRegistrar;
use FlexChassis\Runtime\Http\ProblemProjector;
use FlexChassis\Runtime\Http\ProblemProjectorConfig;
use FlexCrm\Modules\DocumentTemplates\Application\Actions\CreateDocumentTemplateAction;
use FlexCrm\Modules\DocumentTemplates\Application\Actions\DeleteDocumentTemplateAction;
use FlexCrm\Modules\DocumentTemplates\Application\Actions\DownloadSigningArtifactInput;
use FlexCrm\Modules\DocumentTemplates\Application\Actions\GrantSigningArtifactDownloadAction;
use FlexCrm\Modules\DocumentTemplates\Application\Actions\RenderDocumentTemplateAction;
use FlexCrm\Modules\DocumentTemplates\Application\Actions\SealRenderedRevisionAction;
use FlexCrm\Modules\DocumentTemplates\Application\Actions\UpdateDocumentTemplateAction;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\CreateDocumentTemplateInput;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\DeleteDocumentTemplateInput;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\GetDocumentTemplateInput;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\GetRenderJobStatusInput;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\ListDocumentTemplatesInput;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\RenderDocumentTemplateInput;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\SealRenderedRevisionInput;
use FlexCrm\Modules\DocumentTemplates\Application\Dtos\UpdateDocumentTemplateInput;
use FlexCrm\Modules\DocumentTemplates\Application\Queries\GetDocumentTemplateQuery;
use FlexCrm\Modules\DocumentTemplates\Application\Queries\GetRenderJobStatusQuery;
use FlexCrm\Modules\DocumentTemplates\Application\Queries\ListDocumentTemplatesQuery;
use FlexCrm\Modules\DocumentTemplates\Application\Queries\ListSigningSafeQuery;
use FlexCrm\Modules\DocumentTemplates\Application\Queries\ReadSigningArtifactInput;
use FlexCrm\Modules\DocumentTemplates\Application\Queries\ReadSigningArtifactQuery;
use FlexCrm\Modules\DocumentTemplates\Application\Queries\ReadSigningEvidenceInput;
use FlexCrm\Modules\DocumentTemplates\Application\Queries\ReadSigningEvidenceQuery;
use FlexCrm\Modules\DocumentTemplates\Application\Queries\SigningSafeInput;
use FlexCrm\Modules\DocumentTemplates\Application\Support\OperationScopeResolver;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use FlexCrm\Modules\DocumentTemplates\Presentation\Wire\ReadSealedSigningRevisionWireHandler;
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
            ['method' => 'POST', 'path' => '/jobs/{job}/seal', 'handler' => SealRenderedRevisionAction::class, 'input' => SealRenderedRevisionInput::class, 'operation_id' => 'files.templates.seal_rendered_revision', 'mutation' => true, 'require_idempotency_key' => true, 'success_status' => 201, 'where_uuid' => ['job'], 'route_name' => 'files.templates.seal_rendered_revision'],
        ];

        // Ensure co-located input DTO classes are autoloadable before route registration reflects them.
        class_exists(ListSigningSafeQuery::class);
        class_exists(ReadSigningArtifactQuery::class);
        class_exists(ReadSigningEvidenceQuery::class);
        class_exists(GrantSigningArtifactDownloadAction::class);

        $safeSpecs = [
            ['method' => 'GET', 'path' => '/', 'handler' => ListSigningSafeQuery::class, 'input' => SigningSafeInput::class, 'operation_id' => 'files.signing.safe.list', 'route_name' => 'files.signing.safe.list'],
            ['method' => 'GET', 'path' => '/{artifact}', 'handler' => ReadSigningArtifactQuery::class, 'input' => ReadSigningArtifactInput::class, 'operation_id' => 'files.signing.safe.read', 'where_uuid' => ['artifact'], 'route_name' => 'files.signing.safe.read'],
            ['method' => 'POST', 'path' => '/{artifact}/download-grant', 'handler' => GrantSigningArtifactDownloadAction::class, 'input' => DownloadSigningArtifactInput::class, 'operation_id' => 'files.signing.safe.download', 'where_uuid' => ['artifact'], 'route_name' => 'files.signing.safe.download'],
        ];

        $evidenceSpecs = [
            ['method' => 'GET', 'path' => '/{id}', 'handler' => ReadSigningEvidenceQuery::class, 'input' => ReadSigningEvidenceInput::class, 'operation_id' => 'files.signing.evidence.read', 'where_uuid' => ['id'], 'route_name' => 'files.signing.evidence.read'],
        ];

        $bindScope = static function (Request $request, Closure $next) use ($app): Response {
            [$scope] = RequireFilesScope::resolve($request);
            $hadScope = $app->resolved(ScopeContext::class);
            $previousScope = $hadScope ? $app->make(ScopeContext::class) : null;
            $app->instance(ScopeContext::class, $scope);
            try {
                return $next($request);
            } finally {
                if ($hadScope && $previousScope !== null) {
                    $app->instance(ScopeContext::class, $previousScope);
                } else {
                    $app->forgetInstance(ScopeContext::class);
                }
            }
        };

        $contextFactory = static function (Request $request): OperationContext {
            if (strlen($request->getContent()) > 1_100_000) {
                throw DocumentTemplatesProblems::fromCode('render_input_size_exceeded', 413);
            }
            [$scope] = RequireFilesScope::resolve($request);

            $key = $request->header('Idempotency-Key');
            $zero = UuidV7::fromString('00000000-0000-7000-8000-000000000000');
            $policyEpochRaw = $scope->extensionGucs['flexcrm.policy_epoch'] ?? null;
            $policyEpoch = is_string($policyEpochRaw) && preg_match('/\A[1-9][0-9]{0,15}\z/', $policyEpochRaw) === 1
                ? (int) $policyEpochRaw
                : 1;

            return new OperationContext(
                accountId: UuidV7::fromString($scope->accountId),
                activeCompanyId: UuidV7::fromString($scope->scopeId ?? (string) $zero),
                companyMode: 'company',
                visibleCompanyIds: [],
                actorUserId: UuidV7::fromString($scope->actorId ?? (string) $zero),
                activeRoleId: $scope->activeRoleId !== null ? UuidV7::fromString($scope->activeRoleId) : null,
                orgScopeLtree: null,
                licensedAppSlots: [],
                policyEpoch: $policyEpoch,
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

        $router->group(
            ['prefix' => 'api/v1/templates', 'middleware' => ['api', 'auth', RequireFilesScope::class, $bindScope]],
            static function (Router $group) use ($app, $specs, $contextFactory, $errorMapper): void {
                OperationRouteRegistrar::registerRoutes($group, $app, $specs, $contextFactory, $errorMapper);
            },
        );

        $noStoreResponder = static function (mixed $output, Request $request, array $spec): Response {
            $payload = is_object($output) && method_exists($output, 'toArray')
                ? $output->toArray()
                : (is_object($output) && property_exists($output, 'payload') ? $output->payload : $output);
            $status = is_object($output) && property_exists($output, 'statusCode')
                ? (int) $output->statusCode
                : (int) ($spec['success_status'] ?? 200);

            return new \Illuminate\Http\JsonResponse($payload, $status, ['Cache-Control' => 'no-store']);
        };

        $router->group(
            ['prefix' => 'api/v1/files/signing/safe', 'middleware' => ['api', 'auth', RequireFilesScope::class, $bindScope]],
            static function (Router $group) use ($app, $safeSpecs, $contextFactory, $errorMapper, $noStoreResponder): void {
                OperationRouteRegistrar::registerRoutes($group, $app, $safeSpecs, $contextFactory, $errorMapper, $noStoreResponder);
            },
        );

        $router->group(
            ['prefix' => 'api/v1/files/signing/evidence', 'middleware' => ['api', 'auth', RequireFilesScope::class, $bindScope]],
            static function (Router $group) use ($app, $evidenceSpecs, $contextFactory, $errorMapper, $noStoreResponder): void {
                OperationRouteRegistrar::registerRoutes($group, $app, $evidenceSpecs, $contextFactory, $errorMapper, $noStoreResponder);
            },
        );

        $router->post(RenderSnapshotWireHandler::PATH, RenderSnapshotWireHandler::class)
            ->middleware('api')
            ->name(RenderSnapshotWireHandler::OPERATION);

        $router->post(ReadSealedSigningRevisionWireHandler::PATH, ReadSealedSigningRevisionWireHandler::class)
            ->middleware('api')
            ->name(ReadSealedSigningRevisionWireHandler::OPERATION);
    }

    public static function scopeFromOperation(OperationContext $ctx): ScopeContext
    {
        return OperationScopeResolver::resolve(null, $ctx);
    }
}

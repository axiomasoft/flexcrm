<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Infrastructure\Providers;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7 as OperationId;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Projects\Application\Actions\ChangeProjectMembershipAction;
use FlexCrm\Modules\Projects\Application\Dtos\ProjectMembershipInput;
use FlexChassis\Runtime\Http\OperationRouteRegistrar;
use FlexCrm\Modules\Projects\Application\Actions\CreateProjectAction;
use FlexCrm\Modules\Projects\Application\Actions\DeleteProjectAction;
use FlexCrm\Modules\Projects\Application\Actions\UpdateTaskProjectAction;
use FlexCrm\Modules\Projects\Application\Dtos\CreateProjectInput;
use FlexCrm\Modules\Projects\Application\Dtos\DeleteProjectInput;
use FlexCrm\Modules\Projects\Application\Dtos\GetProjectInput;
use FlexCrm\Modules\Projects\Application\Dtos\ListProjectsInput;
use FlexCrm\Modules\Projects\Application\Dtos\UpdateProjectInput;
use FlexCrm\Modules\Projects\Application\Queries\GetTaskProjectQuery;
use FlexCrm\Modules\Projects\Application\Queries\ListTaskProjectsQuery;
use FlexCrm\Modules\Projects\Infrastructure\Http\ProjectsHttpBoundary;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;

final class ProjectsEndpointCatalog
{
    public static function register(Router $router, Application $app): void
    {
        $readSpecs = [
            ['method' => 'GET', 'path' => 'projects', 'handler' => ListTaskProjectsQuery::class, 'input' => ListProjectsInput::class, 'operation_id' => 'projects.project.list', 'envelope_key' => 'data'],
            ['method' => 'GET', 'path' => 'projects/{id}', 'handler' => GetTaskProjectQuery::class, 'input' => GetProjectInput::class, 'operation_id' => 'projects.project.get', 'envelope_key' => 'data', 'where_uuid' => ['id']],
        ];

        $writeSpecs = [
            ['method' => 'POST', 'path' => 'projects', 'handler' => CreateProjectAction::class, 'input' => CreateProjectInput::class, 'operation_id' => 'projects.project.create', 'success_status' => 201, 'envelope_key' => 'data'],
            ['method' => 'PATCH', 'path' => 'projects/{id}', 'handler' => UpdateTaskProjectAction::class, 'input' => UpdateProjectInput::class, 'operation_id' => 'projects.project.update', 'success_status' => 204, 'where_uuid' => ['id']],
            ['method' => 'POST', 'path' => 'projects/{id}/members', 'handler' => ChangeProjectMembershipAction::class, 'input' => ProjectMembershipInput::class, 'operation_id' => 'projects.project.change_membership', 'envelope_key' => 'data', 'where_uuid' => ['id']],
            ['method' => 'DELETE', 'path' => 'projects/{id}', 'handler' => DeleteProjectAction::class, 'input' => DeleteProjectInput::class, 'operation_id' => 'projects.project.delete', 'success_status' => 204, 'where_uuid' => ['id']],
        ];

        $contextFactory = static fn (Request $request, array $spec): OperationContext => self::context($request, $app);
        $mapper = static fn (\Throwable $error, Request $request) => (new ProjectsHttpBoundary())->handle(
            $request, static fn () => throw $error,
        );

        $router->prefix('api/v1/tasks')
            ->middleware(['api', ProjectsHttpBoundary::class])
            ->group(static function (Router $group) use ($app, $readSpecs, $writeSpecs, $contextFactory, $mapper): void {
                $group->middleware('throttle:api-read')->group(static function (Router $readGroup) use ($app, $readSpecs, $contextFactory, $mapper): void {
                    OperationRouteRegistrar::registerRoutes($readGroup, $app, $readSpecs, $contextFactory, errorMapper: $mapper);
                });
                $group->middleware('throttle:api-write')->group(static function (Router $writeGroup) use ($app, $writeSpecs, $contextFactory, $mapper): void {
                    OperationRouteRegistrar::registerRoutes($writeGroup, $app, $writeSpecs, $contextFactory, errorMapper: $mapper);
                });
            });
    }

    public static function context(Request $request, Application $app): OperationContext
    {
        $started = hrtime(true);
        $proof = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
        $db = $app->make(ScopedDatabasePort::class);
        $scope = $db->run($db->scope(...));
        if (!$proof instanceof AccessProof || $scope->scopeMode !== ScopeMode::Scoped
            || $scope->accountId !== $proof->accountId() || $scope->scopeId !== $proof->companyId()
            || $scope->actorId !== $proof->actorId() || $scope->activeRoleId !== $proof->roleId()) {
            throw new DomainProblem(ProblemCategory::Authorization, 'projects.scope_denied', 'An active company role is required.');
        }

        $key = $request->header('Idempotency-Key');
        $write = !$request->isMethodSafe();
        if (($write && count($request->headers->all('Idempotency-Key')) !== 1)
            || ($key !== null && !OperationContext::isValidIdempotencyKey($key))
            || ($write && $request->query->count() !== 0)
            || ($request->route('id') !== null && ($request->json()->has('id') || $request->query->has('id')))) {
            throw new DomainProblem(ProblemCategory::Validation, 'protocol.validation_failed', 'Invalid project command or key.');
        }

        return new OperationContext(
            accountId: UuidV7::fromString($scope->accountId),
            activeCompanyId: UuidV7::fromString($proof->companyId()),
            companyMode: $scope->scopeMode->value,
            visibleCompanyIds: $scope->visibleScopeIds,
            actorUserId: UuidV7::fromString($proof->actorId()),
            activeRoleId: UuidV7::fromString($proof->roleId()),
            orgScopeLtree: null,
            licensedAppSlots: [],
            policyEpoch: $proof->policyEpoch(),
            operationId: UuidV7::fromString(OperationId::generate()),
            idempotencyKey: $key,
            traceparent: '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01',
            deadlineMonotonicNs: $started + 5_000_000_000,
            channel: 'rest',
        );
    }
}

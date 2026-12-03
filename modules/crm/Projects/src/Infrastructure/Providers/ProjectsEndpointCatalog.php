<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Infrastructure\Providers;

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
            ['method' => 'DELETE', 'path' => 'projects/{id}', 'handler' => DeleteProjectAction::class, 'input' => DeleteProjectInput::class, 'operation_id' => 'projects.project.delete', 'success_status' => 204, 'where_uuid' => ['id']],
        ];

        $contextFactory = self::contextFactory();

        $router->prefix('api/v1/tasks')
            ->middleware(['api', ProjectsHttpBoundary::class])
            ->group(static function (Router $group) use ($app, $readSpecs, $writeSpecs, $contextFactory): void {
                $group->middleware('throttle:api-read')->group(static function (Router $readGroup) use ($app, $readSpecs, $contextFactory): void {
                    OperationRouteRegistrar::registerRoutes($readGroup, $app, $readSpecs, $contextFactory);
                });
                $group->middleware('throttle:api-write')->group(static function (Router $writeGroup) use ($app, $writeSpecs, $contextFactory): void {
                    OperationRouteRegistrar::registerRoutes($writeGroup, $app, $writeSpecs, $contextFactory);
                });
            });
    }

    /**
     * @return \Closure(Request, array<string, mixed>): OperationContext
     */
    private static function contextFactory(): \Closure
    {
        return static function (Request $request, array $spec): OperationContext {
            $key = $request->header('Idempotency-Key');
            $zero = UuidV7::fromString('00000000-0000-7000-8000-000000000000');

            return new OperationContext(
                accountId: $zero,
                activeCompanyId: $zero,
                companyMode: 'company',
                visibleCompanyIds: [],
                actorUserId: $zero,
                activeRoleId: null,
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
    }
}

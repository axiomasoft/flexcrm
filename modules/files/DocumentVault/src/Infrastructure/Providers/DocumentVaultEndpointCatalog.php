<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Providers;

use FlexChassis\Kernel\Identifiers\UuidV7 as OperationId;
use FlexChassis\Runtime\Http\OperationRouteRegistrar;
use FlexCrm\Modules\DocumentVault\Application\Actions\CompleteVaultUploadAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\CreateSceneAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\CreateTusUploadAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\IssueDownloadGrantAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\ReadDrivePageAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\SelectRevisionAction;
use FlexCrm\Modules\DocumentVault\Presentation\Wire\GrantSiteReleaseMediaWireHandler;
use FlexCrm\Modules\DocumentVault\Presentation\Wire\ResolvePointerWireHandler;
use FlexCrm\Modules\DocumentVault\Presentation\Wire\RetainRevisionWireHandler;
use FlexCrm\Modules\DocumentVault\Application\Actions\RecordNodeViewAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\ReadNodeInspectorAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\PreviewDriveMoveAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\ConfirmDriveMoveAction;
use FlexCrm\Modules\DocumentVault\Application\Queries\ListRecentNodesQuery;
use FlexCrm\Modules\DocumentVault\Application\Queries\ReadSceneQuery;
use FlexCrm\Modules\DocumentVault\Application\Dtos\CreateSceneInput;
use FlexCrm\Modules\DocumentVault\Application\Dtos\RecentNodesInput;
use FlexCrm\Modules\DocumentVault\Application\Dtos\RecordNodeViewInput;
use FlexCrm\Modules\DocumentVault\Application\Dtos\ReadDrivePageInput;
use FlexCrm\Modules\DocumentVault\Application\Dtos\ReadNodeInspectorInput;
use FlexCrm\Modules\DocumentVault\Application\Dtos\ConfirmDriveMoveInput;
use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Application\Dtos\CompleteVaultUploadInput;
use FlexCrm\Modules\DocumentVault\Application\Dtos\CreateTusUploadInput;
use FlexCrm\Modules\DocumentVault\Application\Dtos\DocumentVaultPayloadOutput;
use FlexCrm\Modules\DocumentVault\Application\Dtos\FilesExecutionScope;
use FlexCrm\Modules\DocumentVault\Application\Dtos\IssueDownloadGrantInput;
use FlexCrm\Modules\DocumentVault\Domain\Upload\UploadRefusal;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Controllers\CreateFilesDriveController;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Controllers\FilesDriveIndexController;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Controllers\OfficeMergeController;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\EnforceAppSeat;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\FilesHttpBoundary;
use FlexCrm\Modules\DocumentVault\Presentation\Streaming\FilesStreamingRoutes;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Routes\FilesApiServiceProvider;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class DocumentVaultEndpointCatalog
{
    public static function register(Router $router, Application $app): void
    {
        FilesApiServiceProvider::registerOwnerRoutes($router);
        FilesStreamingRoutes::register($router);
        $router->get('api/v1/drives', FilesDriveIndexController::class)
            ->middleware([FilesHttpBoundary::class, RequireFilesScope::class]);
        $router->post('api/v1/drives', CreateFilesDriveController::class)
            ->middleware([FilesHttpBoundary::class, RequireFilesScope::class]);

        foreach ([ResolvePointerWireHandler::class, RetainRevisionWireHandler::class, GrantSiteReleaseMediaWireHandler::class] as $handler) {
            $router->post($handler::PATH, [$handler, 'execute']);
        }

        $specs = [
            ['method' => 'POST', 'path' => '/nodes/{node}/resolve-pointer', 'handler' => SelectRevisionAction::class, 'input' => SelectRevisionAction::INPUT, 'operation_id' => 'files.nodes.resolve_pointer', 'where_uuid' => ['node']],
            ['method' => 'GET', 'path' => '/drive-page', 'handler' => ReadDrivePageAction::class, 'input' => ReadDrivePageInput::class, 'operation_id' => 'files.drive.read_page'],
            ['method' => 'GET', 'path' => '/nodes/{node}/inspector', 'handler' => ReadNodeInspectorAction::class, 'input' => ReadNodeInspectorInput::class, 'operation_id' => 'files.nodes.inspector', 'where_uuid' => ['node']],
            ['method' => 'POST', 'path' => '/nodes/{node}/move-preview', 'handler' => PreviewDriveMoveAction::class, 'input' => ConfirmDriveMoveInput::class, 'operation_id' => 'files.nodes.move_preview', 'where_uuid' => ['node']],
            ['method' => 'POST', 'path' => '/nodes/{node}/move-confirmed', 'handler' => ConfirmDriveMoveAction::class, 'input' => ConfirmDriveMoveInput::class, 'operation_id' => 'files.nodes.move_confirmed', 'where_uuid' => ['node']],
            ['method' => 'GET', 'path' => '/recent', 'handler' => ListRecentNodesQuery::class, 'input' => RecentNodesInput::class, 'operation_id' => 'files.nodes.recent'],
            ['method' => 'POST', 'path' => '/nodes/{node}/record-view', 'handler' => RecordNodeViewAction::class, 'input' => RecordNodeViewInput::class, 'operation_id' => 'files.nodes.record_view', 'where_uuid' => ['node'], 'success_status' => 204],
            ['method' => 'GET', 'path' => '/{node}/stream', 'handler' => IssueDownloadGrantAction::class, 'input' => IssueDownloadGrantInput::class, 'operation_id' => 'files.download.issue_grant', 'where_uuid' => ['node']],
            ['method' => 'POST', 'path' => '/uploads/complete', 'handler' => CompleteVaultUploadAction::class, 'input' => CompleteVaultUploadInput::class, 'operation_id' => 'files.uploads.complete'],
            ['method' => 'POST', 'path' => '/uploads/tus', 'handler' => CreateTusUploadAction::class, 'input' => CreateTusUploadInput::class, 'operation_id' => 'files.uploads.tus.create', 'success_status' => 201],
        ];

        $router->prefix('api/v1/files')
            ->middleware([FilesHttpBoundary::class, RequireFilesScope::class])
            ->group(static function (Router $group) use ($app, $specs): void {
                OperationRouteRegistrar::registerRoutes(
                    $group,
                    $app,
                    $specs,
                    self::contextFactory($app),
                    null,
                    self::responder(),
                );
            });

        $sceneSpecs = [
            ['method' => 'POST', 'path' => '/scenes', 'handler' => CreateSceneAction::class, 'input' => CreateSceneInput::class, 'operation_id' => 'files.scenes.create', 'success_status' => 201],
            ['method' => 'GET', 'path' => '/scenes/{id}', 'handler' => ReadSceneQuery::class, 'input' => ReadSceneQuery::INPUT, 'operation_id' => 'files.scenes.read', 'where_uuid' => ['id']],
        ];

        $router->prefix('api/v1/docs')
            ->middleware([FilesHttpBoundary::class, RequireFilesScope::class])
            ->group(static function (Router $group) use ($app, $sceneSpecs): void {
                OperationRouteRegistrar::registerRoutes(
                    $group,
                    $app,
                    $sceneSpecs,
                    self::contextFactory($app),
                    null,
                    self::responder(),
                );
            });

        if ((bool) $app->make('config')->get('files-vaulter.merge.enabled', false)) {
            $router->prefix('api/v1/files/merge')
                ->middleware([FilesHttpBoundary::class, RequireFilesScope::class])
                ->group(static function (Router $group): void {
                    $group->post('/preview', [OfficeMergeController::class, 'preview'])->name('files.merge.preview');
                    $group->post('/plans/{planId}/commit', [OfficeMergeController::class, 'commit'])->name('files.merge.commit');
                    $group->get('/plans/{planId}', [OfficeMergeController::class, 'status'])->name('files.merge.status');
                });
        }
    }

    public static function registerApiUploadRoutes(Router $router, Application $app): void
    {
        $specs = [
            ['method' => 'POST', 'path' => 'files/uploads/stage', 'handler' => CreateTusUploadAction::class, 'input' => CreateTusUploadInput::class, 'operation_id' => 'files.uploads.tus.create', 'success_status' => 201, 'middleware' => ['throttle:vaulter-uploads'], 'route_name' => 'uploads.stage'],
            ['method' => 'POST', 'path' => 'files/nodes/files', 'handler' => CompleteVaultUploadAction::class, 'input' => CompleteVaultUploadInput::class, 'operation_id' => 'files.uploads.complete', 'route_name' => 'files.store'],
        ];

        OperationRouteRegistrar::registerRoutes(
            $router,
            $app,
            $specs,
            self::contextFactory($app),
            null,
            self::responder(),
        );
    }

    /**
     * @return \Closure(Request, array<string, mixed>): OperationContext
     */
    private static function contextFactory(Application $app): \Closure
    {
        return static function (Request $request, array $spec) use ($app): OperationContext {
            [$scope, $actor] = RequireFilesScope::resolve($request);
            $capability = match ($spec['operation_id']) {
                'files.drive.read_page', 'files.nodes.recent', 'files.nodes.inspector', 'files.nodes.resolve_pointer', 'files.scenes.read' => FilesDrivePrincipal::READ,
                'files.nodes.record_view' => FilesDrivePrincipal::PERSONAL,
                'files.nodes.move_preview', 'files.nodes.move_confirmed', 'files.scenes.create' => FilesDrivePrincipal::WRITE,
                default => null,
            };
            $driveOperation = $capability !== null;
            if ($driveOperation && (!$actor instanceof FilesDrivePrincipal || !$actor->can($capability))) {
                throw new AccessDeniedHttpException();
            }
            $epoch = $driveOperation ? $actor->versions['policy_epoch'] : $request->attributes->get('flexcrm.policy_epoch');
            if (!is_int($epoch) || $epoch < 1 || !$scope->verifyBinding || $scope->binding === null
                || $scope->scopeId === null || $scope->visibleScopeIds !== [$scope->scopeId]) {
                throw new AccessDeniedHttpException();
            }
            if (!$driveOperation || $capability === FilesDrivePrincipal::WRITE) {
                EnforceAppSeat::assertAuthorized($request);
            }
            $uploadLength = null;
            if ($spec['operation_id'] === 'files.uploads.tus.create') {
                $rawLength = $request->headers->get('Upload-Length');
                if (is_string($rawLength)) {
                    if (preg_match('/\A[0-9]{1,10}\z/', $rawLength) !== 1) {
                        throw new UploadRefusal('invalid_upload_header', 422);
                    }
                    $uploadLength = (int) $rawLength;
                }
            }
            if (!$driveOperation) {
                $app->instance(FilesExecutionScope::class, new FilesExecutionScope(
                    $scope,
                    $actor,
                    $uploadLength,
                    new FilesScope($scope),
                ));
            }

            $key = $request->header('Idempotency-Key');
            if ($driveOperation && $spec['operation_id'] === 'files.nodes.record_view'
                && (!is_string($key) || !preg_match('/\A[A-Za-z0-9._:\-]{1,200}\z/D', $key))) {
                throw new \Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException();
            }

            return new OperationContext(
                accountId: UuidV7::fromString($scope->accountId),
                activeCompanyId: UuidV7::fromString($scope->scopeId),
                companyMode: 'company',
                visibleCompanyIds: $scope->visibleScopeIds,
                actorUserId: UuidV7::fromString($scope->actorId),
                activeRoleId: $scope->activeRoleId !== null ? UuidV7::fromString($scope->activeRoleId) : null,
                orgScopeLtree: null,
                licensedAppSlots: $driveOperation && $capability !== FilesDrivePrincipal::WRITE
                    ? ['plan:base'] : $request->attributes->get(EnforceAppSeat::ATTR_LICENSED_SLOTS),
                policyEpoch: $epoch,
                operationId: UuidV7::fromString(OperationId::generate()),
                idempotencyKey: is_string($key) && $key !== '' ? $key : null,
                traceparent: (string) $request->header('traceparent', '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01'),
                deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
                channel: 'rest',
            );
        };
    }

    /**
     * @return \Closure(mixed, Request, array<string, mixed>): Response
     */
    private static function responder(): \Closure
    {
        return static function (mixed $output, Request $request, array $spec): Response {
            $payload = $output instanceof DocumentVaultPayloadOutput ? $output->payload : (array) $output;
            if ($spec['operation_id'] === 'files.uploads.tus.create') {
                return new Response('', 201, [
                    'Tus-Resumable' => '1.0.0',
                    'Cache-Control' => 'private, no-store',
                    'Location' => (string) ($payload['location'] ?? ''),
                    'Upload-Offset' => (string) ($payload['upload_offset'] ?? '0'),
                ]);
            }

            if (($spec['success_status'] ?? null) === 204) {
                return new Response('', 204, ['Cache-Control' => 'private, no-store']);
            }

            return new JsonResponse($payload, (int) ($spec['success_status'] ?? 200), ['Cache-Control' => 'private, no-store']);
        };
    }
}

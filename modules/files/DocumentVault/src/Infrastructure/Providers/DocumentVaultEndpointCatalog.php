<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Providers;

use FlexChassis\Runtime\Http\OperationRouteRegistrar;
use FlexCrm\Modules\DocumentVault\Application\Actions\CompleteVaultUploadAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\CreateTusUploadAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\IssueDownloadGrantAction;
use FlexCrm\Modules\DocumentVault\Application\Dtos\CompleteVaultUploadInput;
use FlexCrm\Modules\DocumentVault\Application\Dtos\CreateTusUploadInput;
use FlexCrm\Modules\DocumentVault\Application\Dtos\DocumentVaultPayloadOutput;
use FlexCrm\Modules\DocumentVault\Application\Dtos\FilesExecutionScope;
use FlexCrm\Modules\DocumentVault\Application\Dtos\IssueDownloadGrantInput;
use FlexCrm\Modules\DocumentVault\Domain\Upload\UploadRefusal;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesScope;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\FilesHttpBoundary;
use FlexCrm\Modules\DocumentVault\Presentation\Streaming\FilesStreamingRoutes;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;

final class DocumentVaultEndpointCatalog
{
    public static function register(Router $router, Application $app): void
    {
        FilesStreamingRoutes::register($router);

        $specs = [
            ['method' => 'GET', 'path' => '/{node}/stream', 'handler' => IssueDownloadGrantAction::class, 'input' => IssueDownloadGrantInput::class, 'operation_id' => 'files.download.issue_grant', 'where_uuid' => ['node']],
            ['method' => 'POST', 'path' => '/uploads/complete', 'handler' => CompleteVaultUploadAction::class, 'input' => CompleteVaultUploadInput::class, 'operation_id' => 'files.uploads.complete'],
            ['method' => 'POST', 'path' => '/uploads/tus', 'handler' => CreateTusUploadAction::class, 'input' => CreateTusUploadInput::class, 'operation_id' => 'files.uploads.tus.create', 'success_status' => 201],
        ];

        $router->prefix('api/v1/files')
            ->middleware([RequireFilesScope::class, FilesHttpBoundary::class])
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
            $app->instance(FilesExecutionScope::class, new FilesExecutionScope(
                $scope,
                $actor,
                $uploadLength,
                new FilesScope($scope),
            ));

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

            return new JsonResponse($payload, (int) ($spec['success_status'] ?? 200), ['Cache-Control' => 'private, no-store']);
        };
    }
}

<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use FlexCrm\Files\FilesDrivePrincipal;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Sync\Http\MergeController;
use Vaulter\Sync\Http\RequireSyncScope;
use Vaulter\Sync\Http\SyncHost;
use Vaulter\Sync\Merge\MergeOwner;

final readonly class OfficeMergeAdapter
{
    public function __construct(private Application $app) {}

    public function isEnabled(): bool
    {
        return (bool) $this->app->make('config')->get('files-vaulter.merge.enabled', false);
    }

    public function dispatch(Request $request, string $action, ?string $planId = null): JsonResponse
    {
        if (!$this->isEnabled() || !class_exists(MergeController::class)
            || !$this->app->bound(SyncHost::class) || !$this->app->bound(MergeOwner::class)) {
            return new JsonResponse(['error_code' => 'merge_adapter_unavailable'], 503);
        }

        [$scope, $actor] = RequireFilesScope::resolve($request);
        $capability = $action === 'status' ? FilesDrivePrincipal::READ : FilesDrivePrincipal::WRITE;
        if (!$actor instanceof FilesDrivePrincipal || $actor->scope !== $scope || !$actor->can($capability)) {
            throw new AccessDeniedHttpException();
        }

        $connection = $this->app->make(VaulterDatabase::class)->connection();

        return $this->app->make(OfficeFilesTransactionContext::class)->run(
            $connection,
            $scope,
            function (Connection $db) use ($actor, $request, $scope, $action, $planId): JsonResponse {
                $actor->assertCurrent($db);
                // Preserve the admitted request for subsequent principal checks.
                $copy = clone $request;
                if ($request->isJson()) {
                    $copy->setJson(clone $request->json());
                }

                return $this->app->make(RequireSyncScope::class)->handle(
                    $copy,
                    function (Request $bound) use ($scope, $action, $planId): JsonResponse {
                        if ($bound->input('tenant') !== $scope->scopeId || $bound->input('actor') !== $scope->actorId) {
                            throw new AccessDeniedHttpException();
                        }
                        $controller = $this->app->make(MergeController::class);

                        return match ($action) {
                            'preview' => $controller->preview($bound),
                            'commit' => $controller->commit($bound, $planId),
                            'status' => $controller->status($bound, $planId),
                        };
                    },
                );
            },
        );
    }
}

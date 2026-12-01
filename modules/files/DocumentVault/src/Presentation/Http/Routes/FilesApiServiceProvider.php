<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Http\Routes;

use FlexCrm\Modules\DocumentVault\Presentation\Wire\NodeBatchWireController;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

final class FilesApiServiceProvider extends ServiceProvider
{
    public function boot(Router $router): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        FilesApiRoutes::register($router);
        $router->post(NodeBatchWireController::ACL_PATH, [NodeBatchWireController::class, 'evaluate'])
            ->middleware('api')->name(NodeBatchWireController::ACL_OPERATION);
        $router->post(NodeBatchWireController::EXISTS_PATH, [NodeBatchWireController::class, 'exists'])
            ->middleware('api')->name(NodeBatchWireController::EXISTS_OPERATION);
    }
}

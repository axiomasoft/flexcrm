<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Http;

use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use Illuminate\Routing\Router;

final class DocumentTemplateRoutes
{
    public static function register(Router $router): void
    {
        $router->prefix('api/v1/templates')->name('files.templates.')
            ->middleware(['api', 'auth', RequireFilesScope::class])
            ->group(static function (Router $router): void {
                $controller = DocumentTemplatesController::class;
                $router->get('/', [$controller, 'index'])->name('index');
                $router->post('/', [$controller, 'store'])->name('store');
                $router->get('/{id}', [$controller, 'show'])->whereUuid('id')->name('show');
                $router->put('/{id}', [$controller, 'update'])->whereUuid('id')->name('update');
                $router->delete('/{id}', [$controller, 'destroy'])->whereUuid('id')->name('delete');
                $router->post('/{id}/render', [$controller, 'render'])->whereUuid('id')->name('render');
                $router->get('/jobs/{job}', [$controller, 'status'])->whereUuid('job')->name('status');
            });
        $router->post(RenderSnapshotWireController::PATH, RenderSnapshotWireController::class)
            ->middleware('api')->name(RenderSnapshotWireController::OPERATION);
    }
}

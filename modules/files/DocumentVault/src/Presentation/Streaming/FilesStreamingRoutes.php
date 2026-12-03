<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Streaming;

use FlexCrm\Modules\DocumentVault\Infrastructure\Http\FilesStreamBoundary;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\FilesHttpBoundary;
use Illuminate\Routing\Router;

final class FilesStreamingRoutes
{
    public static function register(Router $router): void
    {
        $router->get('/api/v1/files/stream/{grant}', [StreamVaultFileController::class, 'read'])
            ->middleware([FilesStreamBoundary::class, RequireFilesScope::class, FilesHttpBoundary::class]);

        $router->prefix('api/v1/files')
            ->middleware([RequireFilesScope::class, FilesHttpBoundary::class])
            ->group(static function (Router $group): void {
                $group->match(['HEAD'], '/uploads/tus/{upload}', [HandleTusUploadController::class, 'head'])->whereUuid('upload');
                $group->patch('/uploads/tus/{upload}', [HandleTusUploadController::class, 'patch'])->whereUuid('upload');
            });
    }
}

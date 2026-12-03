<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Presentation\Streaming;

use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use Illuminate\Routing\Router;

final class DocxStreamingRoutes
{
    public static function register(Router $router): void
    {
        $router->prefix('api/v1/docs/{id}')->name('files.editor-pro.')
            ->middleware(['api', 'auth', RequireFilesScope::class])
            ->where(['id' => '[0-9a-f-]{36}'])
            ->group(static function (Router $group): void {
                $group->post('docx/import', [DownloadDocxArtifactController::class, 'import'])->name('docx.import');
                $group->get('docx/jobs/{job}/artifact', [DownloadDocxArtifactController::class, 'download'])
                    ->whereUuid('job')->name('docx.artifact');
            });
    }
}

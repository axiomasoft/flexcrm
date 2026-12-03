<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Http;

use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\FilesHttpBoundary;
use Illuminate\Support\Facades\Route;

final class FilesVaultRoutes
{
    public static function register(): void
    {
        Route::get('/api/v1/files/stream/{grant}', [VaultDownloadController::class, 'read'])
            ->middleware([FilesStreamBoundary::class, RequireFilesScope::class, FilesHttpBoundary::class]);

        Route::prefix('api/v1/files')->middleware([RequireFilesScope::class, FilesHttpBoundary::class])->group(static function (): void {
            Route::get('/{node}/stream', [VaultDownloadController::class, 'issue'])->whereUuid('node');
            Route::post('/uploads/complete', [VaultUploadController::class, 'complete']);
            Route::post('/uploads/tus', [VaultTusController::class, 'start']);
            Route::match(['HEAD'], '/uploads/tus/{upload}', [VaultTusController::class, 'head'])->whereUuid('upload');
            Route::patch('/uploads/tus/{upload}', [VaultTusController::class, 'patch'])->whereUuid('upload');
        });
    }
}

<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Http;

use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use Illuminate\Routing\Router;

final class EditorProRoutes
{
    public static function register(Router $router): void
    {
        $router->prefix('api/v1/docs/{id}')->name('files.editor-pro.')
            ->middleware(['api', 'auth', RequireFilesScope::class])
            ->where(['id' => '[0-9a-f-]{36}'])
            ->group(static function (Router $router): void {
                $router->post('docx/import', [DocxExchangeController::class, 'store'])->name('docx.import');
                $router->post('docx/export', [DocxExchangeController::class, 'store'])->name('docx.export');
                $router->get('docx/jobs/{job}', [DocxExchangeController::class, 'show'])->whereUuid('job')->name('docx.status');
                $router->get('docx/jobs/{job}/artifact', [DocxExchangeController::class, 'download'])->whereUuid('job')->name('docx.artifact');
                $router->get('comments', [AnchoredCommentController::class, 'index'])->name('comments.index');
                $router->post('comments', [AnchoredCommentController::class, 'store'])->name('comments.store');
                $router->put('comments/{comment}/archival', [AnchoredCommentController::class, 'setArchived'])
                    ->whereUuid('comment')->name('comments.archive');
                $router->put('comments/{comment}/resolution', [AnchoredCommentController::class, 'setResolved'])
                    ->whereUuid('comment')->name('comments.resolve');
                $router->get('suggestions', [SuggestionController::class, 'index'])->name('suggestions.index');
                $router->post('suggestions', [SuggestionController::class, 'store'])->name('suggestions.store');
                $router->post('suggestions/{suggestion}/accept', [SuggestionController::class, 'decide'])
                    ->whereUuid('suggestion')->name('suggestions.accept');
                $router->post('suggestions/{suggestion}/reject', [SuggestionController::class, 'decide'])
                    ->whereUuid('suggestion')->name('suggestions.reject');
                $router->get('revision-pins', [RevisionPinController::class, 'index'])->name('pins.index');
                $router->put('revision-pins/{revision}', [RevisionPinController::class, 'store'])->whereUuid('revision')->name('pins.store');
                $router->delete('revision-pins/{revision}', [RevisionPinController::class, 'destroy'])->whereUuid('revision')->name('pins.destroy');
            });
    }
}

<?php

declare(strict_types=1);

use FlexCrm\Modules\McpHub\Presentation\McpStreamableHttpController;
use FlexCrm\Modules\McpHub\Presentation\OAuthProtectedResourceMetadataController;
use Illuminate\Support\Facades\Route;

$registerMcpHubRoutes = static function (): void {
    Route::get('/.well-known/oauth-protected-resource', OAuthProtectedResourceMetadataController::class)
        ->name('mcp.oauth_protected_resource');

    Route::post('/mcp', [McpStreamableHttpController::class, 'handlePost'])
        ->name('mcp.streamable_post');

    Route::get('/mcp', [McpStreamableHttpController::class, 'rejectGetWith405'])
        ->name('mcp.reject_get_405');
};

$registerMcpHubRoutes();

// When loaded via ApplicationBuilder::withRouting(api: ...) under an outer `/api` prefix group,
// also expose root-level `POST /mcp`, `GET /mcp`, and `GET /.well-known/oauth-protected-resource`.
if (Route::hasGroupStack()) {
    app()->booted(static function (): void {
        Route::middleware('api')->group(static function (): void {
            Route::get('/.well-known/oauth-protected-resource', OAuthProtectedResourceMetadataController::class)
                ->name('mcp.root.oauth_protected_resource');

            Route::post('/mcp', [McpStreamableHttpController::class, 'handlePost'])
                ->name('mcp.root.streamable_post');

            Route::get('/mcp', [McpStreamableHttpController::class, 'rejectGetWith405'])
                ->name('mcp.root.reject_get_405');
        });
    });
}

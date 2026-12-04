<?php

declare(strict_types=1);

use FlexCrm\Modules\AgentRuntime\Presentation\AgentRunsController;
use FlexCrm\Modules\AgentRuntime\Presentation\ConfirmationApprovalController;
use FlexCrm\Modules\McpHub\Presentation\McpStreamableHttpController;
use FlexCrm\Modules\McpHub\Presentation\OAuthProtectedResourceMetadataController;
use Illuminate\Support\Facades\Route;

$registerAiCellRoutes = static function (string $namePrefix = ''): void {
    Route::get('/.well-known/oauth-protected-resource', OAuthProtectedResourceMetadataController::class)
        ->name($namePrefix.'mcp.oauth_protected_resource');

    Route::post('/mcp', [McpStreamableHttpController::class, 'handlePost'])
        ->name($namePrefix.'mcp.streamable_post');

    Route::get('/mcp', [McpStreamableHttpController::class, 'rejectGetWith405'])
        ->name($namePrefix.'mcp.reject_get_405');

    Route::post('/v1/runs', [AgentRunsController::class, 'create'])
        ->name($namePrefix.'ai.runs.create');

    Route::post('/v1/confirmations/{gateId}/approve', [ConfirmationApprovalController::class, 'approve'])
        ->name($namePrefix.'ai.confirmations.v1.approve');

    Route::post('/v1/confirmations/{gateId}/reject', [ConfirmationApprovalController::class, 'reject'])
        ->name($namePrefix.'ai.confirmations.v1.reject');
};

$registerAiCellRoutes();

// When loaded via ApplicationBuilder::withRouting(api: ...) under an outer `/api` prefix group,
// also expose root-level `/mcp`, `/.well-known/oauth-protected-resource`, `/v1/runs`, and `/v1/confirmations/*`.
if (Route::hasGroupStack()) {
    app()->booted(static function () use ($registerAiCellRoutes): void {
        Route::middleware('api')->group(static function () use ($registerAiCellRoutes): void {
            $registerAiCellRoutes('root.');
        });
    });
}

<?php

declare(strict_types=1);

use FlexCrm\Modules\McpHub\Presentation\McpController;
use Illuminate\Support\Facades\Route;

Route::post('/mcp/v1', McpController::class)->name('mcp.base');
Route::post('/mcp/v1/readonly', McpController::class)->name('mcp.readonly');
Route::post('/mcp/v1/toolset/{modules}', McpController::class)->name('mcp.toolset');

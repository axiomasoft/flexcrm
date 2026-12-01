<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime;

use Illuminate\Routing\Router;

final class SheetRoutes
{
    public static function register(Router $router): void
    {
        $router->group(['prefix' => 'api/v1/sheets', 'middleware' => ['api', 'auth']], function (Router $router): void {
            $router->get('{node}/projection', [SheetController::class, 'projection'])->name('files.sheets.projection');
            $router->post('{node}/commands', [SheetController::class, 'commit'])->name('files.sheets.commands');
            $router->post('{node}/collab-token', [SheetController::class, 'token'])->name('files.sheets.collab-token');
        });
    }
}

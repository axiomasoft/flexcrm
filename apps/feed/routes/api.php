<?php

declare(strict_types=1);

use FlexCrm\Modules\Messenger\Presentation\Http\Erasure\{EraseSubjectWireController, ErasureController};
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;

$app = app();
$router = $app->make(Router::class);

$router->prefix('v1/erasure')->group(static function (Router $router): void {
    $router->post('requests', [ErasureController::class, 'submit']);
    $router->get('requests/{id}', [ErasureController::class, 'job'])->whereUuid('id');
    $router->get('receipts/{id}', [ErasureController::class, 'receipt'])->whereUuid('id');
});

// Wire stays outside Laravel's automatic /api prefix.
$action = EraseSubjectWireController::class.'@__invoke';
$router->getRoutes()->add((new Route(['POST'], ltrim(EraseSubjectWireController::PATH, '/'),
    ['uses' => $action, 'controller' => $action, 'middleware' => ['api']]))->setRouter($router)->setContainer($app));

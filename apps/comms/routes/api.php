<?php

declare(strict_types=1);

use FlexCrm\Modules\Audit\Presentation\Http\Webhooks\WebhookController;
use FlexCrm\Modules\Messenger\Presentation\Http\Erasure\{EraseSubjectWireController, ErasureController};
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;

$app = app();
$router = $app->make(Router::class);

$router->prefix('v1/webhooks')->group(static function (Router $router): void {
    $router->get('subscriptions', [WebhookController::class, 'subscriptions']);
    $router->post('subscriptions', [WebhookController::class, 'create']);
    $router->patch('subscriptions/{id}', [WebhookController::class, 'update'])->whereUuid('id');
    $router->delete('subscriptions/{id}', [WebhookController::class, 'delete'])->whereUuid('id');
    $router->post('subscriptions/{id}/rotate-secret', [WebhookController::class, 'rotate'])->whereUuid('id');
    $router->post('subscriptions/{id}/test', [WebhookController::class, 'test'])->whereUuid('id');
    $router->get('deliveries', [WebhookController::class, 'deliveries']);
    $router->get('deliveries/{id}', [WebhookController::class, 'delivery'])->whereUuid('id');
    $router->post('deliveries/{id}/replay', [WebhookController::class, 'replay'])->whereUuid('id');
});
$router->prefix('v1/erasure')->group(static function (Router $router): void {
    $router->post('requests', [ErasureController::class, 'submit']);
    $router->get('requests/{id}', [ErasureController::class, 'job'])->whereUuid('id');
    $router->get('receipts/{id}', [ErasureController::class, 'receipt'])->whereUuid('id');
});

// Wire stays outside Laravel's automatic /api prefix.
$action = EraseSubjectWireController::class.'@__invoke';
$router->getRoutes()->add((new Route(['POST'], ltrim(EraseSubjectWireController::PATH, '/'),
    ['uses' => $action, 'controller' => $action, 'middleware' => ['api']]))->setRouter($router)->setContainer($app));

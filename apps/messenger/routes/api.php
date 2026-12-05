<?php

declare(strict_types=1);

use FlexCrm\Modules\Messenger\Presentation\Wire\AppendStructuredBlocksWireController;
use FlexCrm\Modules\Messenger\Presentation\Wire\MessengerErasureWireController;
use FlexCrm\Modules\Notifications\Presentation\Wire\NotificationDispatchWireController;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;

$app = app();
$router = $app->make(Router::class);

// Wire endpoints stay outside Laravel's automatic /api prefix.
$purgeAction = MessengerErasureWireController::class.'@purgeSubject';
$router->getRoutes()->add((new Route(['POST'], ltrim(MessengerErasureWireController::PURGE_PATH, '/'),
    ['uses' => $purgeAction, 'controller' => $purgeAction, 'middleware' => ['api']]))->setRouter($router)->setContainer($app));

$statusAction = MessengerErasureWireController::class.'@getStatus';
$router->getRoutes()->add((new Route(['GET'], ltrim(MessengerErasureWireController::STATUS_PATH, '/'),
    ['uses' => $statusAction, 'controller' => $statusAction, 'middleware' => ['api']]))
    ->whereUuid('erasure_job_id')->setRouter($router)->setContainer($app));

$dispatchAction = NotificationDispatchWireController::class.'@__invoke';
$router->getRoutes()->add((new Route(['POST'], ltrim(NotificationDispatchWireController::PATH, '/'),
    ['uses' => $dispatchAction, 'controller' => $dispatchAction, 'middleware' => ['api']]))->setRouter($router)->setContainer($app));

$appendBlocksAction = AppendStructuredBlocksWireController::class.'@__invoke';
$router->getRoutes()->add((new Route(['POST'], ltrim(AppendStructuredBlocksWireController::PATH, '/'),
    ['uses' => $appendBlocksAction, 'controller' => $appendBlocksAction, 'middleware' => ['api']]))->setRouter($router)->setContainer($app));

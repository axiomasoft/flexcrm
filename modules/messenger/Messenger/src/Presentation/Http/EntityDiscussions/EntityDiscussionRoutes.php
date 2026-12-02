<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Presentation\Http\EntityDiscussions;

use FlexCrm\Modules\Messenger\Presentation\Http\Omnichannel\OmnichannelController;
use FlexCrm\Modules\Messenger\Presentation\Http\Omnichannel\OmnichannelWebhookController;
use FlexCrm\Modules\Messenger\Presentation\Http\RequireMessengerAccess;
use Illuminate\Routing\Router;
use FlexCrm\Modules\Messenger\Presentation\Http\Middleware\RequireOmnichannelWebhookEntitlement;
use FlexCrm\Modules\Messenger\Presentation\Http\Middleware\RequireMessengerTariff;

final class EntityDiscussionRoutes
{
    public static function register(Router $router): void
    {
        $router->group(['prefix' => 'api/v1/discussions', 'middleware' => ['api', RequireMessengerAccess::class, RequireMessengerTariff::class]], static function (Router $router): void {
            $router->get('search', [EntityDiscussionController::class, 'search']);
            $router->get('badges', [EntityDiscussionController::class, 'badges']);
            $router->get('{entityType}/{entityId}/messages', [EntityDiscussionController::class, 'index']);
            $router->post('{entityType}/{entityId}/messages', [EntityDiscussionController::class, 'store']);
            $router->post('{entityType}/{entityId}/subscribe', [EntityDiscussionController::class, 'subscribe']);
        });

        $router->group(['prefix' => 'internal/v1/comms', 'middleware' => ['api']], static function (Router $router): void {
            foreach (array_keys(EntityDiscussionWireController::OPERATIONS) as $path) {
                $router->post($path, EntityDiscussionWireController::class);
            }
        });

        $router->group(['prefix' => 'api/v1/comms/omnichannel', 'middleware' => ['api', RequireMessengerAccess::class, RequireMessengerTariff::class]], static function (Router $router): void {
            $router->post('{bindingId}/reply', [OmnichannelController::class, 'reply'])->whereUuid('bindingId');
            $router->post('{bindingId}/whisper', [OmnichannelController::class, 'whisper'])->whereUuid('bindingId');
        });
        $router->post('webhooks/omni/{provider}/{binding_key}', OmnichannelWebhookController::class)
            ->middleware(RequireOmnichannelWebhookEntitlement::class);
    }
}

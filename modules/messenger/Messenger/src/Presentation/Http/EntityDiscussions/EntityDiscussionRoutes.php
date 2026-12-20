<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Presentation\Http\EntityDiscussions;

use FlexCrm\Modules\Messenger\MessengerModuleManifest;
use FlexCrm\Modules\Messenger\Application\Queries\ListMessageTaskLinksQuery;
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
        foreach (['api/v1/discussions', 'api/v1/comms/discussions'] as $prefix) {
            $router->group(['prefix' => $prefix, 'middleware' => ['api', RequireMessengerAccess::class, RequireMessengerTariff::class]],
                static function (Router $router) use ($prefix): void {
                    $resolve = $router->post('resolve', [EntityDiscussionController::class, 'resolve']);
                    $status = $router->get('resolve-status/{operationId}', [EntityDiscussionController::class, 'resolveStatus'])->whereUuid('operationId');
                    $lookup = $router->get('{entityType}/{entityId}/messages/by-client-id', [EntityDiscussionController::class, 'sendOutcome']);
                    if ($prefix === 'api/v1/discussions') {
                        $resolve->name(MessengerModuleManifest::DISCUSSION_RESOLVE_OPERATION);
                        $status->name(MessengerModuleManifest::DISCUSSION_STATUS_OPERATION);
                        $lookup->name(MessengerModuleManifest::DISCUSSION_SEND_OUTCOME_OPERATION);
                        $attachments = '{entityType}/{entityId}/messages/{message}/attachments';
                        $router->post($attachments, [EntityDiscussionController::class, 'bindAttachment'])
                            ->whereUuid(['entityId', 'message'])->whereIn('entityType', ['task', 'deal', 'tenant_company'])
                            ->name(MessengerModuleManifest::ENTITY_ATTACHMENT_BIND);
                        $router->get($attachments.'/{attachment}', [EntityDiscussionController::class, 'readAttachment'])
                            ->whereUuid(['entityId', 'message', 'attachment'])->whereIn('entityType', ['task', 'deal', 'tenant_company'])
                            ->name(MessengerModuleManifest::ENTITY_ATTACHMENT_READ);
                        $router->get('search', [EntityDiscussionController::class, 'search']);
                        $router->get('badges', [EntityDiscussionController::class, 'badges']);
                        $router->post('{entityType}/{entityId}/subscribe', [EntityDiscussionController::class, 'subscribe']);
                    }
                    $links = $router->get('{entityType}/{entityId}/messages/{message}/task-links', [ListMessageTaskLinksQuery::class, 'discussion'])->whereUuid(['entityId', 'message'])->whereIn('entityType', ['task', 'deal', 'tenant_company']);
                    if ($prefix === 'api/v1/discussions') {
                        $links->name('discussions.messages.task_links');
                    }
                    $router->get('{entityType}/{entityId}/messages/search', [EntityDiscussionController::class, 'searchChannel'])->whereUuid('entityId');
                    $router->patch('{entityType}/{entityId}/messages/{message}', [EntityDiscussionController::class, 'edit'])->whereUuid(['entityId', 'message']);
                    $router->delete('{entityType}/{entityId}/messages/{message}', [EntityDiscussionController::class, 'remove'])->whereUuid(['entityId', 'message']);
                    $router->put('{entityType}/{entityId}/messages/{message}/reactions', [EntityDiscussionController::class, 'setReaction'])->whereUuid(['entityId', 'message']);
                    $router->get('{entityType}/{entityId}/messages', [EntityDiscussionController::class, 'index']);
                    $router->post('{entityType}/{entityId}/messages', [EntityDiscussionController::class, 'store']);
                    $router->put('{entityType}/{entityId}/watermark', [EntityDiscussionController::class, 'markRead']);
                    $router->post('{entityType}/{entityId}/typing/{state}', [EntityDiscussionController::class, 'typing'])
                        ->whereUuid('entityId')->whereIn('state', ['start', 'stop']);
                });
        }

        $router->post(MessengerModuleManifest::READ_MESSAGE_REFERENCE_PATH, EntityDiscussionWireController::class)->middleware('api')->name(MessengerModuleManifest::READ_MESSAGE_REFERENCE_OPERATION);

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

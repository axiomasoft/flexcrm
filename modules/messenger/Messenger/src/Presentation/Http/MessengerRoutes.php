<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Presentation\Http;

use FlexCrm\Modules\Messenger\MessengerModuleManifest;
use FlexCrm\Modules\Messenger\Application\Queries\ListMessageTaskLinksQuery;
use FlexCrm\Modules\Messenger\Presentation\Http\Controllers\AttachmentController;
use FlexCrm\Modules\Messenger\Presentation\Http\Controllers\ChannelController;
use FlexCrm\Modules\Messenger\Presentation\Http\Controllers\MessageController;
use FlexCrm\Modules\Messenger\Presentation\Http\EntityDiscussions\EntityDiscussionController;
use Illuminate\Routing\Router;
use FlexCrm\Modules\Messenger\Presentation\Http\Middleware\RequireMessengerTariff;

final class MessengerRoutes
{
    public static function register(Router $router): void
    {
        $router->group(['prefix' => 'api/v1/comms', 'middleware' => ['api', RequireMessengerAccess::class, RequireMessengerTariff::class]], static function (Router $router): void {
            $router->post('direct', [ChannelController::class, 'direct'])->name('comms.direct');
            $router->get('channels', [ChannelController::class, 'index'])->name('comms.channels.index');
            $router->post('channels', [ChannelController::class, 'store'])->name('comms.channels.store');
            $router->get('channels/{channel}/messages', [MessageController::class, 'index'])->whereUuid('channel')->name('comms.messages.index');
            $router->get('channels/{channel}/messages/by-client-id', [MessageController::class, 'sendOutcome'])->whereUuid('channel')->name(MessengerModuleManifest::CHANNEL_SEND_OUTCOME_OPERATION);
            $router->post('channels/{channel}/messages', [MessageController::class, 'store'])->whereUuid('channel')->name('comms.messages.store');
            $router->get('channels/{channel}/messages/{message}/task-links', [ListMessageTaskLinksQuery::class, 'channel'])->whereUuid(['channel', 'message'])->name('comms.messages.task_links');
            $router->get('channels/{channel}/messages/search', [MessageController::class, 'search'])->whereUuid('channel')->name('comms.messages.search');
            $router->patch('channels/{channel}/messages/{message}', [MessageController::class, 'edit'])->whereUuid(['channel', 'message'])->name('comms.messages.edit');
            $router->delete('channels/{channel}/messages/{message}', [MessageController::class, 'remove'])->whereUuid(['channel', 'message'])->name('comms.messages.remove');
            $router->put('channels/{channel}/messages/{message}/reactions', [MessageController::class, 'setReaction'])->whereUuid(['channel', 'message'])->name('comms.reactions.set');
            $router->get('channels/{channel}/members', [ChannelController::class, 'members'])->whereUuid('channel')->name('comms.members.index');
            $router->put('channels/{channel}/members/{member}', [ChannelController::class, 'changeMember'])->whereUuid(['channel', 'member'])->name('comms.members.change');
            $router->post('messages/{message}/reactions', [MessageController::class, 'reaction'])->whereUuid('message')->name('comms.reactions.store');
            $router->post('channels/{channel}/polls', [MessageController::class, 'poll'])->whereUuid('channel')->name('comms.polls.store');
            $router->post('channels/{channel}/typing/{state}', [EntityDiscussionController::class, 'typing'])
                ->whereUuid('channel')->whereIn('state', ['start', 'stop']);
            $router->put('channels/{channel}/watermark', [MessageController::class, 'markRead'])->whereUuid('channel')->name('comms.messages.read');
            $router->post('channels/{channel}/attachments', [AttachmentController::class, 'store'])->whereUuid('channel')->name('comms.attachments.store');
            $router->get('attachments/{attachment}', [AttachmentController::class, 'show'])->whereUuid('attachment')->name('comms.attachments.show');
        });
    }
}

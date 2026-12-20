<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Presentation\Http\EntityDiscussions;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Actions\EntityDiscussions\GetEntityDiscussionBadgesAction;
use FlexCrm\Modules\Messenger\Application\Actions\EntityDiscussions\SearchMessagesHandler;
use FlexCrm\Modules\Messenger\Application\Actions\EntityDiscussions\SubscribeToEntityDiscussionAction;
use FlexCrm\Modules\Messenger\Application\Actions\ResolveDiscussionAction;
use FlexCrm\Modules\Messenger\Application\Dtos\ResolveDiscussionInput;
use FlexCrm\Modules\Messenger\Application\Queries\{ReadChannelSendOutcomeQuery, ReadDiscussionResolveStatusQuery};
use FlexCrm\Modules\Messenger\Application\Services\EntityDiscussions\EntityDiscussionMessages;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Presentation\Http\Resources\MessageResource;
use FlexCrm\Modules\Notifications\Contracts\{RealtimeBroker, RealtimeChannelNames};
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use FlexCrm\Modules\Messenger\Application\Actions\BindEntityAttachmentAction;
use FlexCrm\Modules\Messenger\Application\Queries\ReadEntityAttachmentQuery;
use FlexCrm\Modules\Messenger\Presentation\Http\Requests\MessengerRequest;
use Symfony\Component\HttpFoundation\Response;

final readonly class EntityDiscussionController
{
    public function resolve(Request $request, ResolveDiscussionAction $action): JsonResponse
    {
        $data = $request->validate([
            'subject' => 'required|array:type,id', 'subject.type' => 'required|string|max:64', 'subject.id' => 'required|uuid',
        ]);
        $input = new ResolveDiscussionInput(['type' => $data['subject']['type'], 'id' => strtolower($data['subject']['id'])]);

        return new JsonResponse($action->execute($this->access($request), $input, $request->header('X-Entity-Cap')),
            headers: ['Cache-Control' => 'no-store']);
    }

    public function resolveStatus(Request $request, string $operationId, ReadDiscussionResolveStatusQuery $query): never
    {
        $query->execute($this->access($request), $operationId);
    }

    public function index(Request $request, string $entityType, string $entityId, EntityDiscussionMessages $messages): JsonResponse
    {
        $data = $request->validate(['cursor' => 'nullable|string|max:2048']);
        $access = $this->access($request);
        $access->require('messenger.channel.read');
        $page = $messages->list($access, $this->entity($entityType, $entityId), $data['cursor'] ?? null,
            $request->header('X-Entity-Cap'), $request->header('X-Discussion-Channel'), $entityType === 'tenant_company');
        foreach ($page['items'] as &$item) {
            if ($item['sender_id'] !== $access->actorId || ($item['sender_type'] ?? 'user') !== 'user') {
                unset($item['client_message_id']);
            }
        }
        unset($item);

        return new JsonResponse($page, headers: ['Cache-Control' => 'no-store']);
    }

    public function searchChannel(Request $request, string $entityType, string $entityId, EntityDiscussionMessages $messages): JsonResponse
    {
        $data = $request->validate(['q' => 'required|string|max:256', 'cursor' => 'sometimes|string|max:512']);
        $result = $messages->search($this->access($request), $this->entity($entityType, $entityId), $data['q'], $data['cursor'] ?? null,
            $request->header('X-Entity-Cap'), $request->header('X-Discussion-Channel'), $entityType === 'tenant_company');

        return new JsonResponse($result, headers: ['Cache-Control' => 'no-store']);
    }

    public function edit(Request $request, string $entityType, string $entityId, string $message, EntityDiscussionMessages $messages): JsonResponse
    {
        $data = $request->validate(['body' => 'required|string|max:4000', 'revision' => 'required|integer|min:1']);

        return new JsonResponse($messages->edit($this->access($request), $this->entity($entityType, $entityId), strtolower($message),
            $data['body'], (int) $data['revision'], $request->header('X-Entity-Cap'), $request->header('X-Discussion-Channel'),
            $entityType === 'tenant_company'), headers: ['Cache-Control' => 'no-store']);
    }

    public function remove(Request $request, string $entityType, string $entityId, string $message, EntityDiscussionMessages $messages): Response
    {
        $data = $request->validate(['revision' => 'required|integer|min:1']);
        $messages->remove($this->access($request), $this->entity($entityType, $entityId), strtolower($message), (int) $data['revision'],
            $request->header('X-Entity-Cap'), $request->header('X-Discussion-Channel'), $entityType === 'tenant_company');

        return new Response(status: 204);
    }

    public function setReaction(Request $request, string $entityType, string $entityId, string $message, EntityDiscussionMessages $messages): JsonResponse
    {
        $data = $request->validate(['emoji' => 'required|string|max:16', 'present' => 'required|boolean', 'operation_id' => 'required|uuid']);
        return new JsonResponse($messages->setReaction($this->access($request), $this->entity($entityType, $entityId), strtolower($message),
            $data['emoji'], (bool) $data['present'], strtolower($data['operation_id']), $request->header('X-Entity-Cap'),
            $request->header('X-Discussion-Channel'), $entityType === 'tenant_company'), headers: ['Cache-Control' => 'no-store']);
    }

    public function store(Request $request, string $entityType, string $entityId, EntityDiscussionMessages $messages): JsonResponse
    {
        $data = $request->validate([
            'body' => 'required|string|max:4000', 'client_message_id' => 'required|uuid', 'reply_to_id' => 'sometimes|uuid',
        ]);

        $access = $this->access($request);
        $access->require('messenger.channel.read');
        $access->require('messenger.message.post_internal');

        return new JsonResponse($messages->send($access, $this->entity($entityType, $entityId),
            $data['body'], strtolower($data['client_message_id']), $request->header('X-Entity-Cap'),
            $request->header('X-Discussion-Channel'), isset($data['reply_to_id']) ? strtolower($data['reply_to_id']) : null,
            $entityType === 'tenant_company'),
            201, ['Cache-Control' => 'no-store']);
    }

    public function sendOutcome(Request $request, string $entityType, string $entityId, ReadChannelSendOutcomeQuery $query): JsonResponse
    {
        $data = $request->validate(['client_message_id' => 'required|uuid']);
        $result = $query->execute($this->access($request), $this->entity($entityType, $entityId), strtolower($data['client_message_id']),
            $request->header('X-Entity-Cap'), $request->header('X-Discussion-Channel'), $entityType === 'tenant_company');

        return (new MessageResource($result))->response()->header('Cache-Control', 'no-store');
    }

    public function markRead(Request $request, string $entityType, string $entityId, EntityDiscussionMessages $messages): Response
    {
        $data = $request->validate(['message_id' => 'required|uuid']);
        $access = $this->access($request);
        $access->require('messenger.channel.read');
        $messages->markRead($access, $this->entity($entityType, $entityId), strtolower($data['message_id']),
            $request->header('X-Entity-Cap'), $request->header('X-Discussion-Channel'), $entityType === 'tenant_company');

        return new Response(status: 204);
    }

    public function typing(Request $request, ResolveDiscussionAction $resolve, RealtimeChannelNames $names, RealtimeBroker $broker): Response
    {
        $access = $this->access($request);
        $access->require('messenger.message.post_internal');
        $input = new ResolveDiscussionInput([
            'type' => $request->route('entityType') ?? 'channel',
            'id' => strtolower($request->route('entityId') ?? $request->route('channel')),
        ]);
        $channel = $resolve->execute($access, $input, $request->header('X-Entity-Cap'));
        if ($channel['mode'] !== 'write' || $channel['channelId'] !== $request->header('X-Discussion-Channel')) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.channel_access_denied', 'Channel access denied.');
        }

        // Typing is an expiring Reverb notice. The explicit owner has already released its database locks.
        $start = $request->route('state') === 'start';
        $event = $start ? 'chatom.typing.started' : 'chatom.typing.stopped';
        $space = $channel['space'] === 'messenger' ? 'msg' : 'ent';
        $destination = 'private-'.$names->versioned($access->scope->accountId, $space, $channel['channelId'], $channel['accessEpoch']);
        $broker->publish([$destination], $event, [
            'specversion' => '1.0', 'id' => UuidV7::generate(), 'type' => $event, 'source' => 'urn:flexcrm:messenger',
            'time' => now()->toAtomString(), 'datacontenttype' => 'application/json',
            'dataschema' => 'urn:chatom:event:'.$event.':1', 'chatomspace' => $channel['space'], 'chatomorigin' => 'human',
            'data' => [
                'actor' => ['type' => 'user', 'id' => $access->actorId], 'channel_id' => $channel['channelId'],
                ...($start ? ['ttl_seconds' => 5] : []),
            ],
        ]);

        return new Response(status: 204);
    }

    public function subscribe(Request $request, string $entityType, string $entityId, SubscribeToEntityDiscussionAction $action): Response
    {
        $action->handle($this->access($request), new EntityReference($entityType, $entityId), $request->header('X-Entity-Cap'));

        return new Response(status: 204);
    }

    public function search(Request $request, SearchMessagesHandler $action): JsonResponse
    {
        $data = $request->validate(['q' => 'required|string|max:256', 'limit' => 'sometimes|integer|min:1|max:200']);

        return new JsonResponse(['items' => $action->handle($this->access($request), $data['q'], (int) ($data['limit'] ?? 20))]);
    }

    public function badges(Request $request, GetEntityDiscussionBadgesAction $action): JsonResponse
    {
        return new JsonResponse(['items' => $action->handle($this->access($request))]);
    }

    private function entity(string $type, string $id): EntityReference
    {
        return new EntityReference($type === 'tenant_company' ? 'company' : $type, strtolower($id));
    }

    private function access(Request $request): MessengerAccess
    {
        return $request->attributes->get(MessengerAccess::class);
    }

    public function bindAttachment(Request $request, string $entityType, string $entityId, string $message, BindEntityAttachmentAction $action): JsonResponse
    {
        $id = $action->execute($this->access($request), $this->entity($entityType, $entityId), strtolower($message),
            MessengerRequest::reference($request, true), $request->header('X-Entity-Cap'), $request->header('X-Discussion-Channel'),
            $entityType === 'tenant_company');

        return new JsonResponse(['id' => $id], 201, ['Cache-Control' => 'private, no-store']);
    }

    public function readAttachment(Request $request, string $entityType, string $entityId, string $message, string $attachment, ReadEntityAttachmentQuery $query): JsonResponse
    {
        $view = $query->execute($this->access($request), $this->entity($entityType, $entityId), strtolower($message),
            strtolower($attachment), $request->header('X-Entity-Cap'), $request->header('X-Discussion-Channel'),
            $entityType === 'tenant_company');

        return new JsonResponse($view, headers: ['Cache-Control' => 'private, no-store']);
    }
}

<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Presentation\Http\EntityDiscussions;

use FlexCrm\Modules\Messenger\Application\Actions\EntityDiscussions\GetEntityDiscussionBadgesAction;
use FlexCrm\Modules\Messenger\Application\Actions\EntityDiscussions\SearchMessagesHandler;
use FlexCrm\Modules\Messenger\Application\Actions\EntityDiscussions\SubscribeToEntityDiscussionAction;
use FlexCrm\Modules\Messenger\Application\Services\EntityDiscussions\EntityDiscussionMessages;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class EntityDiscussionController
{
    public function index(Request $request, string $entityType, string $entityId, EntityDiscussionMessages $messages): JsonResponse
    {
        $data = $request->validate(['cursor' => 'nullable|string|max:2048']);

        return new JsonResponse($messages->list($this->access($request), new EntityReference($entityType, $entityId),
            $data['cursor'] ?? null, $request->header('X-Entity-Cap')));
    }

    public function store(Request $request, string $entityType, string $entityId, EntityDiscussionMessages $messages): JsonResponse
    {
        $data = $request->validate(['body' => 'required|string|max:4000', 'client_message_id' => 'required|uuid']);

        return new JsonResponse($messages->send($this->access($request), new EntityReference($entityType, $entityId),
            $data['body'], $data['client_message_id'], $request->header('X-Entity-Cap')), 201);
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

    private function access(Request $request): MessengerAccess
    {
        return $request->attributes->get(MessengerAccess::class);
    }
}

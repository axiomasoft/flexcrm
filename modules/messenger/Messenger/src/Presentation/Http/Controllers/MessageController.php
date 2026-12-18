<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Presentation\Http\Controllers;

use FlexCrm\Modules\Messenger\Application\Queries\{ReadChannelSendOutcomeQuery, SearchChannelMessagesQuery};
use FlexCrm\Modules\Messenger\Application\Actions\{EditChannelMessageAction, RemoveChannelMessageAction, SetChannelMessageReactionAction};
use FlexCrm\Modules\Messenger\Application\Services\MessengerMessages;
use FlexCrm\Modules\Messenger\Presentation\Http\Requests\MessengerRequest;
use FlexCrm\Modules\Messenger\Presentation\Http\Resources\MessageResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

final readonly class MessageController
{
    public function __construct(private MessengerMessages $messages) {}

    public function index(MessengerRequest $request, string $channel): AnonymousResourceCollection
    {
        $result = $this->messages->list($request->access(), strtolower($channel), $request->validated('cursor'));

        return MessageResource::collection($result['items'])->additional(['next_cursor' => $result['next_cursor']]);
    }

    public function store(MessengerRequest $request, string $channel): JsonResponse
    {
        $extra = validator($request->all(), ['reply_to_id' => 'sometimes|uuid'])->validate();
        $message = $this->messages->send(
            $request->access(), strtolower($channel), $request->validated('body'), $request->validated('client_message_id'),
            isset($extra['reply_to_id']) ? strtolower($extra['reply_to_id']) : null,
        );

        return (new MessageResource($message))->response()->setStatusCode(201)->header('Cache-Control', 'no-store');
    }

    public function sendOutcome(Request $request, string $channel, ReadChannelSendOutcomeQuery $query): JsonResponse
    {
        $data = $request->validate(['client_message_id' => 'required|string|max:128']);
        $result = $query->execute($request->attributes->get(MessengerAccess::class), strtolower($channel), $data['client_message_id']);

        return (new MessageResource($result))->response()->header('Cache-Control', 'no-store');
    }

    public function search(MessengerRequest $request, string $channel, SearchChannelMessagesQuery $query): AnonymousResourceCollection
    {
        $result = $query->execute($request->access(), strtolower($channel), $request->validated('q'), $request->validated('cursor'));
        return MessageResource::collection($result['items'])->additional(['next_cursor' => $result['next_cursor']]);
    }

    public function edit(MessengerRequest $request, string $channel, string $message, EditChannelMessageAction $action): JsonResponse
    {
        return (new MessageResource($action->execute($request->access(), strtolower($channel), strtolower($message),
            $request->validated('body'), (int) $request->validated('revision'))))->response()->header('Cache-Control', 'no-store');
    }

    public function remove(MessengerRequest $request, string $channel, string $message, RemoveChannelMessageAction $action): Response
    {
        $action->execute($request->access(), strtolower($channel), strtolower($message), (int) $request->validated('revision'));
        return response()->noContent();
    }

    public function setReaction(MessengerRequest $request, string $channel, string $message, SetChannelMessageReactionAction $action): JsonResponse
    {
        return (new MessageResource($action->execute($request->access(), strtolower($channel), strtolower($message),
            $request->validated('emoji'), (bool) $request->validated('present'), strtolower($request->validated('operation_id')))))
            ->response()->header('Cache-Control', 'no-store');
    }

    public function reaction(MessengerRequest $request, string $message): Response
    {
        $this->messages->react($request->access(), strtolower($message), $request->validated('emoji'));

        return response()->noContent();
    }

    public function poll(MessengerRequest $request, string $channel): JsonResponse
    {
        $message = $this->messages->poll(
            $request->access(), strtolower($channel), $request->validated('question'),
            $request->validated('options'), $request->validated('client_message_id'),
        );

        return (new MessageResource($message))->response()->setStatusCode(201);
    }

    public function markRead(MessengerRequest $request, string $channel): Response
    {
        $this->messages->markRead($request->access(), strtolower($channel), strtolower($request->validated('message_id')));

        return response()->noContent();
    }
}

<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Presentation\Http\Controllers;

use FlexCrm\Modules\Messenger\Application\Actions\{OpenDirectChannelHandler, ChangeChannelMembershipAction};
use FlexCrm\Modules\Messenger\Application\Queries\ListChannelMembersQuery;
use Illuminate\Http\Response;
use FlexCrm\Modules\Messenger\Application\Services\MessengerChannels;
use FlexCrm\Modules\Messenger\Presentation\Http\Requests\MessengerRequest;
use FlexCrm\Modules\Messenger\Presentation\Http\Resources\ChannelResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final readonly class ChannelController
{
    public function __construct(private MessengerChannels $channels, private OpenDirectChannelHandler $direct) {}

    public function index(MessengerRequest $request): AnonymousResourceCollection
    {
        return ChannelResource::collection($this->channels->list($request->access(), $request->validated('after')));
    }

    public function store(MessengerRequest $request): JsonResponse
    {
        $channel = $this->channels->create($request->access(), $request->validated('type'), $request->validated('title'));

        return (new ChannelResource($channel))->response()->setStatusCode(201);
    }

    public function members(MessengerRequest $request, string $channel, ListChannelMembersQuery $query): JsonResponse
    {
        return new JsonResponse(['items' => $query->execute($request->access(), strtolower($channel))], headers: ['Cache-Control' => 'no-store']);
    }

    public function changeMember(MessengerRequest $request, string $channel, string $member, ChangeChannelMembershipAction $action): Response
    {
        $action->execute($request->access(), strtolower($channel), strtolower($member), $request->validated('role'), (bool) $request->validated('history_visible'));
        return response()->noContent();
    }

    public function direct(MessengerRequest $request): ChannelResource
    {
        return new ChannelResource($this->direct->handle($request->access(), strtolower($request->validated('recipient_id'))));
    }
}

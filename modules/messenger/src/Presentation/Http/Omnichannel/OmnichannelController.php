<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Presentation\Http\Omnichannel;

use FlexCrm\Modules\Messenger\Application\Actions\Omnichannel\SendOmnichannelReplyAction;
use FlexCrm\Modules\Messenger\Application\Actions\Omnichannel\SendOmnichannelWhisperAction;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final readonly class OmnichannelController
{
    public function reply(Request $request, string $bindingId, SendOmnichannelReplyAction $action): JsonResponse
    {
        $data = $this->validate($request);

        return new JsonResponse($action->handle($request->attributes->get(MessengerAccess::class), $bindingId, $data['body'], $data['client_message_id']), 201);
    }

    public function whisper(Request $request, string $bindingId, SendOmnichannelWhisperAction $action): JsonResponse
    {
        $data = $this->validate($request);

        return new JsonResponse($action->handle($request->attributes->get(MessengerAccess::class), $bindingId, $data['body'], $data['client_message_id']), 201);
    }

    private function validate(Request $request): array
    {
        return $request->validate([
            'body' => 'required|string|max:4000',
            'client_message_id' => 'required|uuid',
            'private' => 'missing',
            'message_kind' => 'missing',
            'visibility' => 'missing',
            'metadata' => 'missing',
            'egress_eligible' => 'missing',
        ]);
    }
}

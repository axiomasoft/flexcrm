<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Services\Omnichannel;

use DateTimeImmutable;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Application\Ports\Omnichannel\OmnichannelMessages;
use FlexCrm\Modules\Messenger\Application\Ports\SpaceChatGateway;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Domain\MessengerProblem;
use FlexCrm\Modules\Messenger\Domain\Omnichannel\OmnichannelMessageKind;

final readonly class WriteOmnichannelMessage
{
    public function __construct(
        private MessengerTransaction $transactions,
        private OmnichannelMessages $messages,
        private SpaceChatGateway $chat,
    ) {}

    public function handle(MessengerAccess $access, string $bindingId, string $body, string $clientId, OmnichannelMessageKind $kind): array
    {
        if (!in_array($kind, [OmnichannelMessageKind::ExternalReply, OmnichannelMessageKind::InternalWhisper], true)) {
            throw new MessengerProblem(422, 'validation_failed');
        }
        $access->require($kind === OmnichannelMessageKind::InternalWhisper ? 'comms.omnichannel.whisper' : 'comms.omnichannel.reply');

        return $this->transactions->run($access->scope, function () use ($access, $bindingId, $body, $clientId, $kind): array {
            $binding = $this->messages->findBinding($access->companyId, $bindingId);
            if ($binding === null) {
                throw new MessengerProblem(404, 'omnichannel_binding_not_found');
            }
            if (!in_array($binding->status, ['open', 'pending'], true)) {
                throw new MessengerProblem(409, 'omnichannel_binding_closed');
            }
            if ($kind->canEgress() && $binding->provider === 'whatsapp'
                && ($binding->customer_service_window_expires_at === null
                    || new DateTimeImmutable($binding->customer_service_window_expires_at) <= new DateTimeImmutable('+10 seconds'))) {
                throw new MessengerProblem(422, 'whatsapp_window_closed');
            }
            $metadata = $kind->metadata();
            $message = $this->chat->sendToSpace('omnichannel', $access->actorId, $binding->chatom_channel_id, $body, $clientId, $metadata);
            // A client ID replay can resolve to a previously persisted message from the other endpoint.
            if (($message['metadata']['message_kind'] ?? null) !== $kind->value
                || ($message['metadata']['visibility'] ?? null) !== $kind->visibility()
                || ($message['metadata']['egress_eligible'] ?? null) !== $kind->canEgress()
                || ($message['metadata']['content']['kind'] ?? null) !== $metadata['content']['kind']) {
                throw new MessengerProblem(409, 'omnichannel_message_kind_conflict');
            }
            $this->messages->project($access->companyId, $message, $kind);
            if ($kind === OmnichannelMessageKind::ExternalReply) {
                $this->messages->queueReply($access->companyId, $binding, $message);
            }

            return $message;
        });
    }
}

<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Actions\Omnichannel;

use FlexCrm\Modules\Messenger\Application\Services\Omnichannel\WriteOmnichannelMessage;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\Domain\Omnichannel\OmnichannelMessageKind;

final readonly class SendOmnichannelWhisperAction
{
    public function __construct(private WriteOmnichannelMessage $messages) {}

    public function handle(MessengerAccess $access, string $binding, string $body, string $clientId): array
    {
        $access->require('comms.omnichannel.whisper');

        return $this->messages->handle($access, $binding, $body, $clientId, OmnichannelMessageKind::InternalWhisper);
    }
}

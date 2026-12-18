<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Actions;

use FlexCrm\Modules\Messenger\Application\Services\MessengerMessages;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

final readonly class SetChannelMessageReactionAction
{
    public function __construct(private MessengerMessages $messages) {}

    #[\NoDiscard]
    public function execute(MessengerAccess $access, string $channel, string $message, string $emoji, bool $present, string $operationId): array
    {
        return $this->messages->setReaction($access, $channel, $message, $emoji, $present, $operationId);
    }
}

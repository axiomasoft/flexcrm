<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Actions;

use FlexCrm\Modules\Messenger\Application\Services\MessengerMessages;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

final readonly class EditChannelMessageAction
{
    public function __construct(private MessengerMessages $messages) {}

    #[\NoDiscard]
    public function execute(MessengerAccess $access, string $channel, string $message, string $body, int $revision): array
    {
        return $this->messages->edit($access, $channel, $message, $body, $revision);
    }
}

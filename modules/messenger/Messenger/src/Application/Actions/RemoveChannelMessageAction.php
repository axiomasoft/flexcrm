<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Actions;

use FlexCrm\Modules\Messenger\Application\Services\MessengerMessages;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

final readonly class RemoveChannelMessageAction
{
    public function __construct(private MessengerMessages $messages) {}

    public function execute(MessengerAccess $access, string $channel, string $message, int $revision): void
    {
        $this->messages->remove($access, $channel, $message, $revision);
    }
}

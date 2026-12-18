<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Queries;

use FlexCrm\Modules\Messenger\Application\Services\MessengerMessages;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

final readonly class ListChannelMembersQuery
{
    public function __construct(private MessengerMessages $messages) {}

    #[\NoDiscard]
    public function execute(MessengerAccess $access, string $channel): array
    {
        return $this->messages->members($access, $channel);
    }
}

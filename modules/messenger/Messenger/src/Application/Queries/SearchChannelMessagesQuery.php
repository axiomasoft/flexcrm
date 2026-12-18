<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Queries;

use FlexCrm\Modules\Messenger\Application\Services\MessengerMessages;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

final readonly class SearchChannelMessagesQuery
{
    public function __construct(private MessengerMessages $messages) {}

    #[\NoDiscard]
    public function execute(MessengerAccess $access, string $channel, string $query, ?string $cursor): array
    {
        return $this->messages->search($access, $channel, $query, $cursor);
    }
}

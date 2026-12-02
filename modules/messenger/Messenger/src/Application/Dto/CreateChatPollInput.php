<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Dto;


final readonly class CreateChatPollInput
{
    /**
     * @param list<string> $options
     */
    public function __construct(
        public string $channelId,
        public string $question,
        public array $options,
        public string $clientMessageId,
    ) {}
}

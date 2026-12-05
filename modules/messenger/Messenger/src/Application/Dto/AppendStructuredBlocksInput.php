<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Dto;


final readonly class AppendStructuredBlocksInput
{
    /**
     * @param list<string> $blocksJson
     */
    public function __construct(
        public string $channelId,
        public string $clientMessageId,
        public array $blocksJson,
        public string $space = 'default',
        public ?string $runId = null,
    ) {}
}

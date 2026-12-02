<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Dto;


final readonly class ToggleMessageReactionOutput
{
    public function __construct(
        public string $messageId,
        public string $emoji,
        public bool $active,
    ) {}
}

<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Dto;


final readonly class PostWhisperNoteInput
{
    public function __construct(
        public string $bindingId,
        public string $body,
        public string $clientMessageId,
    ) {}
}

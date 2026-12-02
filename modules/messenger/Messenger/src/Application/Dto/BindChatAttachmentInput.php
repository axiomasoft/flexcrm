<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Dto;


final readonly class BindChatAttachmentInput
{
    public function __construct(
        public string $messageId,
        public string $uploadId,
        public string $pointer,
        public bool $isVoice = false,
    ) {}
}

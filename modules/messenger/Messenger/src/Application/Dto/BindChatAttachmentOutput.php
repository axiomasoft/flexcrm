<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Dto;


final readonly class BindChatAttachmentOutput
{
    public function __construct(
        public string $attachmentId,
        public string $messageId,
        public string $scanState,
    ) {}
}

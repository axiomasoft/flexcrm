<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Dto;


final readonly class SendExternalOmnichannelReplyOutput
{
    public function __construct(
        public string $messageId,
        public string $messageVisibility,
        public bool $egressQueued,
    ) {}
}

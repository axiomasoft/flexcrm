<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Dto;


final readonly class AcknowledgeAnnouncementInput
{
    public function __construct(
        public string $postId,
    ) {}
}

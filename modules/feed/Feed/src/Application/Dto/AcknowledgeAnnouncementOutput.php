<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Dto;


final readonly class AcknowledgeAnnouncementOutput
{
    public function __construct(
        public string $postId,
        public string $acknowledgedAt,
        public bool $newlyAcknowledged,
    ) {}
}

<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Dto;


final readonly class GetAnnouncementAckReportInput
{
    public function __construct(
        public string $postId,
        public ?string $cursor = null,
    ) {}
}

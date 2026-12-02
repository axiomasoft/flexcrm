<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Dto;


final readonly class PublishCompanyAnnouncementOutput
{
    public function __construct(
        public string $postId,
        public int $targetCount,
        public string $publishedAt,
    ) {}
}

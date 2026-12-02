<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Dto;


final readonly class FeedPostSummaryDto
{
    public function __construct(
        public string $postId,
        public string $kind,
        public string $bodyPreview,
        public string $authorUserId,
        public string $publishedAt,
        public bool $requiresAck = false,
    ) {}
}

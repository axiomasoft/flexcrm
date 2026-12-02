<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Dto;


final readonly class PublishCompanyAnnouncementInput
{
    /**
     * @param list<string> $targetUserIds
     */
    public function __construct(
        public string $body,
        public bool $requiresAck = true,
        public array $targetUserIds = [],
    ) {}
}

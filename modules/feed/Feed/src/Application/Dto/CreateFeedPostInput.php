<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Dto;


final readonly class CreateFeedPostInput
{
    /**
     * @param list<string> $mentionedUserIds
     * @param list<string> $attachmentIds
     */
    public function __construct(
        public string $body,
        public ?string $groupId = null,
        public array $mentionedUserIds = [],
        public array $attachmentIds = [],
    ) {}
}

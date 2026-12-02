<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Dto;


final readonly class CreateFeedPollInput
{
    /**
     * @param list<string> $options
     */
    public function __construct(
        public string $question,
        public array $options,
        public bool $isAnonymous = false,
        public ?string $groupId = null,
    ) {}
}

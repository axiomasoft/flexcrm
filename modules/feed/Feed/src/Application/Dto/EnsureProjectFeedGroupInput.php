<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Dto;


final readonly class EnsureProjectFeedGroupInput
{
    /**
     * @param list<string> $initialMemberIds
     */
    public function __construct(
        public string $projectId,
        public string $name,
        public array $initialMemberIds = [],
    ) {}
}

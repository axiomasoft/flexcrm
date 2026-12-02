<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Dto;


final readonly class EnsureProjectFeedGroupOutput
{
    public function __construct(
        public string $groupId,
        public string $projectId,
        public bool $created,
    ) {}
}

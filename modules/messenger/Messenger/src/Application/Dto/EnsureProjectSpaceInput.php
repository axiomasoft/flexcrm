<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Dto;


final readonly class EnsureProjectSpaceInput
{
    /**
     * @param list<string> $memberUserIds
     */
    public function __construct(
        public string $projectId,
        public string $title,
        public array $memberUserIds = [],
    ) {}
}

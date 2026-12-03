<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Actions;

final readonly class CreateProjectFromTemplateOutput
{
    /**
     * @param array<string, string> $principalGroupUrns
     */
    public function __construct(
        public string $projectId,
        public string $code,
        public string $title,
        public string $kind,
        public string $visibility,
        public string $status,
        public string $driveId,
        public string $chatSpaceId,
        public string $feedGroupId,
        public string $provisioningState,
        public int $aclEpoch,
        public int $version,
        public array $principalGroupUrns,
    ) {}
}

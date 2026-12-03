<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Queries;

final readonly class GetProjectOutput
{
    /**
     * @param array<string, string> $principalGroupUrns
     * @param list<string> $actorPrincipalUrns
     * @param list<array<string, string|bool|null>> $visibleEntityLinks
     * @param array<string, bool> $features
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
        public string $ownerUserId,
        public string $effectiveProjectRole,
        public array $principalGroupUrns,
        public array $actorPrincipalUrns,
        public array $visibleEntityLinks,
        public array $features = [],
    ) {}
}

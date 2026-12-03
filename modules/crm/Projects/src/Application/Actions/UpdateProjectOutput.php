<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Actions;

final readonly class UpdateProjectOutput
{
    public function __construct(
        public string $projectId,
        public string $title,
        public string $visibility,
        public string $status,
        public int $aclEpoch,
        public int $version,
    ) {}
}

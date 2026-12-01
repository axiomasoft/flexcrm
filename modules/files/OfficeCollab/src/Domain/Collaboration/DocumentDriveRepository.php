<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Domain\Collaboration;

interface DocumentDriveRepository
{
    public function driveForNode(string $company, string $node): ?string;

    public function commandBelongsTo(
        string $company,
        string $command,
        string $node,
        int $generation,
        string $subject,
        string $subjectType,
    ): bool;
}

<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

final readonly class DriveContext
{
    /** @param list<string> $nodeIds */
    public function __construct(
        public ?string $tenantId,
        public string $driveId,
        public array $nodeIds,
        public string $operation,
    ) {}
}

<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

interface NodeDeletionGuard
{
    public function assertCanDelete(DriveContext $context): void;
}

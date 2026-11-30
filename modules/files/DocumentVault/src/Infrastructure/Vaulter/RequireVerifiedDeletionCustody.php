<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use Vaulter\Drive\Contracts\Deletion\DriveContext;
use Vaulter\Drive\Contracts\Deletion\NodeDeletionGuard;
use Vaulter\Drive\Exceptions\Nodes\NodeDeletionBlockedException;

final class RequireVerifiedDeletionCustody implements NodeDeletionGuard
{
    public function assertCanDelete(DriveContext $context): void
    {
        throw NodeDeletionBlockedException::forOperation($context->operation, 'legal_hold_custody_unavailable');
    }
}

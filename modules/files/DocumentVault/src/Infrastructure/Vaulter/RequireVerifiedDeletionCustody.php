<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

final class RequireVerifiedDeletionCustody implements NodeDeletionGuard
{
    public function assertCanDelete(DriveContext $context): void
    {
        throw NodeDeletionBlockedException::forOperation($context->operation, 'legal_hold_custody_unavailable');
    }
}

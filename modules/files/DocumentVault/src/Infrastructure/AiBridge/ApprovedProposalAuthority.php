<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\AiBridge;

use Vaulter\Ai\Core\Data\CallContext;

interface ApprovedProposalAuthority
{
    /** Derive a fresh proposal/target-bound context constrained to both live roles and both ACLs. */
    public function intersect(string $tenantId, string $proposalId): ?CallContext;
}

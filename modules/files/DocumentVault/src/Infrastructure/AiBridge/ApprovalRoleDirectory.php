<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\AiBridge;

use Vaulter\Ai\Core\Data\StoredProposal;

interface ApprovalRoleDirectory
{
    /** Verify the stored approval proof, then reload both recorded roles and epochs. */
    public function approvedRoles(StoredProposal $proposal): ?ApprovalRoles;
}

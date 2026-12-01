<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\AiBridge;

use Vaulter\Ai\Core\Contracts\ApprovedCommandContextResolver as VendorResolver;
use Vaulter\Ai\Core\Data\CallContext;

final readonly class ApprovedCommandContextResolver implements VendorResolver
{
    public function __construct(private ApprovedProposalAuthority $approvals, private OfficeExecutionScope $scope) {}

    public function resolve(string $tenantId, string $proposalId): ?CallContext
    {
        $principal = $this->scope->current();
        if ($principal->context->tenantId !== $tenantId) {
            return null;
        }
        $context = $this->approvals->intersect($tenantId, $proposalId);

        return $context === $principal->context ? $context : null;
    }
}

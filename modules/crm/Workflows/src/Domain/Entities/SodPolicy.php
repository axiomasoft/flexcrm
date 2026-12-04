<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\Entities;

/**
 * Segregation of Duties policy (`workflows.sod_policies`).
 */
final readonly class SodPolicy
{
    public function __construct(
        public string $id,
        public string $companyId,
        public string $policyCode,
        public bool $forbidSelfApproval = true,
        public bool $expandOooChain = true,
        public int $maxOooChainDepth = 3,
        public bool $isEnforced = true,
    ) {}
}

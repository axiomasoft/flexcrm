<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Contracts;

enum ToolRisk: string
{
    case Read = 'read';
    case ComputeMetered = 'compute_metered';
    case MutateReversible = 'mutate_reversible';
    case MutateIrreversible = 'mutate_irreversible';
    case ExternalEgress = 'external_egress';

    public function crossesTrustBoundary(): bool
    {
        return $this === self::MutateIrreversible || $this === self::ExternalEgress;
    }
}

<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Contracts;

enum ToolRiskClass: string
{
    case Read = 'read';
    case ComputeMetered = 'compute_metered';
    case MutateReversible = 'mutate_reversible';
    case MutateIrreversible = 'mutate_irreversible';
    case ExternalEgress = 'external_egress';
}

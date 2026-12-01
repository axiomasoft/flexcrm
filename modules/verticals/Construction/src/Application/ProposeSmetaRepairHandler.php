<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application;

use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireError;
use FlexCrm\Verticals\Construction\Domain\Smeta\SmetaRepairPlanBuilder;
use FlexCrm\Verticals\Construction\Infrastructure\Smeta\AiGatewaySmetaWireClient;

final readonly class ProposeSmetaRepairHandler
{
    public function __construct(private SmetaRepairPlanBuilder $plans, private AiGatewaySmetaWireClient $ai) {}

    public function execute(WireContext $context, string $operationId, string $estimateId, string $workbookId,
        string $revision, array $verifiedCorrections): array
    {
        $preview = $this->ai->propose($context, $operationId, $this->plans->build($estimateId, $workbookId, $revision, $verifiedCorrections));
        if (($preview['requires_hitl_approval'] ?? null) !== true || ($preview['base_revision'] ?? null) !== $revision
            || !is_string($preview['preview_id'] ?? null)) {
            throw new WireError('worktree_unconfirmed', 503, 'The repair preview could not be confirmed.', true);
        }
        return $preview;
    }
}

<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Billing\Contracts\AiFinaExporter;
use FlexCrm\Modules\Billing\Domain\BillingScope;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class SyncAifinaAccountingFactsInput
{
    public function __construct(
        public ?int $afterCursor = null,
        public int $limit = 100,
    ) {}
}

final readonly class SyncAifinaAccountingFactsOutput
{
    public function __construct(
        public int $exportedCount,
        public ?int $nextCursor,
        public bool $hasMore,
    ) {}
}

/**
 * Deferred Post-iFina seam action (§5.9): NOT registered in `BillingModuleManifest::operationClasses()`
 * so `contracts/central/mcp-tools.json` keeps strictly the 13 M15 Control Plane tools.
 */
#[Operation(
    id: 'aifina.facts.sync',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Synchronize finalized billing accounting facts to the sibling iFina ledger seam.',
)]
#[ExposeMcp(
    name: 'aifina_sync_accounting_facts',
    description: 'Pull and synchronize finalized billing accounting facts toward the sibling iFina ledger.',
    idempotentHint: true,
)]
#[RequiresPermission('aifina.facts.sync')]
#[RequiresEntitlement(featureKey: 'aifina.core.enabled', appSlot: 'app:accounting', requiresUserSeat: true)]
final readonly class SyncAifinaAccountingFactsAction
{
    public function __construct(
        private ?AiFinaExporter $exporter = null,
    ) {}

    #[\NoDiscard]
    public function execute(SyncAifinaAccountingFactsInput $in, OperationContext $ctx): SyncAifinaAccountingFactsOutput
    {
        if (! $ctx->hasLicensedAppSlot('app:accounting')) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.app_seat_required',
                detail: 'Synchronizing iFina accounting facts requires an active app:accounting seat.',
                httpStatusOverride: 403,
            );
        }

        if ($this->exporter === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'billing.aifina_exporter_unbound',
                detail: 'AiFinaExporter port is not bound in the current runtime context.',
            );
        }

        $scope = new BillingScope($ctx->accountId->value);
        $limit = max(1, min(500, $in->limit));
        $batch = $this->exporter->pull($scope, AiFinaExporter::PRIMARY_CONSUMER, $in->afterCursor, $limit);
        $facts = is_array($batch['facts'] ?? null) ? $batch['facts'] : [];
        $nextCursor = isset($batch['next_cursor']) && is_int($batch['next_cursor']) ? $batch['next_cursor'] : null;

        return new SyncAifinaAccountingFactsOutput(
            exportedCount: count($facts),
            nextCursor: $nextCursor,
            hasMore: (bool) ($batch['has_more'] ?? false),
        );
    }
}

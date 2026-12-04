<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotExportService;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class GetEntitlementSnapshotInput
{
    public function __construct(
        public string $spaceId = 'default',
        public int $minimumEpoch = 1,
    ) {}
}

final readonly class GetEntitlementSnapshotOutput
{
    public function __construct(
        public string $payloadJcs,
        public string $signatureEd25519,
        public string $keyId,
        public string $issuedAt,
        public string $expiresAt,
        public string $staleUntil,
        public int $remainingBudgetMs,
    ) {}
}

#[Operation(
    id: 'entitlements.snapshot.get',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Fetch the signed Ed25519 EntitlementSnapshot v2 for an account over Wire.',
)]
#[ExposeWire(
    path: '/internal/v1/central/entitlements/snapshot',
    allowedCallers: ['crm', 'files', 'messenger', 'feed', 'ai'],
    mutation: false,
    method: HttpMethod::POST,
    minCallerBudgetMs: 201,
    minReceiverBudgetMs: 151,
)]
#[RequiresPermission('wire.central.entitlements_sync')]
final readonly class GetEntitlementSnapshotQuery
{
    public const int MIN_RECEIVER_BUDGET_MS = 151;

    public function __construct(
        private SnapshotExportService $snapshots,
    ) {}

    #[\NoDiscard]
    public function execute(GetEntitlementSnapshotInput $in, OperationContext $ctx): GetEntitlementSnapshotOutput
    {
        $remainingMs = intdiv($ctx->deadlineMonotonicNs - hrtime(true), 1_000_000);
        if ($remainingMs < self::MIN_RECEIVER_BUDGET_MS) {
            throw new DomainProblem(
                category: ProblemCategory::Timeout,
                errorCode: 'protocol.deadline_exceeded',
                detail: sprintf('Wire receiver deadline budget %dms is below %dms.', max(0, $remainingMs), self::MIN_RECEIVER_BUDGET_MS),
                context: ['remaining_ms' => max(0, $remainingMs)],
                retryable: true,
                httpStatusOverride: 504,
            );
        }

        $signed = $this->snapshots->read(
            space: $in->spaceId,
            account: $ctx->accountId->value,
            minimumEpoch: max(1, $in->minimumEpoch),
        );
        $fields = $signed->provisioningFields();

        return new GetEntitlementSnapshotOutput(
            payloadJcs: $fields['payload'],
            signatureEd25519: $fields['signature'],
            keyId: $fields['key_id'],
            issuedAt: $fields['issued_at'],
            expiresAt: $fields['expires_at'],
            staleUntil: $fields['stale_until'],
            remainingBudgetMs: $remainingMs,
        );
    }
}

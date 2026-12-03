<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Wire;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Client\WireDeadlineClass;
use FlexChassis\Wire\Client\WireReceipt;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireOperation;
use FlexCrm\Modules\Entitlements\Application\Services\Ed25519SnapshotSigner;

/**
 * Control Plane Wire snapshot pusher operating as `central.tariffler` service principal (`ADR-N20`, `S04`, `CF-10`).
 *
 * Strictly executes outside any database transaction (`WireClient::refuseInsideTransaction()`),
 * enforces the `< 16 KiB` `EntitlementSnapshot v2` size ceiling, and targets `POST /internal/v1/crm/entitlements/apply-snapshot`.
 */
final readonly class CentralTarifflerSnapshotPusher
{
    public const string SERVICE_PRINCIPAL = 'central.tariffler';
    public const string SERVICE_ROLE_SLUG = 'central_tariffler';
    public const string SERVICE_ROLE_UUID = '01940000-0000-7000-8000-000000000002';
    public const string OPERATION_NAME = 'crm.entitlements.apply_snapshot';
    public const string OPERATION_PATH = '/internal/v1/crm/entitlements/apply-snapshot';

    /** @var non-empty-list<string> */
    private const array CANONICAL_CELLS = ['central', 'crm', 'files', 'messenger', 'feed', 'ai'];

    private WireHeaderConfig $headerConfig;

    public function __construct(
        private WireClient $wireClient,
        ?WireHeaderConfig $headerConfig = null,
    ) {
        $this->headerConfig = $headerConfig ?? new WireHeaderConfig(
            prefix: 'FlexCrm',
            localCell: 'central',
            cells: self::CANONICAL_CELLS,
            controlPlaneCell: 'central',
        );
    }

    /**
     * Pushes a signed compact `EntitlementSnapshot v2` JCS document from `apps/central` to `apps/crm`.
     *
     * MUST be called strictly outside any open DB transaction (`Tx0` / `Tx0-post`, `S04`).
     */
    #[\NoDiscard]
    public function pushSignedSnapshot(
        string $accountId,
        string $incarnation,
        string $actorId,
        int $policyEpoch,
        int $appSeatEpoch,
        string $signedSnapshotJcsJson,
        ?string $operationId = null,
        ?string $idempotencyKey = null,
        ?WireDeadlineBudget $budget = null,
    ): WireReceipt {
        $this->wireClient->refuseInsideTransaction();

        if (strlen($signedSnapshotJcsJson) >= Ed25519SnapshotSigner::MAX_SNAPSHOT_BYTES) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'entitlements.snapshot_size_exceeded',
                detail: 'Refusing to push EntitlementSnapshot v2 >= 16 KiB over Wire.',
            );
        }

        $opId = $operationId ?? UuidV7::generate();
        $idempKey = $idempotencyKey ?? sprintf('snapshot:%s:%d:%d', $accountId, $policyEpoch, $appSeatEpoch);

        $context = WireContext::fromClaims([
            'account_id' => $accountId,
            'incarnation' => $incarnation,
            $this->headerConfig->scopeIdClaim => $accountId,
            $this->headerConfig->scopeModeClaim => ScopeMode::Holding->value,
            'actor_id' => $actorId,
            'active_role_id' => self::SERVICE_ROLE_UUID,
            'active_role_slug' => self::SERVICE_ROLE_SLUG,
            'role_revision' => 0,
            'policy_epoch' => max(1, $policyEpoch),
            'access_epoch' => max(1, $appSeatEpoch),
            'org_epoch' => 0,
            'issuer_cell' => 'central',
            'audience_cell' => 'crm',
            'issued_at_unix_ms' => (int) floor(microtime(true) * 1000),
            'nonce' => bin2hex(random_bytes(16)),
            'hop_count' => 0,
        ], $this->headerConfig, accountLevel: true);

        $operation = new WireOperation(
            name: self::OPERATION_NAME,
            method: 'POST',
            path: self::OPERATION_PATH,
            mutation: true,
            accountLevel: true,
        );

        $body = json_encode([
            'principal' => self::SERVICE_PRINCIPAL,
            'account_id' => $accountId,
            'policy_epoch' => $policyEpoch,
            'app_seat_epoch' => $appSeatEpoch,
            'snapshot_jcs' => $signedSnapshotJcsJson,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $this->wireClient->call(
            operation: $operation,
            context: $context,
            operationId: $opId,
            idempotencyKey: $idempKey,
            json: $body,
            class: WireDeadlineClass::Standard,
            budget: $budget,
        );
    }
}

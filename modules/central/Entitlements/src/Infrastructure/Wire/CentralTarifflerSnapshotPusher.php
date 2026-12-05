<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Wire;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use JsonException;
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
        if (strlen($signedSnapshotJcsJson) >= Ed25519SnapshotSigner::MAX_SNAPSHOT_BYTES) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'entitlements.snapshot_size_exceeded',
                detail: 'Refusing to push EntitlementSnapshot v2 >= 16 KiB over Wire.',
            );
        }
        if ($policyEpoch < 1 || $appSeatEpoch < 0
            || $policyEpoch > 9_007_199_254_740_991 || $appSeatEpoch > 9_007_199_254_740_991) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.invalid_snapshot_epochs',
                detail: 'Entitlement snapshot push requires a positive policy epoch.',
            );
        }
        $this->assertSnapshotBoundToAccount($signedSnapshotJcsJson, $accountId, $policyEpoch);
        $this->wireClient->refuseInsideTransaction();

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
            'policy_epoch' => $policyEpoch,
            'access_epoch' => $appSeatEpoch,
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

    private function assertSnapshotBoundToAccount(string $signedSnapshotJcsJson, string $accountId, int $policyEpoch): void
    {
        try {
            $decoded = json_decode($signedSnapshotJcsJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.invalid_snapshot_json',
                detail: 'Entitlement snapshot proof is not JSON.',
                previous: $error,
            );
        }

        $signature = is_array($decoded) ? ($decoded['signature_ed25519'] ?? null) : null;
        if (!is_array($decoded)
            || ($decoded['account_id'] ?? null) !== $accountId
            || ($decoded['policy_epoch'] ?? null) !== $policyEpoch
            || !is_string($signature)
            || $signature === '') {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.invalid_tenant_binding',
                detail: 'Entitlement snapshot proof is missing or is not bound to this account and epoch.',
            );
        }
    }
}

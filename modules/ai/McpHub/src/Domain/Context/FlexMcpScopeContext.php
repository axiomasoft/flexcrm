<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Domain\Context;

use DomainException;

final readonly class FlexMcpScopeContext
{
    /** @var list<string> */
    public const array ALLOWED_TRANSPORTS = [
        'ed25519_assertion',
        'oauth21_bearer',
        'tenant_pat',
    ];

    /** @var list<string> */
    public const array ALLOWED_TAINT_LEVELS = [
        'TRUSTED_SYSTEM',
        'TRUSTED_ACTOR',
        'INTERNAL_STRUCTURED',
        'UNTRUSTED_INTERNAL_TEXT',
        'UNTRUSTED_EXTERNAL',
    ];

    /** @var list<string> */
    public const array READONLY_TARIFF_STATUSES = [
        'suspended_readonly',
        'blocked_over_quota',
    ];

    /**
     * @param list<string> $accountTariffSlots     D1: active tariff slots (plan:base, app:construction, ...)
     * @param list<string> $accountTariffFeatures  D1: active tariff features (sales.pipelines.enabled, ai.mcp.enabled, ...)
     * @param list<string> $userAppSeats           D2: personal employee seats (app:construction, app:accounting, ...)
     * @param list<string> $activeRoleCapabilities D3: capabilities of STRICTLY ONE activeRoleId in companyId
     * @param list<string>|null $agentAllowlist    D4: agent/token tool allowlist (null = D1∩D2∩D3)
     */
    public function __construct(
        public string $accountId,
        public string $tenantDbName,
        public string $companyId,
        public string $actorId,
        public string $activeRoleId,
        public array $accountTariffSlots,
        public array $accountTariffFeatures,
        public array $userAppSeats,
        public array $activeRoleCapabilities,
        public ?array $agentAllowlist,
        public int $revocationEpoch,
        public int $policyEpoch,
        public int $roleEpoch,
        public int $appSeatEpoch,
        public string $tariffSnapshotId,
        public string $hostScopeHash,
        public string $authTransport,
        public ?string $agentRunId = null,
        public string $runTaintLevel = 'TRUSTED_ACTOR',
        public string $accountTariffStatus = 'active',
        public ?string $resourceRef = null,
        public ?string $incarnation = null,
        public ?string $recoveryGeneration = null,
    ) {
        foreach ($this->activeRoleCapabilities as $cap) {
            if ($cap === '*' || str_starts_with($cap, 'ai.*') || str_ends_with($cap, '.*') || str_contains($cap, '*')) {
                throw new DomainException("S11 Violation: wildcard capability [{$cap}] is strictly forbidden.");
            }
        }

        if (! in_array($this->authTransport, self::ALLOWED_TRANSPORTS, true)) {
            throw new DomainException(sprintf(
                'S11 Violation: unsupported MCP authTransport [%s].',
                $this->authTransport,
            ));
        }

        if (! in_array($this->runTaintLevel, self::ALLOWED_TAINT_LEVELS, true)) {
            throw new DomainException(sprintf(
                'S11 Violation: unsupported runTaintLevel [%s].',
                $this->runTaintLevel,
            ));
        }
    }

    public function hasTariffSlot(string $slot): bool
    {
        return in_array($slot, $this->accountTariffSlots, true);
    }

    public function hasTariffFeature(?string $feature): bool
    {
        return $feature === null || in_array($feature, $this->accountTariffFeatures, true);
    }

    public function hasAppSeat(?string $seat): bool
    {
        return $seat === null || in_array($seat, $this->userAppSeats, true);
    }

    public function hasCapability(string $cap): bool
    {
        return in_array($cap, $this->activeRoleCapabilities, true);
    }

    public function isAllowedByAgent(string $toolName): bool
    {
        return $this->agentAllowlist === null || in_array($toolName, $this->agentAllowlist, true);
    }

    public function isTariffReadOnly(): bool
    {
        return in_array($this->accountTariffStatus, self::READONLY_TARIFF_STATUSES, true);
    }

    public function isUntrustedTaint(): bool
    {
        return ! in_array(
            $this->runTaintLevel,
            ['TRUSTED_SYSTEM', 'TRUSTED_ACTOR', 'INTERNAL_STRUCTURED'],
            true,
        );
    }

    /**
     * Computes `BLAKE2b_256(account_id | company_id | actor_id | active_role_id | sorted_csv(user_app_seats) | tariff_snapshot_id | policy_epoch | role_epoch | app_seat_epoch)`.
     *
     * @param list<string> $userAppSeats
     */
    #[\NoDiscard]
    public static function computeHostScopeHash(
        string $accountId,
        string $companyId,
        string $actorId,
        string $activeRoleId,
        array $userAppSeats,
        string $tariffSnapshotId,
        int $policyEpoch,
        int $roleEpoch,
        int $appSeatEpoch,
    ): string {
        $sortedSeats = array_values(array_unique($userAppSeats));
        sort($sortedSeats, SORT_STRING);

        $preimage = implode('|', [
            $accountId,
            $companyId,
            $actorId,
            $activeRoleId,
            implode(',', $sortedSeats),
            $tariffSnapshotId,
            (string) $policyEpoch,
            (string) $roleEpoch,
            (string) $appSeatEpoch,
        ]);

        return sodium_bin2hex(sodium_crypto_generichash($preimage, '', SODIUM_CRYPTO_GENERICHASH_BYTES));
    }
}

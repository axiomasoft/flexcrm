<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\AzGuard;

use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Kernel\Identity\SubjectRef;
use Closure;
use FlexChassis\Kernel\Entitlements\EntitlementDecision;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use FlexCrm\Modules\Access\Infrastructure\Repositories\PgActiveSessionSnapshotRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionInterface;
use LogicException;

final class FlexCrmAccessContext
{
    private ?array $claims = null;
    private ?array $snapshot = null;
    private ?EntitlementDecision $entitlementSnapshot = null;
    private ?string $licensedPermission = null;
    private ?string $licensedFeature = null;
    private bool $featureEnabled = false;
    private readonly AdmittedClaimsExtractor $claimsExtractor;
    private readonly PgActiveSessionSnapshotRepository $snapshotRepo;

    public function __construct(
        private readonly Container $app,
        ?AdmittedClaimsExtractor $claimsExtractor = null,
        ?PgActiveSessionSnapshotRepository $snapshotRepo = null,
    ) {
        $this->claimsExtractor = $claimsExtractor ?? new AdmittedClaimsExtractor($app);
        $this->snapshotRepo = $snapshotRepo ?? new PgActiveSessionSnapshotRepository();
    }

    /** @param Closure(): mixed $work */
    public function within(Closure $work): mixed
    {
        if ($this->claims !== null) {
            throw new LogicException('The authorization frame is already active.');
        }
        $this->claims = $this->claimsExtractor->extract(self::class.'.delegation');
        try {
            return $work();
        } finally {
            $this->claims = $this->snapshot = $this->entitlementSnapshot = null;
            $this->licensedPermission = $this->licensedFeature = null;
            $this->featureEnabled = false;
        }
    }

    public function claims(): array { return $this->claims ?? throw self::inactive(); }

    public function snapshot(): array { return $this->snapshot ?? throw self::inactive(); }

    public function assertAdmittedPermission(string $permission, ?array $resource, bool $includeAliases = false): void
    {
        $claims = $this->claims();
        $keys = $includeAliases ? $this->app->make(CompiledPermissionCatalog::class)->keysFor($permission) : [$permission];
        $allowed = array_any($keys, static fn (string $key): bool => $claims['proof']->allows($key)
            && ($claims['agent_id'] === null || in_array($key, $claims['agent_permissions'], true)));
        if (!$allowed || ($resource['resource_acl_allowed'] ?? true) !== true
            || ($claims['agent_id'] !== null && (!in_array($claims['tool_id'], $claims['tool_allowlist'], true)
                || ($resource['agent_acl_allowed'] ?? false) !== true))) {
            throw new WireError('authorization_denied', 403, 'The requested operation is unavailable.');
        }
    }

    public function verifyEntitlement(string $permission, ?string $feature, bool $write): void
    {
        $claims = $this->claims();
        $features = array_unique(array_filter($claims['agent_id'] === null ? [$feature] : ['ai.mcp.enabled', $feature], 'is_string'));
        $this->licensedPermission = $permission;
        $this->licensedFeature = $features === [] ? null : $features[array_key_first($features)];
        try {
            foreach ($features as $required) {
                $decision = $this->app->make(TariffGatePort::class)->requireFeature($claims['account_id'], $required, $write, $claims['policy_epoch']);
                if ($this->entitlementSnapshot !== null && $this->entitlementSnapshot->policyEpoch !== $decision->policyEpoch) {
                    throw new WireError('authorization_stale_revoked', 403, 'The entitlement policy changed during authorization.');
                }
                $this->entitlementSnapshot = new EntitlementDecision($decision->policyEpoch, $decision->stale || ($this->entitlementSnapshot?->stale ?? false));
            }
            $this->featureEnabled = true;
        } catch (WireError $error) {
            if ($error->errorCode !== 'tariff_feature_disabled') {
                throw $error;
            }
        }
    }

    public function storedGrantKey(string $permission, ?array $facts): ?string
    {
        if (!$this->verifiedPermission($permission)) {
            return null;
        }
        $snapshot = $this->snapshot();
        $key = $this->app->make(CompiledPermissionCatalog::class)->storedGrantKey(
            $permission, $snapshot['permissions'], $snapshot['departments'],
        );
        if ($key !== null) {
            // The exact stored key must be permitted by the principal and its token or delegation.
            $this->assertAdmittedPermission($key, $facts);
            $this->licensedPermission = $key;
        }

        return $key;
    }

    public function admitPreparedMutation(PreparedAuthorization $authorization): void
    {
        $claims = $this->claims();
        if (!$authorization->mutation || $authorization->staleEntitlements || !$claims['proof']->allows($authorization->permission)
            || $authorization->accountId !== $claims['account_id'] || $authorization->companyId !== $claims['company_id']
            || $authorization->actorId !== $claims['actor_id'] || $authorization->activeRoleId !== $claims['active_role_id']
            || $authorization->principalId !== $claims['principal_id'] || $authorization->principalType !== $claims['principal_type']
            || $authorization->policyEpoch < $claims['policy_epoch']) {
            throw new WireError('authorization_stale_revoked', 403, 'The prepared authorization is no longer current.');
        }
        $this->licensedPermission = $authorization->permission;
        $this->featureEnabled = true;
        $this->entitlementSnapshot = new EntitlementDecision($authorization->policyEpoch, false);
    }

    public function verifiedPermission(string $permission): bool { return $this->licensedPermission === $permission; }

    public function tariffApplies(string $permission): bool { return $permission === $this->licensedPermission && $this->licensedFeature !== null; }

    public function featureEnabled(string $permission): bool { return $this->featureEnabled && $permission === $this->licensedPermission; }

    public function entitlementSnapshot(): ?EntitlementDecision { return $this->entitlementSnapshot; }

    public function matches(EvaluationContext $evaluation, SubjectRef $subject): bool
    {
        $claims = $this->claims();

        return $evaluation->panel()->id() === 'crm' && $evaluation->scope()->tenant->type() === 'account'
            && $evaluation->scope()->tenant->id() === $claims['account_id']
            && $subject->type() === $claims['principal_type'] && $subject->id() === $claims['principal_id'];
    }

    /** Called only by the transaction initializer on AzGuard's admitted backend. */
    public function capture(ConnectionInterface $db): void
    {
        $claims = $this->claims();
        $header = $this->snapshotRepo->fetchVersionHeader($db, $claims, $this->entitlementSnapshot?->policyEpoch ?? $claims['policy_epoch']);
        if ($this->snapshot !== null) {
            if (array_intersect_key($this->snapshot, $header['versions']) !== $header['versions']) {
                throw self::inactive();
            }
            return;
        }
        $this->snapshot = $header['versions'] + $this->snapshotRepo->fetchPermissionsAndDepartments($db, $claims, $header['department_id']);
    }

    public static function inactive(): WireError { return new WireError('role_inactive', 403, 'The selected role session is unavailable.'); }
}

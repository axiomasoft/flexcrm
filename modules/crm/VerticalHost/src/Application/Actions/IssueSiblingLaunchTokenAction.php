<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Actions;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\VerticalHost\Application\Services\SiblingSsoDelegationService;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use Throwable;

#[Operation(
    id: 'vertical_host.sibling.issue_launch_token',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    transactional: false,
    defaultTimeoutMs: 2000,
    summary: 'Issue a single-use 60s Ed25519 launch_token for a 1st-party sibling application in Tx0 (Zero Token Passthrough).',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/vertical-host/sibling/launch-token', successStatus: 200)]
#[ExposeWire(path: '/internal/v1/crm/sibling/launch-token', allowedCallers: ['crm', 'ai'], mutation: true)]
#[RequiresEntitlement(appSlot: 'app:accounting', requiresUserSeat: true)]
#[RequiresPermission(permissionKey: 'aifina.ledger.read')]
final readonly class IssueSiblingLaunchTokenAction
{
    public const string REQUIRED_PERMISSION = 'aifina.ledger.read';
    public const string DEFAULT_POOL_RELEASE_PATH = '/settings/entitlements/seats/app:accounting';

    /**
     * @param ?Closure(OperationContext): array{
     *   capabilities: list<string>,
     *   seat_allocation_id: string,
     *   rev_epoch: int,
     *   role_epoch: int,
     *   app_seat_epoch: int,
     *   seat_read_only_over_quota: bool,
     *   is_account_owner: bool,
     *   entitled_features: list<string>,
     *   seat_account_id?: string,
     *   seat_holder_user_id?: string,
     *   seat_expires_at?: string,
     *   expected_app_seat_epoch?: int,
     *   expected_policy_epoch?: int,
     *   seat_active_company_id?: string,
     *   seat_active_role_id?: string,
     *   pool_owner_contact?: ?string,
     *   can_manage_pool?: bool,
     *   pool_release_path?: ?string,
     *   pool_occupancy?: array{
     *     pool_id: string,
     *     owner_matches: bool,
     *     granted: ?string,
     *     used: ?string,
     *     held: ?string,
     *     active_count: int,
     *     available: ?string,
     *     consistent: bool,
     *     active_allocation_ids: list<string>,
     *     expires_at?: ?string
     *   }
     * } $seatContextResolver
     * @param ?Closure(): DateTimeImmutable $clock
     */
    /**
     * @param bool $allowDirectBrowserF1Launch Must remain false for F1; direct browser launch tickets are forbidden.
     */
    public function __construct(
        private SiblingSsoDelegationService $ssoService,
        private ?Closure $seatContextResolver = null,
        private ?Closure $clock = null,
        private bool $allowDirectBrowserF1Launch = false,
    ) {}

    #[\NoDiscard]
    public function execute(IssueSiblingLaunchTokenInput $input, OperationContext $ctx): IssueSiblingLaunchTokenOutput
    {
        if ($this->seatContextResolver === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'vertical_host.seat_context_resolver_unconfigured',
                detail: 'Sibling SSO seatContextResolver must be configured (fail closed; zero fabricated seat/entitlement fallbacks).',
                httpStatusOverride: 500,
            );
        }

        $isInternalAiWireCaller = $ctx->channel === 'wire' && $ctx->callerCell === 'ai';
        if ($input->audienceOverride !== null && trim($input->audienceOverride) !== '' && ! $isInternalAiWireCaller) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'auth.sibling_audience_override_forbidden',
                detail: 'REST callers are forbidden from overriding RFC 8707 sibling audience.',
                context: ['audience' => $input->audienceOverride, 'channel' => $ctx->channel],
                httpStatusOverride: 403,
            );
        }

        if (! $this->allowDirectBrowserF1Launch && $ctx->channel === 'rest' && $input->appSlug === 'aifina') {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'auth.sibling_direct_browser_launch_forbidden',
                detail: 'Direct browser launch ticket issuance is closed for F1; use the server-side sibling launch adapter.',
                context: ['app_slug' => $input->appSlug, 'channel' => $ctx->channel],
                httpStatusOverride: 403,
            );
        }

        $this->assertExplicitContextPair($ctx);

        $resolved = ($this->seatContextResolver)($ctx);
        $this->assertResolvedEntitlementAndSeat($resolved, $input, $ctx);

        $issued = $this->ssoService->issueLaunchToken(
            ctx: $ctx,
            appSlug: $input->appSlug,
            placementCode: $input->placementCode,
            activeCapabilities: $resolved['capabilities'],
            seatAllocationId: $resolved['seat_allocation_id'],
            revEpoch: $resolved['rev_epoch'],
            roleEpoch: $resolved['role_epoch'],
            appSeatEpoch: $resolved['app_seat_epoch'],
            seatReadOnlyOverQuota: $resolved['seat_read_only_over_quota'],
            isAccountOwner: $resolved['is_account_owner'],
            entitledFeatures: $resolved['entitled_features'],
            entityRef: $input->entityRef,
            audienceOverride: $isInternalAiWireCaller ? $input->audienceOverride : null,
            allowMcpAudience: $isInternalAiWireCaller,
        );

        return new IssueSiblingLaunchTokenOutput(
            launchToken: $issued['launch_token'],
            audience: $issued['aud'],
            nonce: $issued['nonce'],
            jti: $issued['jti'],
            expiresInSeconds: $issued['expires_in'],
        );
    }

    private function assertExplicitContextPair(OperationContext $ctx): void
    {
        if ($ctx->activeCompanyId === null || ! in_array($ctx->activeCompanyId->value, $ctx->visibleCompanyIds, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'vertical_host.active_company_required',
                detail: 'Sibling launch requires an explicit active company proof inside visibleCompanyIds.',
                httpStatusOverride: 403,
            );
        }

        if ($ctx->activeRoleId === null || hash_equals($ctx->actorUserId->value, $ctx->activeRoleId->value)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'vertical_host.active_role_required',
                detail: 'Sibling launch requires an explicit active role proof (refusing to substitute actorUserId).',
                httpStatusOverride: 403,
            );
        }
    }

    /**
     * Read-only S09 seat, owner, expiry, version, entitlement, and capability verification.
     * Never allocates a seat, extends a lease, or mutates occupancy counters.
     *
     * @param array<string, mixed> $resolved
     */
    private function assertResolvedEntitlementAndSeat(
        array $resolved,
        IssueSiblingLaunchTokenInput $input,
        OperationContext $ctx,
    ): void {
        $isAccountOwner = (bool) ($resolved['is_account_owner'] ?? false);

        // 1. Entitlement feature check (applies even to account owner).
        $entitledFeatures = is_array($resolved['entitled_features'] ?? null) ? $resolved['entitled_features'] : [];
        if (! in_array(SiblingSsoDelegationService::FEATURE_AIFINA_FEDERATION, $entitledFeatures, true)) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.feature_required',
                detail: sprintf('Entitlement feature "%s" is required.', SiblingSsoDelegationService::FEATURE_AIFINA_FEDERATION),
                context: $this->buildDenialContext($resolved, $input, 'feature_required', $isAccountOwner),
                httpStatusOverride: 403,
            );
        }

        // 2. Explicit aifina.ledger.read check (applies even to account owner).
        $capabilities = is_array($resolved['capabilities'] ?? null) ? $resolved['capabilities'] : [];
        if (! in_array(self::REQUIRED_PERMISSION, $capabilities, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'access.missing_sibling_capability',
                detail: sprintf('Active role lacks required "%s" capability.', self::REQUIRED_PERMISSION),
                context: [
                    ...$this->buildDenialContext($resolved, $input, 'missing_capability', $isAccountOwner),
                    'required_permission' => self::REQUIRED_PERMISSION,
                ],
                httpStatusOverride: 403,
            );
        }

        // 3. C12 company / role / policy epoch cross-check when provided by resolver.
        if (array_key_exists('seat_active_company_id', $resolved)) {
            $seatCompany = $resolved['seat_active_company_id'];
            if (! is_string($seatCompany) || $ctx->activeCompanyId === null || ! hash_equals($ctx->activeCompanyId->value, $seatCompany)) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'vertical_host.active_company_required',
                    detail: 'Resolved seat context does not match active company proof.',
                    context: $this->buildDenialContext($resolved, $input, 'company_mismatch', $isAccountOwner),
                    httpStatusOverride: 403,
                );
            }
        }

        if (array_key_exists('seat_active_role_id', $resolved)) {
            $seatRole = $resolved['seat_active_role_id'];
            if (! is_string($seatRole) || $ctx->activeRoleId === null || ! hash_equals($ctx->activeRoleId->value, $seatRole)) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'vertical_host.active_role_required',
                    detail: 'Resolved seat context does not match active role proof.',
                    context: $this->buildDenialContext($resolved, $input, 'role_mismatch', $isAccountOwner),
                    httpStatusOverride: 403,
                );
            }
        }

        if (array_key_exists('expected_policy_epoch', $resolved)) {
            $expectedPolicyEpoch = $resolved['expected_policy_epoch'];
            if (! is_int($expectedPolicyEpoch) || $expectedPolicyEpoch < 1 || $expectedPolicyEpoch !== $ctx->policyEpoch) {
                throw new DomainProblem(
                    category: ProblemCategory::PreconditionFailed,
                    errorCode: 'entitlements.policy_epoch_mismatch',
                    detail: 'CRM policy epoch does not match the current verified context; re-authorize before launch.',
                    context: $this->buildDenialContext($resolved, $input, 'policy_epoch_mismatch', $isAccountOwner),
                    httpStatusOverride: 409,
                );
            }
        }

        // 4. S09 seat pool snapshot verification (fail closed when unknown, owner mismatches, or counter drifted).
        $pool = $resolved['pool_occupancy'] ?? null;
        if (! is_array($pool) || ! is_string($pool['pool_id'] ?? null) || trim($pool['pool_id']) === '') {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'entitlements.seat_pool_unknown',
                detail: 'S09 seat pool occupancy snapshot is missing or unknown (fail closed).',
                context: $this->buildDenialContext($resolved, $input, 'seat_pool_unknown', $isAccountOwner),
                httpStatusOverride: 503,
            );
        }

        if (($pool['owner_matches'] ?? false) !== true) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.seat_pool_owner_mismatch',
                detail: 'S09 seat pool owner does not match the active account.',
                context: $this->buildDenialContext($resolved, $input, 'seat_pool_owner_mismatch', $isAccountOwner),
                httpStatusOverride: 403,
            );
        }

        $activeAllocationIds = $pool['active_allocation_ids'] ?? null;
        $activeCount = $pool['active_count'] ?? null;
        $used = $pool['used'] ?? null;
        $granted = $pool['granted'] ?? null;
        $held = $pool['held'] ?? null;
        $counterConsistent = ($pool['consistent'] ?? false) === true
            && is_array($activeAllocationIds)
            && is_int($activeCount)
            && $activeCount === count($activeAllocationIds)
            && is_string($used)
            && is_numeric($used)
            && preg_match('/^\d+$/', $used) === 1
            && is_string($granted)
            && is_numeric($granted)
            && preg_match('/^\d+$/', $granted) === 1
            && is_string($held)
            && is_numeric($held)
            && preg_match('/^\d+$/', $held) === 1
            && bccomp($used, (string) $activeCount, 0) === 0;

        if (! $counterConsistent) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'entitlements.seat_pool_inconsistent',
                detail: 'S09 seat pool occupancy counters are inconsistent; reconcile before launching.',
                context: $this->buildDenialContext($resolved, $input, 'seat_pool_inconsistent', $isAccountOwner),
                httpStatusOverride: 503,
            );
        }

        $remaining = bcsub($granted, bcadd($used, $held, 0), 0);
        $derivedAvailable = bccomp($remaining, '0', 0) < 0 ? '0' : $remaining;
        $available = $pool['available'] ?? null;
        if (! is_string($available) || ! is_numeric($available) || preg_match('/^\d+$/', $available) !== 1 || bccomp($available, $derivedAvailable, 0) !== 0) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'entitlements.seat_pool_inconsistent',
                detail: 'S09 seat pool available counter does not match granted minus used and held.',
                context: $this->buildDenialContext($resolved, $input, 'seat_pool_inconsistent', $isAccountOwner),
                httpStatusOverride: 503,
            );
        }

        $seatAllocationId = is_string($resolved['seat_allocation_id'] ?? null) ? trim($resolved['seat_allocation_id']) : '';
        $isPoolExhausted = bccomp($derivedAvailable, '0', 0) === 0;

        if ($seatAllocationId === '' || ! $ctx->hasLicensedAppSlot(SiblingSsoDelegationService::TARIFF_SLOT_ACCOUNTING) || ! in_array($seatAllocationId, $activeAllocationIds, true)) {
            $status = $isPoolExhausted ? 'seat_capacity_exhausted' : 'app_seat_required';
            $errorCode = $isPoolExhausted ? 'entitlements.seat_capacity_exhausted' : 'entitlements.app_seat_required';
            $detail = $isPoolExhausted
                ? 'All personal accounting seats in the pool are currently occupied.'
                : 'An active personal accounting seat allocation in the S09 pool is required (owner bypass forbidden).';

            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: $errorCode,
                detail: $detail,
                context: $this->buildDenialContext($resolved, $input, $status, $isAccountOwner, $pool),
                httpStatusOverride: 403,
            );
        }

        // 5. Verify seat owner matches C12 account + actor strictly.
        $seatAccountId = $resolved['seat_account_id'] ?? null;
        $seatHolderUserId = $resolved['seat_holder_user_id'] ?? null;
        if (
            ! is_string($seatAccountId)
            || $seatAccountId === ''
            || ! hash_equals($ctx->accountId->value, $seatAccountId)
            || ! is_string($seatHolderUserId)
            || $seatHolderUserId === ''
            || ! hash_equals($ctx->actorUserId->value, $seatHolderUserId)
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.seat_owner_mismatch',
                detail: 'Seat allocation account or holder does not match the active identity context.',
                context: $this->buildDenialContext($resolved, $input, 'seat_owner_mismatch', $isAccountOwner),
                httpStatusOverride: 403,
            );
        }

        // 6. Verify seat expiry strictly without extending the lease.
        $seatExpiresAtRaw = $resolved['seat_expires_at'] ?? null;
        $expiresAt = is_string($seatExpiresAtRaw) ? $this->parseUtcTimestamp($seatExpiresAtRaw) : null;
        $now = $this->nowUtc();
        if ($expiresAt === null || $expiresAt <= $now) {
            $status = $expiresAt === null ? 'seat_expiry_unknown' : 'app_seat_expired';
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.app_seat_expired',
                detail: $expiresAt === null
                    ? 'Seat allocation expiry is missing or invalid (fail closed).'
                    : 'Personal accounting seat allocation has expired; read does not extend lease.',
                context: $this->buildDenialContext($resolved, $input, $status, $isAccountOwner, $pool),
                httpStatusOverride: 403,
            );
        }

        // 7. Verify S09 seat version (s6 / app_seat_epoch) and epochs strictly.
        $revEpoch = $resolved['rev_epoch'] ?? null;
        $roleEpoch = $resolved['role_epoch'] ?? null;
        $appSeatEpoch = $resolved['app_seat_epoch'] ?? null;
        $expectedAppSeatEpoch = $resolved['expected_app_seat_epoch'] ?? null;
        if (
            ! is_int($revEpoch) || $revEpoch < 1
            || ! is_int($roleEpoch) || $roleEpoch < 1
            || ! is_int($appSeatEpoch) || $appSeatEpoch < 1
            || ! is_int($expectedAppSeatEpoch) || $expectedAppSeatEpoch < 1
            || $appSeatEpoch !== $expectedAppSeatEpoch
        ) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'entitlements.app_seat_epoch_mismatch',
                detail: 'Seat allocation version (s6) is unknown or stale; re-verify access after assignment update.',
                context: $this->buildDenialContext($resolved, $input, 'app_seat_epoch_mismatch', $isAccountOwner),
                httpStatusOverride: 409,
            );
        }
    }

    /**
     * Builds a non-leaking denial payload. Pool composition, expiry, and release path
     * are exposed exclusively to callers explicitly authorized with `can_manage_pool`.
     *
     * @param array<string, mixed> $resolved
     * @param ?array<string, mixed> $pool
     * @return array<string, mixed>
     */
    private function buildDenialContext(
        array $resolved,
        IssueSiblingLaunchTokenInput $input,
        string $status,
        bool $isAccountOwner,
        ?array $pool = null,
    ): array {
        $context = [
            'status' => $status,
            'app_slug' => $input->appSlug,
            'tariff_slot' => SiblingSsoDelegationService::TARIFF_SLOT_ACCOUNTING,
            'is_account_owner' => $isAccountOwner,
        ];

        $contact = $resolved['pool_owner_contact'] ?? null;
        if (is_string($contact) && trim($contact) !== '') {
            $context['pool_owner_contact'] = trim($contact);
        }

        if ($pool !== null && ($resolved['can_manage_pool'] ?? false) === true) {
            $releasePath = $resolved['pool_release_path'] ?? self::DEFAULT_POOL_RELEASE_PATH;
            $context['pool_management'] = [
                'pool_id' => $pool['pool_id'],
                'granted' => $pool['granted'],
                'used' => $pool['used'],
                'held' => $pool['held'],
                'available' => $pool['available'],
                'expires_at' => $pool['expires_at'] ?? ($resolved['seat_expires_at'] ?? null),
                'release_path' => is_string($releasePath) && trim($releasePath) !== ''
                    ? trim($releasePath)
                    : self::DEFAULT_POOL_RELEASE_PATH,
            ];
        }

        return $context;
    }

    private function parseUtcTimestamp(string $raw): ?DateTimeImmutable
    {
        if (trim($raw) === '') {
            return null;
        }

        try {
            return (new DateTimeImmutable($raw))->setTimezone(new DateTimeZone('UTC'));
        } catch (Throwable) {
            return null;
        }
    }

    private function nowUtc(): DateTimeImmutable
    {
        if ($this->clock !== null) {
            return ($this->clock)()->setTimezone(new DateTimeZone('UTC'));
        }

        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}

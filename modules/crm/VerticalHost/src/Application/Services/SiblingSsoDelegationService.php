<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Services;

use ArrayObject;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\InstalledAppRepository;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\SiblingTokenIssuer;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use FlexCrm\Modules\VerticalHost\Domain\Events\ExternalSessionRevokedV1;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;
use FlexCrm\Sdk\Operations\OperationContext;
use Throwable;

/**
 * First-party sibling SSO delegation & session revocation service (`ADR-N23`, `ADR-N24`, `CF-11`, `CF-22`, `S01`, `S08`, `S11`):
 *
 * 1. `issueLaunchToken()` (`Tx0`): verifies 7-contour access + `TariffGatePort` + personal `AppSeat`
 *    (`app:accounting`, strictly zero owner bypass!) + `{authz:<acc>}:app_grant_epoch:<installed_app_id>`,
 *    allowlists RFC 8707 `aud`, and issues a single-use 60s Ed25519 `launch_token` (**Zero Token Passthrough**).
 * 2. `redeemLaunchToken()`: verifies `S08` tenant binding (`account_id`), atomically consumes single-use `jti`
 *    (replay -> `401`), verifies `nonce` & RFC 8707 `aud`, applies 14-day grace `read_only_degraded` scope
 *    stripping on `grace_over_quota` / `read_only_over_quota`, and mints a 900s Ed25519 RFC 8707 + RFC 8693 OBO
 *    `access_token` with 4 epochs.
 * 3. `revokeSessions()`: increments `{authz:<acc>}:app_grant_epoch:<installed_app_id>` and dispatches
 *    signed Standard Webhooks 1.0 `flexcrm.sibling.session_revoked.v1` outside DB transactions (`S04`).
 */
final readonly class SiblingSsoDelegationService
{
    public const int LAUNCH_TOKEN_TTL_SECONDS = 60;
    public const int OBO_ACCESS_TOKEN_TTL_SECONDS = 900;
    public const int CLOCK_SKEW_SECONDS = 5;
    public const string DEFAULT_AIFINA_AUDIENCE = 'https://aifina.internal.flex1.ru';
    public const string MCP_AIFINA_AUDIENCE = 'https://aifina.internal.flex1.ru/mcp';
    public const string TARIFF_SLOT_ACCOUNTING = 'app:accounting';
    public const string FEATURE_AIFINA_FEDERATION = 'accounting.aifina_federation.enabled';

    private const array MUTATING_AIFINA_SCOPES = [
        'aifina.reconciliation.manage',
        'aifina.payments.draft',
        'aifina.settings.manage',
    ];

    /**
     * @param ?Closure(ExternalSessionRevokedV1, OperationContext): void $projectionRevocationPurger
     * @param Closure(string): int $grantEpochReader `(string $redisKey): int`
     * @param Closure(string): int $grantEpochIncrementer `(string $redisKey): int`
     * @param Closure(string, string, int): void $launchJtiStore `(string $redisKey, string $nonce, int $ttlSeconds): void`
     * @param Closure(string): ?string $launchJtiAtomicConsumer `(string $redisKey): ?string` (returns stored nonce once, null on replay)
     * @param Closure(ExternalSessionRevokedV1, OperationContext): array<string, mixed> $revocationWebhookSender
     * @param ?Closure(): DateTimeImmutable $clock
     * @param ?Closure(string, array<string, mixed>): void $revocationStateStore
     * @param ?Closure(string): ?array<string, mixed> $revocationStateReader
     * @param ?Closure(?string): list<array<string, mixed>> $revocationStateLister
     * @param ?Closure(ExternalSessionRevokedV1, OperationContext): array<string, mixed> $revocationReceiptReader
     * @param ArrayObject<string, array<string, mixed>> $inMemoryRevocationState
     */
    public function __construct(
        private InstalledAppRepository $installedApps,
        private SiblingTokenIssuer $tokenIssuer,
        private TariffGatePort $tariffGate,
        private Closure $grantEpochReader,
        private Closure $grantEpochIncrementer,
        private Closure $launchJtiStore,
        private Closure $launchJtiAtomicConsumer,
        private Closure $revocationWebhookSender,
        private ?Closure $clock = null,
        private ?Closure $revocationStateStore = null,
        private ?Closure $revocationStateReader = null,
        private ?Closure $revocationStateLister = null,
        private ?Closure $revocationReceiptReader = null,
        private ArrayObject $inMemoryRevocationState = new ArrayObject(),
        private ?Closure $projectionRevocationPurger = null,
    ) {}

    public function tariffGate(): TariffGatePort
    {
        return $this->tariffGate;
    }

    /**
     * @param list<string> $activeCapabilities
     * @param list<string> $entitledFeatures
     * @return array{
     *   launch_token: string,
     *   aud: string,
     *   nonce: string,
     *   jti: string,
     *   expires_in: int
     * }
     */
    #[\NoDiscard]
    public function issueLaunchToken(
        OperationContext $ctx,
        string $appSlug,
        string $placementCode,
        array $activeCapabilities,
        string $seatAllocationId,
        int $revEpoch = 1,
        int $roleEpoch = 1,
        int $appSeatEpoch = 1,
        bool $seatReadOnlyOverQuota = false,
        bool $isAccountOwner = false,
        array $entitledFeatures = [self::FEATURE_AIFINA_FEDERATION],
        ?string $entityRef = null,
        ?string $audienceOverride = null,
        bool $allowMcpAudience = false,
    ): array {
        $accountId = $ctx->accountId->value;
        $app = $this->requireReadableInstalledApp($accountId, $appSlug);

        $this->assertTariffAndPersonalSeat(
            app: $app,
            ctx: $ctx,
            seatAllocationId: $seatAllocationId,
            entitledFeatures: $entitledFeatures,
            isAccountOwner: $isAccountOwner,
        );

        $aifinaScopes = array_values(array_unique(array_filter(
            $activeCapabilities,
            static fn (string $cap): bool => str_starts_with($cap, $app->slug.'.'),
        )));

        if ($aifinaScopes === []) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'access.missing_sibling_capability',
                detail: sprintf('Active role does not possess any "%s.*" capabilities.', $app->slug),
                context: ['app_slug' => $app->slug, 'placement_code' => $placementCode],
                httpStatusOverride: 403,
            );
        }

        $this->assertPlacementCapability($app, $placementCode, $aifinaScopes);

        $audience = $this->resolveAllowlistedAudience($audienceOverride, $ctx, $allowMcpAudience);

        $now = $this->nowUtc();
        $iat = $now->getTimestamp();
        $exp = $iat + self::LAUNCH_TOKEN_TTL_SECONDS;
        $jti = UuidV7::generate();
        $nonce = bin2hex(random_bytes(16));
        $appGrantEpoch = $this->readAppGrantEpoch($accountId, $app->id);

        // Require an explicit active company inside visibleCompanyIds; never fall back to visibleCompanyIds[0] or accountId.
        if ($ctx->activeCompanyId === null || ! in_array($ctx->activeCompanyId->value, $ctx->visibleCompanyIds, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'vertical_host.active_company_required',
                detail: 'Sibling launch requires an explicit active company proof inside visibleCompanyIds.',
                httpStatusOverride: 403,
            );
        }
        $activeCompanyId = $ctx->activeCompanyId->value;

        // Require an explicit active role distinct from actorUserId; never substitute actorUserId.
        if ($ctx->activeRoleId === null || hash_equals($ctx->actorUserId->value, $ctx->activeRoleId->value)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'vertical_host.active_role_required',
                detail: 'Sibling launch requires an explicit active role proof (refusing to substitute actorUserId).',
                httpStatusOverride: 403,
            );
        }
        $activeRoleId = $ctx->activeRoleId->value;

        $launchClaims = [
            'iss' => 'https://identity.flex1.ru',
            'sub' => $ctx->actorUserId->value,
            'aud' => $audience,
            'jti' => $jti,
            'nonce' => $nonce,
            'iat' => $iat,
            'exp' => $exp,
            'flexcrm_launch' => [
                'account_id' => $accountId,
                'installed_app_id' => $app->id,
                'app_slug' => $app->slug,
                'placement_code' => $placementCode,
                'entity_ref' => $entityRef,
                'active_company_id' => $activeCompanyId,
                'visible_company_ids' => $ctx->visibleCompanyIds,
                'company_mode' => $ctx->companyMode,
                'active_role_id' => $activeRoleId,
                'tariff_slot' => $app->tariffSlot,
                'app_seat_allocation_id' => $seatAllocationId,
                'seat_read_only_over_quota' => $seatReadOnlyOverQuota || $app->lifecycleState === AppLifecycleState::GraceOverQuota,
                'app_grant_epoch' => $appGrantEpoch,
                'epochs' => [
                    'rev_epoch' => $revEpoch,
                    'policy_epoch' => $ctx->policyEpoch,
                    'role_epoch' => $roleEpoch,
                    'app_seat_epoch' => $appSeatEpoch,
                ],
                'candidate_scopes' => $aifinaScopes,
            ],
        ];

        $token = $this->tokenIssuer->issueLaunchToken($launchClaims);

        ($this->launchJtiStore)(
            self::jtiRedisKey($accountId, $jti),
            $nonce,
            self::LAUNCH_TOKEN_TTL_SECONDS,
        );

        return [
            'launch_token' => $token,
            'aud' => $audience,
            'nonce' => $nonce,
            'jti' => $jti,
            'expires_in' => self::LAUNCH_TOKEN_TTL_SECONDS,
        ];
    }

    /**
     * Back-channel single-use redemption (`POST /internal/v1/crm/sibling/redeem-token`).
     *
     * @return array{
     *   access_token: string,
     *   token_type: string,
     *   expires_in: int,
     *   aud: string,
     *   claims: array<string, mixed>
     * }
     */
    #[\NoDiscard]
    public function redeemLaunchToken(
        string $launchToken,
        string $expectedAudience,
        string $expectedNonce,
        ?string $expectedAccountId = null,
    ): array {
        if (! in_array($expectedAudience, [self::DEFAULT_AIFINA_AUDIENCE, self::MCP_AIFINA_AUDIENCE], true)) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'auth.sibling_token_audience_mismatch',
                detail: sprintf('Expected audience "%s" is not an allowlisted sibling RFC 8707 resource.', $expectedAudience),
                httpStatusOverride: 401,
            );
        }

        $now = $this->nowUtc();
        $nowUnix = $now->getTimestamp();

        $verified = $this->tokenIssuer->verifyLaunchToken($launchToken, $expectedAudience, $nowUnix);
        $iat = $verified['iat'] ?? null;
        $exp = $verified['exp'] ?? null;
        if (
            ! is_int($iat)
            || ! is_int($exp)
            || ($exp - $iat) < 1
            || ($exp - $iat) > self::LAUNCH_TOKEN_TTL_SECONDS
            || $nowUnix < ($iat - self::CLOCK_SKEW_SECONDS)
            || $nowUnix >= $exp
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'auth.sibling_launch_window_invalid',
                detail: 'Sibling launch token TTL or validity window is outside the 60s contract.',
                httpStatusOverride: 401,
            );
        }

        $jti = (string) ($verified['jti'] ?? '');
        $tokenNonce = (string) ($verified['nonce'] ?? '');
        $actorUserId = (string) ($verified['sub'] ?? '');

        if ($jti === '' || $expectedNonce === '' || ! hash_equals($tokenNonce, $expectedNonce)) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'auth.sibling_launch_nonce_mismatch',
                detail: 'Launch token nonce mismatch or missing jti.',
                httpStatusOverride: 401,
            );
        }

        /** @var mixed $launchBlock */
        $launchBlock = $verified['flexcrm_launch'] ?? null;
        if (! is_array($launchBlock)) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'auth.sibling_launch_claims_missing',
                detail: 'Launch token is missing flexcrm_launch context.',
                httpStatusOverride: 401,
            );
        }

        $accountId = (string) ($launchBlock['account_id'] ?? '');
        $installedAppId = (string) ($launchBlock['installed_app_id'] ?? '');
        $appSlug = (string) ($launchBlock['app_slug'] ?? '');

        if ($accountId === '') {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'auth.sibling_launch_claims_missing',
                detail: 'Launch token is missing account_id claim.',
                httpStatusOverride: 401,
            );
        }

        // S08 tenant binding: reject cross-tenant token redemption BEFORE touching {authz:<account_id>} JTI store!
        if ($expectedAccountId !== null && ! hash_equals($expectedAccountId, $accountId)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'auth.sibling_tenant_mismatch',
                detail: 'Launch token account_id does not match bound OperationContext account_id (S08).',
                context: ['expected_account_id' => $expectedAccountId, 'token_account_id' => $accountId],
                httpStatusOverride: 403,
            );
        }

        $activeCompanyId = (string) ($launchBlock['active_company_id'] ?? '');
        $visibleCompanyIds = is_array($launchBlock['visible_company_ids'] ?? null)
            ? array_values(array_filter(
                $launchBlock['visible_company_ids'],
                static fn (mixed $id): bool => is_string($id) && $id !== '',
            ))
            : [];
        if ($activeCompanyId === '' || ! in_array($activeCompanyId, $visibleCompanyIds, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'vertical_host.active_company_required',
                detail: 'Sibling launch token is missing an active company inside the visible company set.',
                httpStatusOverride: 403,
            );
        }

        $activeRoleId = (string) ($launchBlock['active_role_id'] ?? '');
        if ($actorUserId === '' || $activeRoleId === '' || hash_equals($actorUserId, $activeRoleId)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'vertical_host.active_role_required',
                detail: 'Sibling launch token is missing an explicit active_role_id distinct from sub.',
                httpStatusOverride: 403,
            );
        }

        if ($installedAppId === '' || $appSlug === '') {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'auth.sibling_launch_claims_missing',
                detail: 'Launch token is missing installed_app_id or app_slug claim.',
                httpStatusOverride: 401,
            );
        }

        $app = $this->requireReadableInstalledApp($accountId, $appSlug);
        if (! hash_equals($app->id, $installedAppId)) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'vertical_host.app_binding_mismatch',
                detail: 'Launch token installed_app_id does not match the active installation.',
                context: ['app_slug' => $appSlug],
                httpStatusOverride: 409,
            );
        }

        // Atomic single-use JTI consumption: second redeem MUST fail closed with 401!
        $consumedNonce = ($this->launchJtiAtomicConsumer)(self::jtiRedisKey($accountId, $jti));
        if ($consumedNonce === null || ! hash_equals($consumedNonce, $expectedNonce)) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'auth.sibling_launch_token_replayed',
                detail: 'Single-use sibling launch_token has already been redeemed or expired.',
                context: ['jti' => $jti],
                httpStatusOverride: 401,
            );
        }

        $currentGrantEpoch = $this->readAppGrantEpoch($accountId, $app->id);
        $issuedGrantEpoch = (int) ($launchBlock['app_grant_epoch'] ?? 0);
        if ($currentGrantEpoch > $issuedGrantEpoch) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'auth.sibling_grant_epoch_revoked',
                detail: 'Sibling app grant epoch has advanced since launch_token issuance.',
                context: ['issued_epoch' => $issuedGrantEpoch, 'current_epoch' => $currentGrantEpoch],
                httpStatusOverride: 401,
            );
        }

        $isOverQuotaDegraded = ((bool) ($launchBlock['seat_read_only_over_quota'] ?? false))
            || $app->lifecycleState === AppLifecycleState::GraceOverQuota;

        $rawScopes = is_array($launchBlock['candidate_scopes'] ?? null) ? $launchBlock['candidate_scopes'] : [];
        $grantedScopes = [];
        foreach ($rawScopes as $scope) {
            if (! is_string($scope) || $scope === '') {
                continue;
            }
            if ($isOverQuotaDegraded && in_array($scope, self::MUTATING_AIFINA_SCOPES, true)) {
                continue;
            }
            $grantedScopes[] = $scope;
        }
        $grantedScopes = array_values(array_unique($grantedScopes));

        $seatAccessMode = $isOverQuotaDegraded ? 'read_only_degraded' : 'read_write';
        $epochsBlock = is_array($launchBlock['epochs'] ?? null) ? $launchBlock['epochs'] : [];

        $oboClaims = [
            'iss' => 'https://identity.flex1.ru',
            'sub' => $actorUserId,
            'aud' => $expectedAudience,
            'jti' => UuidV7::generate(),
            'iat' => $nowUnix,
            'exp' => $nowUnix + self::OBO_ACCESS_TOKEN_TTL_SECONDS,
            'act' => [
                'sub' => 'service:crm.vertical_host',
            ],
            'flexcrm' => [
                'account_id' => $accountId,
                'active_company_id' => $activeCompanyId,
                'visible_company_ids' => $visibleCompanyIds,
                'company_mode' => (string) ($launchBlock['company_mode'] ?? 'single'),
                'active_role_id' => $activeRoleId,
                'tariff_slot' => (string) ($launchBlock['tariff_slot'] ?? self::TARIFF_SLOT_ACCOUNTING),
                'app_seat_allocation_id' => (string) ($launchBlock['app_seat_allocation_id'] ?? ''),
                'seat_access_mode' => $seatAccessMode,
                'epochs' => [
                    'rev_epoch' => (int) ($epochsBlock['rev_epoch'] ?? 1),
                    'policy_epoch' => (int) ($epochsBlock['policy_epoch'] ?? 1),
                    'role_epoch' => (int) ($epochsBlock['role_epoch'] ?? 1),
                    'app_seat_epoch' => (int) ($epochsBlock['app_seat_epoch'] ?? 1),
                    'app_grant_epoch' => $issuedGrantEpoch,
                ],
                'granted_scopes' => $grantedScopes,
            ],
        ];

        $accessToken = $this->tokenIssuer->issueOboAccessToken($oboClaims);

        // Re-verify installation readability and grant epoch before handing back the minted OBO token (C36a).
        if (
            ! $this->isInstalledAppReadable($accountId, $appSlug, $installedAppId)
            || $this->readAppGrantEpoch($accountId, $app->id) > $issuedGrantEpoch
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'auth.sibling_grant_epoch_revoked',
                detail: 'Sibling app grant epoch or installation state changed before OBO token handoff.',
                httpStatusOverride: 401,
            );
        }

        return [
            'access_token' => $accessToken,
            'token_type' => 'Bearer',
            'expires_in' => self::OBO_ACCESS_TOKEN_TTL_SECONDS,
            'aud' => $expectedAudience,
            'claims' => $oboClaims,
        ];
    }

    /**
     * Issues a dedicated RFC 8707 short-lived OBO token for internal `McpHub -> Proxyma -> iFina MCP` (`aud = .../mcp`).
     *
     * @param list<string> $activeCapabilities
     */
    #[\NoDiscard]
    public function issueMcpResourceToken(
        OperationContext $ctx,
        string $seatAllocationId,
        array $activeCapabilities,
        int $nowMonotonicNs,
        int $revEpoch = 1,
        int $roleEpoch = 1,
        int $appSeatEpoch = 1,
        bool $seatReadOnlyOverQuota = false,
    ): string {
        if ($ctx->channel === 'rest') {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'auth.sibling_audience_override_forbidden',
                detail: 'Internal MCP resource tokens cannot be minted directly from REST callers (RFC 8707).',
                httpStatusOverride: 403,
            );
        }

        $remainingMs = $ctx->remainingBudgetMs($nowMonotonicNs);
        if ($remainingMs <= 0) {
            throw new DomainProblem(
                category: ProblemCategory::Timeout,
                errorCode: 'wire.deadline_exceeded',
                detail: 'Monotonic deadline budget exhausted before issuing sibling MCP token (S03).',
                httpStatusOverride: 504,
            );
        }

        $launched = $this->issueLaunchToken(
            ctx: $ctx,
            appSlug: 'aifina',
            placementCode: 'aifina_main_nav',
            activeCapabilities: $activeCapabilities,
            seatAllocationId: $seatAllocationId,
            revEpoch: $revEpoch,
            roleEpoch: $roleEpoch,
            appSeatEpoch: $appSeatEpoch,
            seatReadOnlyOverQuota: $seatReadOnlyOverQuota,
            audienceOverride: self::MCP_AIFINA_AUDIENCE,
            allowMcpAudience: true,
        );

        $redeemed = $this->redeemLaunchToken(
            launchToken: $launched['launch_token'],
            expectedAudience: self::MCP_AIFINA_AUDIENCE,
            expectedNonce: $launched['nonce'],
            expectedAccountId: $ctx->accountId->value,
        );

        return $redeemed['access_token'];
    }

    /**
     * Immediately bumps `{authz:<acc>}:app_grant_epoch:<installed_app_id>`, persists `queued`
     * revocation intent by `eventId` and version, and dispatches Standard Webhooks 1.0
     * `flexcrm.sibling.session_revoked.v1` via `Proxyma` (`C36b`, `Z281`).
     *
     * Distinguishes `queued`, `delivered_unconfirmed` (HTTP 2xx without receiver `applied: true`),
     * `applied` / `superseded_by_newer_grant` (confirmed by receiver), `delivery_failed`, and
     * `delivery_uncertain` (timeout/network loss requiring reconciliation).
     *
     * @return array{
     *   event: ExternalSessionRevokedV1,
     *   event_id: string,
     *   new_app_grant_epoch: int,
     *   delivery_id: string,
     *   delivered: bool,
     *   applied: bool,
     *   duplicate: bool,
     *   needs_reconciliation: bool,
     *   state: string,
     *   receipt_status: ?string,
     *   attempts: int
     * }
     */
    #[\NoDiscard]
    public function revokeSessions(
        OperationContext $ctx,
        string $appSlug,
        string $subjectUserId,
        string $reasonCode,
        int $minValidAppSeatEpoch,
        int $minValidRoleEpoch,
        int $revEpoch = 1,
        ?int $mappingVersion = null,
        ?int $assignmentEpoch = null,
        ?string $seatAllocationId = null,
        ?int $seatEpoch = null,
        ?string $companyId = null,
        ?string $activeRoleId = null,
        ?int $aifinaPolicyEpoch = null,
    ): array {
        $accountId = $ctx->accountId->value;
        $installed = $this->installedApps->findBySlug($accountId, $appSlug);
        if ($installed === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'vertical_host.app_not_installed',
                detail: sprintf('Sibling application "%s" is not installed for this account.', $appSlug),
            );
        }

        // Role revocation alone must never advance the purchased app seat counter (C36a, host.md §3).
        if (
            $seatEpoch !== null
            && in_array($reasonCode, ['role_revoked', 'role_changed'], true)
            && $minValidAppSeatEpoch > $seatEpoch
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'vertical_host.role_revocation_must_not_bump_seat_epoch',
                detail: 'Role revocation must not increment min_valid_app_seat_epoch above the current seat epoch.',
                httpStatusOverride: 422,
            );
        }

        $epochKey = self::appGrantEpochRedisKey($accountId, $installed->id);
        $newGrantEpoch = ($this->grantEpochIncrementer)($epochKey);
        $now = $this->nowUtc();
        $nowUnix = $now->getTimestamp();

        $event = new ExternalSessionRevokedV1(
            eventId: UuidV7::generate(),
            accountId: $accountId,
            actorUserId: $subjectUserId,
            appSlug: $installed->slug,
            installedAppId: $installed->id,
            reasonCode: $reasonCode,
            minValidAppSeatEpoch: $minValidAppSeatEpoch,
            minValidRoleEpoch: $minValidRoleEpoch,
            revEpoch: $revEpoch,
            policyEpoch: $ctx->policyEpoch,
            occurredAt: $now,
            appGrantEpoch: $newGrantEpoch,
            companyId: $companyId,
            activeRoleId: $activeRoleId,
            mappingVersion: $mappingVersion,
            assignmentEpoch: $assignmentEpoch,
            seatAllocationId: $seatAllocationId,
            seatEpoch: $seatEpoch,
            aifinaPolicyEpoch: $aifinaPolicyEpoch,
        );

        $record = [
            'event_id' => $event->eventId,
            'delivery_id' => 'msg_'.$event->eventId,
            'account_id' => $event->accountId,
            'actor_user_id' => $event->actorUserId,
            'installed_app_id' => $event->installedAppId,
            'app_slug' => $event->appSlug,
            'reason_code' => $event->reasonCode,
            'app_grant_epoch' => $newGrantEpoch,
            'min_valid_app_seat_epoch' => $event->minValidAppSeatEpoch,
            'min_valid_role_epoch' => $event->minValidRoleEpoch,
            'rev_epoch' => $event->revEpoch,
            'policy_epoch' => $event->policyEpoch,
            'occurred_at_unix' => $nowUnix,
            'company_id' => $event->companyId,
            'active_role_id' => $event->activeRoleId,
            'mapping_version' => $event->mappingVersion,
            'assignment_epoch' => $event->assignmentEpoch,
            'seat_allocation_id' => $event->seatAllocationId,
            'seat_epoch' => $event->seatEpoch,
            'aifina_policy_epoch' => $event->aifinaPolicyEpoch,
            'state' => 'queued',
            'delivered' => false,
            'applied' => false,
            'duplicate' => false,
            'needs_reconciliation' => false,
            'receipt_status' => null,
            'affected_grants' => null,
            'preserved_newer_grants' => null,
            'last_error_code' => null,
            'last_http_status' => null,
            'attempts' => 0,
            'queued_at_unix' => $nowUnix,
            'updated_at_unix' => $nowUnix,
        ];
        // Persist queued intent before outbound webhook I/O (S04/S05).
        $this->saveRevocationRecord($event->eventId, $record);

        // Immediately close & purge active and staging projection copies locally before remote webhook I/O (C62c, S04).
        if ($this->projectionRevocationPurger !== null) {
            ($this->projectionRevocationPurger)($event, $ctx);
        }

        return $this->dispatchAndRecordRevocation($event, $record, $ctx);
    }

    /**
     * Reconciles or retries delivery for an existing revocation `eventId` without bumping
     * `app_grant_epoch` or minting a new revocation event (`C36b`, `Z281`).
     *
     * @return array{
     *   event: ExternalSessionRevokedV1,
     *   event_id: string,
     *   new_app_grant_epoch: int,
     *   delivery_id: string,
     *   delivered: bool,
     *   applied: bool,
     *   duplicate: bool,
     *   needs_reconciliation: bool,
     *   state: string,
     *   receipt_status: ?string,
     *   attempts: int
     * }
     */
    #[\NoDiscard]
    public function retryRevocationDelivery(OperationContext $ctx, string $eventId): array
    {
        $record = $this->loadRevocationRecord($eventId);
        if ($record === null || ($record['account_id'] ?? null) !== $ctx->accountId->value) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'vertical_host.revocation_event_not_found',
                detail: 'Revocation event not found for this account.',
                httpStatusOverride: 404,
            );
        }

        $event = $this->hydrateRevocationEvent($record);
        if (($record['applied'] ?? false) === true) {
            return $this->formatRevocationResult($event, $record);
        }

        if ($this->revocationReceiptReader !== null) {
            try {
                $probe = ($this->revocationReceiptReader)($event, $ctx);
                if (($probe['applied'] ?? false) === true && $this->receiptMatchesEventId($probe, $event->eventId)) {
                    $record = $this->applyDeliveryOutcome($record, $event->eventId, $probe, $this->nowUtc()->getTimestamp());
                    $this->saveRevocationRecord($event->eventId, $record);

                    return $this->formatRevocationResult($event, $record);
                }
            } catch (Throwable) {
                // Fall through to idempotent retry with the exact same eventId.
            }
        }

        return $this->dispatchAndRecordRevocation($event, $record, $ctx);
    }

    /**
     * Returns sanitized, account-scoped revocation delivery statuses for operators.
     * Strictly omits invoice amounts, document numbers, deal IDs, tokens, and signatures.
     *
     * @return list<array<string, bool|int|string|null>>
     */
    #[\NoDiscard]
    public function listOperatorRevocationStatuses(OperationContext $ctx): array
    {
        $accountId = $ctx->accountId->value;
        $rawList = $this->revocationStateLister !== null
            ? ($this->revocationStateLister)($accountId)
            : array_values($this->inMemoryRevocationState->getArrayCopy());

        $out = [];
        foreach ($rawList as $rec) {
            if (($rec['account_id'] ?? null) !== $accountId) {
                continue;
            }
            $out[] = [
                'event_id' => (string) ($rec['event_id'] ?? ''),
                'installed_app_id' => (string) ($rec['installed_app_id'] ?? ''),
                'app_slug' => (string) ($rec['app_slug'] ?? ''),
                'reason_code' => (string) ($rec['reason_code'] ?? ''),
                'state' => (string) ($rec['state'] ?? 'queued'),
                'delivered' => (bool) ($rec['delivered'] ?? false),
                'applied' => (bool) ($rec['applied'] ?? false),
                'duplicate' => (bool) ($rec['duplicate'] ?? false),
                'needs_reconciliation' => (bool) ($rec['needs_reconciliation'] ?? false),
                'receipt_status' => isset($rec['receipt_status']) && is_string($rec['receipt_status']) ? $rec['receipt_status'] : null,
                'app_grant_epoch' => (int) ($rec['app_grant_epoch'] ?? 1),
                'min_valid_app_seat_epoch' => (int) ($rec['min_valid_app_seat_epoch'] ?? 1),
                'min_valid_role_epoch' => (int) ($rec['min_valid_role_epoch'] ?? 1),
                'rev_epoch' => (int) ($rec['rev_epoch'] ?? 1),
                'policy_epoch' => (int) ($rec['policy_epoch'] ?? 1),
                'mapping_version' => isset($rec['mapping_version']) && is_int($rec['mapping_version']) ? $rec['mapping_version'] : null,
                'assignment_epoch' => isset($rec['assignment_epoch']) && is_int($rec['assignment_epoch']) ? $rec['assignment_epoch'] : null,
                'seat_epoch' => isset($rec['seat_epoch']) && is_int($rec['seat_epoch']) ? $rec['seat_epoch'] : null,
                'attempts' => (int) ($rec['attempts'] ?? 0),
                'last_error_code' => isset($rec['last_error_code']) && is_string($rec['last_error_code']) ? $rec['last_error_code'] : null,
                'last_http_status' => isset($rec['last_http_status']) && is_int($rec['last_http_status']) ? $rec['last_http_status'] : null,
                'queued_at_unix' => (int) ($rec['queued_at_unix'] ?? 0),
                'updated_at_unix' => (int) ($rec['updated_at_unix'] ?? 0),
            ];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $record
     * @return array{
     *   event: ExternalSessionRevokedV1,
     *   event_id: string,
     *   new_app_grant_epoch: int,
     *   delivery_id: string,
     *   delivered: bool,
     *   applied: bool,
     *   duplicate: bool,
     *   needs_reconciliation: bool,
     *   state: string,
     *   receipt_status: ?string,
     *   attempts: int
     * }
     */
    private function dispatchAndRecordRevocation(
        ExternalSessionRevokedV1 $event,
        array $record,
        OperationContext $ctx,
    ): array {
        $record['attempts'] = ((int) ($record['attempts'] ?? 0)) + 1;
        $nowUnix = $this->nowUtc()->getTimestamp();

        try {
            $delivery = ($this->revocationWebhookSender)($event, $ctx);
            $record = $this->applyDeliveryOutcome($record, $event->eventId, $delivery, $nowUnix);
        } catch (DomainProblem $e) {
            if ($e->errorCode === 'vertical_host.external_io_inside_tx_forbidden') {
                $record['delivered'] = false;
                $record['applied'] = false;
                $record['needs_reconciliation'] = true;
                $record['state'] = 'delivery_uncertain';
                $record['last_error_code'] = $e->errorCode;
                $record['updated_at_unix'] = $nowUnix;
                $this->saveRevocationRecord($event->eventId, $record);
                throw $e;
            }
            $record['delivered'] = false;
            $record['applied'] = false;
            $record['needs_reconciliation'] = true;
            $record['state'] = 'delivery_uncertain';
            $record['last_error_code'] = 'revocation.delivery_uncertain';
            $record['updated_at_unix'] = $nowUnix;
        } catch (Throwable) {
            $record['delivered'] = false;
            $record['applied'] = false;
            $record['needs_reconciliation'] = true;
            $record['state'] = 'delivery_uncertain';
            $record['last_error_code'] = 'revocation.delivery_uncertain';
            $record['updated_at_unix'] = $nowUnix;
        }

        $this->saveRevocationRecord($event->eventId, $record);

        return $this->formatRevocationResult($event, $record);
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, mixed> $delivery
     * @return array<string, mixed>
     */
    private function applyDeliveryOutcome(
        array $record,
        string $eventId,
        array $delivery,
        int $nowUnix,
    ): array {
        $delivered = (bool) ($delivery['delivered'] ?? false);
        $record['delivery_id'] = isset($delivery['delivery_id']) && is_string($delivery['delivery_id'])
            ? $delivery['delivery_id']
            : ('msg_'.$eventId);
        $record['delivered'] = $delivered;
        $record['last_http_status'] = isset($delivery['status_code']) && is_int($delivery['status_code'])
            ? $delivery['status_code']
            : ($delivered ? 200 : null);
        $record['updated_at_unix'] = $nowUnix;

        if (! $delivered) {
            $record['applied'] = false;
            $record['needs_reconciliation'] = true;
            $record['state'] = 'delivery_failed';
            $record['last_error_code'] = 'revocation.delivery_http_error';

            return $record;
        }

        $hasAppliedFlag = ($delivery['applied'] ?? false) === true;
        if (! $hasAppliedFlag) {
            $record['applied'] = false;
            $record['duplicate'] = false;
            $record['needs_reconciliation'] = true;
            $record['state'] = 'delivered_unconfirmed';
            $record['last_error_code'] = 'revocation.receipt_unconfirmed';

            return $record;
        }

        if (! $this->receiptMatchesEventId($delivery, $eventId)) {
            $record['applied'] = false;
            $record['needs_reconciliation'] = true;
            $record['state'] = 'delivery_uncertain';
            $record['last_error_code'] = 'revocation.receipt_event_id_mismatch';

            return $record;
        }

        $receiptStatus = isset($delivery['receipt_status']) && is_string($delivery['receipt_status'])
            ? $delivery['receipt_status']
            : 'applied';
        $record['applied'] = true;
        $record['duplicate'] = (bool) ($delivery['duplicate'] ?? false);
        $record['receipt_status'] = $receiptStatus;
        $record['affected_grants'] = isset($delivery['affected_grants']) && is_int($delivery['affected_grants'])
            ? $delivery['affected_grants']
            : null;
        $record['preserved_newer_grants'] = isset($delivery['preserved_newer_grants']) && is_int($delivery['preserved_newer_grants'])
            ? $delivery['preserved_newer_grants']
            : null;
        $record['needs_reconciliation'] = false;
        $record['last_error_code'] = null;
        $record['state'] = $receiptStatus === 'superseded_by_newer_grant'
            ? 'superseded_by_newer_grant'
            : 'applied';

        return $record;
    }

    /**
     * @param array<string, mixed> $delivery
     */
    private function receiptMatchesEventId(array $delivery, string $expectedEventId): bool
    {
        if (! isset($delivery['receipt_event_id'])) {
            return true;
        }

        return is_string($delivery['receipt_event_id'])
            && hash_equals($expectedEventId, $delivery['receipt_event_id']);
    }

    /**
     * @param array<string, mixed> $record
     * @return array{
     *   event: ExternalSessionRevokedV1,
     *   event_id: string,
     *   new_app_grant_epoch: int,
     *   delivery_id: string,
     *   delivered: bool,
     *   applied: bool,
     *   duplicate: bool,
     *   needs_reconciliation: bool,
     *   state: string,
     *   receipt_status: ?string,
     *   attempts: int
     * }
     */
    private function formatRevocationResult(ExternalSessionRevokedV1 $event, array $record): array
    {
        return [
            'event' => $event,
            'event_id' => $event->eventId,
            'new_app_grant_epoch' => (int) ($record['app_grant_epoch'] ?? 1),
            'delivery_id' => (string) ($record['delivery_id'] ?? ('msg_'.$event->eventId)),
            'delivered' => (bool) ($record['delivered'] ?? false),
            'applied' => (bool) ($record['applied'] ?? false),
            'duplicate' => (bool) ($record['duplicate'] ?? false),
            'needs_reconciliation' => (bool) ($record['needs_reconciliation'] ?? false),
            'state' => (string) ($record['state'] ?? 'queued'),
            'receipt_status' => isset($record['receipt_status']) && is_string($record['receipt_status'])
                ? $record['receipt_status']
                : null,
            'attempts' => (int) ($record['attempts'] ?? 0),
        ];
    }

    /**
     * @param array<string, mixed> $record
     */
    private function saveRevocationRecord(string $eventId, array $record): void
    {
        if ($this->revocationStateStore !== null) {
            ($this->revocationStateStore)($eventId, $record);

            return;
        }
        $this->inMemoryRevocationState->offsetSet($eventId, $record);
    }

    /**
     * @return ?array<string, mixed>
     */
    private function loadRevocationRecord(string $eventId): ?array
    {
        if ($this->revocationStateReader !== null) {
            return ($this->revocationStateReader)($eventId);
        }

        return $this->inMemoryRevocationState->offsetExists($eventId)
            ? $this->inMemoryRevocationState->offsetGet($eventId)
            : null;
    }

    /**
     * @param array<string, mixed> $record
     */
    private function hydrateRevocationEvent(array $record): ExternalSessionRevokedV1
    {
        $occurredAt = (new DateTimeImmutable('@'.((int) ($record['occurred_at_unix'] ?? 0))))
            ->setTimezone(new DateTimeZone('UTC'));

        return new ExternalSessionRevokedV1(
            eventId: (string) $record['event_id'],
            accountId: (string) $record['account_id'],
            actorUserId: (string) $record['actor_user_id'],
            appSlug: (string) $record['app_slug'],
            installedAppId: (string) $record['installed_app_id'],
            reasonCode: (string) $record['reason_code'],
            minValidAppSeatEpoch: (int) $record['min_valid_app_seat_epoch'],
            minValidRoleEpoch: (int) $record['min_valid_role_epoch'],
            revEpoch: (int) $record['rev_epoch'],
            policyEpoch: (int) $record['policy_epoch'],
            occurredAt: $occurredAt,
            appGrantEpoch: isset($record['app_grant_epoch']) && is_int($record['app_grant_epoch']) ? $record['app_grant_epoch'] : null,
            companyId: isset($record['company_id']) && is_string($record['company_id']) ? $record['company_id'] : null,
            activeRoleId: isset($record['active_role_id']) && is_string($record['active_role_id']) ? $record['active_role_id'] : null,
            mappingVersion: isset($record['mapping_version']) && is_int($record['mapping_version']) ? $record['mapping_version'] : null,
            assignmentEpoch: isset($record['assignment_epoch']) && is_int($record['assignment_epoch']) ? $record['assignment_epoch'] : null,
            seatAllocationId: isset($record['seat_allocation_id']) && is_string($record['seat_allocation_id']) ? $record['seat_allocation_id'] : null,
            seatEpoch: isset($record['seat_epoch']) && is_int($record['seat_epoch']) ? $record['seat_epoch'] : null,
            aifinaPolicyEpoch: isset($record['aifina_policy_epoch']) && is_int($record['aifina_policy_epoch']) ? $record['aifina_policy_epoch'] : null,
        );
    }

    #[\NoDiscard]
    public static function appGrantEpochRedisKey(string $accountId, string $installedAppId): string
    {
        return sprintf('{authz:%s}:app_grant_epoch:%s', $accountId, $installedAppId);
    }

    #[\NoDiscard]
    public static function jtiRedisKey(string $accountId, string $jti): string
    {
        return sprintf('{authz:%s}:sibling_launch_jti:%s', $accountId, $jti);
    }

    private function resolveAllowlistedAudience(
        ?string $audienceOverride,
        OperationContext $ctx,
        bool $allowMcpAudience,
    ): string {
        if ($audienceOverride === null || trim($audienceOverride) === '') {
            return self::DEFAULT_AIFINA_AUDIENCE;
        }

        if ($audienceOverride === self::DEFAULT_AIFINA_AUDIENCE && $ctx->channel !== 'rest') {
            return self::DEFAULT_AIFINA_AUDIENCE;
        }

        if (
            $audienceOverride === self::MCP_AIFINA_AUDIENCE
            && $allowMcpAudience
            && $ctx->channel !== 'rest'
            && in_array($ctx->channel, ['wire', 'mcp', 'in_process'], true)
        ) {
            return self::MCP_AIFINA_AUDIENCE;
        }

        throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'auth.sibling_audience_override_forbidden',
            detail: sprintf('Sibling RFC 8707 audience override "%s" is forbidden on channel "%s".', $audienceOverride, $ctx->channel),
            context: ['audience' => $audienceOverride, 'channel' => $ctx->channel],
            httpStatusOverride: 403,
        );
    }

    private function requireReadableInstalledApp(string $accountId, string $appSlug): InstalledApp
    {
        $installed = $this->installedApps->findBySlug($accountId, $appSlug);
        if ($installed === null || ! $installed->lifecycleState->allowsRead()) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'vertical_host.app_not_active',
                detail: sprintf('Sibling application "%s" is not installed in an active/readable state.', $appSlug),
                httpStatusOverride: 409,
            );
        }

        return $installed;
    }

    /**
     * @param list<string> $entitledFeatures
     */
    private function assertTariffAndPersonalSeat(
        InstalledApp $app,
        OperationContext $ctx,
        string $seatAllocationId,
        array $entitledFeatures,
        bool $isAccountOwner,
    ): void {
        $accountId = $ctx->accountId->value;
        if (! $this->tariffGate->hasFeature($accountId, $app->tariffSlot, true, $ctx->policyEpoch)) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.tariff_slot_required',
                detail: sprintf('Account does not hold an active "%s" tariff slot.', $app->tariffSlot),
                httpStatusOverride: 403,
            );
        }

        if (! in_array(self::FEATURE_AIFINA_FEDERATION, $entitledFeatures, true)) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.feature_required',
                detail: sprintf('Entitlement feature "%s" is required.', self::FEATURE_AIFINA_FEDERATION),
                httpStatusOverride: 403,
            );
        }

        if (! $ctx->hasLicensedAppSlot($app->tariffSlot) || trim($seatAllocationId) === '') {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.app_seat_required',
                detail: sprintf(
                    'Personal AppSeat for "%s" is required in access.acc_app_seat_assignments (account owner bypass is strictly forbidden).',
                    $app->tariffSlot,
                ),
                context: [
                    'app_slug' => $app->slug,
                    'tariff_slot' => $app->tariffSlot,
                    'is_account_owner' => $isAccountOwner,
                ],
                httpStatusOverride: 403,
            );
        }
    }

    /**
     * @param list<string> $grantedAifinaScopes
     */
    private function assertPlacementCapability(InstalledApp $app, string $placementCode, array $grantedAifinaScopes): void
    {
        $placements = $app->manifestSnapshot['placements'] ?? [];
        if (! is_array($placements) || $placements === [] || trim($placementCode) === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'vertical_host.unknown_placement_code',
                detail: sprintf('Placement "%s" is not declared in manifest for "%s".', $placementCode, $app->slug),
                context: ['app_slug' => $app->slug, 'placement_code' => $placementCode],
                httpStatusOverride: 422,
            );
        }

        foreach ($placements as $spec) {
            if (! is_array($spec) || ($spec['placement_code'] ?? '') !== $placementCode) {
                continue;
            }
            $requiredCaps = $spec['access_gate']['required_capabilities'] ?? [];
            if (! is_array($requiredCaps)) {
                return;
            }
            foreach ($requiredCaps as $reqCap) {
                if (is_string($reqCap) && $reqCap !== '' && ! in_array($reqCap, $grantedAifinaScopes, true)) {
                    throw new DomainProblem(
                        category: ProblemCategory::Authorization,
                        errorCode: 'access.placement_capability_denied',
                        detail: sprintf('Active role lacks capability "%s" required for placement "%s".', $reqCap, $placementCode),
                        httpStatusOverride: 403,
                    );
                }
            }

            return;
        }

        throw new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'vertical_host.unknown_placement_code',
            detail: sprintf('Placement "%s" is not declared in manifest for "%s".', $placementCode, $app->slug),
            context: ['app_slug' => $app->slug, 'placement_code' => $placementCode],
            httpStatusOverride: 422,
        );
    }

    #[\NoDiscard]
    public function currentAppGrantEpoch(string $accountId, string $installedAppId): int
    {
        return $this->readAppGrantEpoch($accountId, $installedAppId);
    }

    #[\NoDiscard]
    public function isInstalledAppReadable(string $accountId, string $appSlug, string $expectedInstalledAppId): bool
    {
        $installed = $this->installedApps->findBySlug($accountId, $appSlug);

        return $installed !== null
            && hash_equals($installed->id, $expectedInstalledAppId)
            && $installed->lifecycleState->allowsRead();
    }

    private function readAppGrantEpoch(string $accountId, string $installedAppId): int
    {
        return max(1, ($this->grantEpochReader)(self::appGrantEpochRedisKey($accountId, $installedAppId)));
    }

    private function nowUtc(): DateTimeImmutable
    {
        if ($this->clock !== null) {
            return ($this->clock)()->setTimezone(new DateTimeZone('UTC'));
        }

        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}

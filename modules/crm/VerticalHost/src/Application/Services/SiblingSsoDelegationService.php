<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Services;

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
     * @param Closure(string): int $grantEpochReader `(string $redisKey): int`
     * @param Closure(string): int $grantEpochIncrementer `(string $redisKey): int`
     * @param Closure(string, string, int): void $launchJtiStore `(string $redisKey, string $nonce, int $ttlSeconds): void`
     * @param Closure(string): ?string $launchJtiAtomicConsumer `(string $redisKey): ?string` (returns stored nonce once, null on replay)
     * @param Closure(ExternalSessionRevokedV1, OperationContext): array{delivery_id: string, delivered: bool} $revocationWebhookSender
     * @param ?Closure(): DateTimeImmutable $clock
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
                ],
                'granted_scopes' => $grantedScopes,
            ],
        ];

        $accessToken = $this->tokenIssuer->issueOboAccessToken($oboClaims);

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
     * Immediately bumps `{authz:<acc>}:app_grant_epoch:<installed_app_id>` and dispatches
     * Standard Webhooks 1.0 `flexcrm.sibling.session_revoked.v1` via `Proxyma`.
     *
     * @return array{
     *   event: ExternalSessionRevokedV1,
     *   new_app_grant_epoch: int,
     *   delivery_id: string,
     *   delivered: bool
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

        $epochKey = self::appGrantEpochRedisKey($accountId, $installed->id);
        $newGrantEpoch = ($this->grantEpochIncrementer)($epochKey);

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
            occurredAt: $this->nowUtc(),
        );

        $delivery = ($this->revocationWebhookSender)($event, $ctx);

        return [
            'event' => $event,
            'new_app_grant_epoch' => $newGrantEpoch,
            'delivery_id' => $delivery['delivery_id'],
            'delivered' => $delivery['delivered'],
        ];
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

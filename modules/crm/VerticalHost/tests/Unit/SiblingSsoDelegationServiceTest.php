<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Entitlements\EntitlementDecision;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\VerticalHost\Application\Actions\IssueSiblingLaunchTokenAction;
use FlexCrm\Modules\VerticalHost\Application\Actions\IssueSiblingLaunchTokenInput;
use FlexCrm\Modules\VerticalHost\Application\Actions\RedeemSiblingLaunchTokenAction;
use FlexCrm\Modules\VerticalHost\Application\Actions\RedeemSiblingLaunchTokenInput;
use FlexCrm\Modules\VerticalHost\Application\Actions\RevokeSiblingSessionsAction;
use FlexCrm\Modules\VerticalHost\Application\Actions\RevokeSiblingSessionsInput;
use FlexCrm\Modules\VerticalHost\Application\Services\SiblingSsoDelegationService;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\InstalledAppRepository;
use FlexCrm\Modules\VerticalHost\Domain\Entities\AppLifecycleEvent;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use FlexCrm\Modules\VerticalHost\Domain\Events\ExternalSessionRevokedV1;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppCode;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaFederatedModule;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\ProxymaSiblingGateway;
use FlexCrm\Modules\VerticalHost\Infrastructure\Security\Ed25519SiblingTokenIssuer;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SiblingSsoDelegationServiceTest extends TestCase
{
    private const string ACCOUNT_ID = '01960000-0000-7000-8000-000000000042';
    private const string FOREIGN_ACCOUNT_ID = '01960000-0000-7000-8000-000000000099';
    private const string COMPANY_ID = '01960000-0000-7000-8000-000000000201';
    private const string ACCOUNTANT_ID = '01960000-0000-7000-8000-000000000777';
    private const string OWNER_ID = '01960000-0000-7000-8000-000000000001';
    private const string ROLE_ID = '01960000-0000-7000-8000-000000000901';
    private const string SEAT_ALLOC_ID = '01960000-0000-7000-8000-000000008812';
    private const string TRACEPARENT = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

    #[Test]
    public function issuesSingleUse60sLaunchTokenAndRedeemsFor900sRfc8707OboAccessToken(): void
    {
        $now = new DateTimeImmutable('2026-12-04T09:00:00Z', new DateTimeZone('UTC'));
        $issuer = Ed25519SiblingTokenIssuer::generateForTesting();
        $installed = $this->makeInstalledAiFina(AppLifecycleState::Active, $now);

        /** @var array<string, int> $epochs */
        $epochs = [];
        /** @var array<string, string> $jtiStore */
        $jtiStore = [];

        $sso = $this->makeSsoService($installed, $issuer, $now, $epochs, $jtiStore);
        $ctx = $this->makeContext(self::ACCOUNTANT_ID, ['plan:base', 'app:accounting']);

        $issueAction = new IssueSiblingLaunchTokenAction(
            ssoService: $sso,
            seatContextResolver: static fn (): array => [
                'capabilities' => [
                    'aifina.ledger.read',
                    'aifina.reconciliation.read',
                    'aifina.reconciliation.manage',
                    'aifina.payments.draft',
                ],
                'seat_allocation_id' => self::SEAT_ALLOC_ID,
                'rev_epoch' => 5,
                'role_epoch' => 12,
                'app_seat_epoch' => 64,
                'seat_read_only_over_quota' => false,
                'is_account_owner' => false,
                'entitled_features' => [SiblingSsoDelegationService::FEATURE_AIFINA_FEDERATION],
            ],
        );

        $launched = $issueAction->execute(
            new IssueSiblingLaunchTokenInput(
                appSlug: 'aifina',
                placementCode: 'aifina_deal_postings_tab',
                entityRef: 'sales.deal:01960000-0000-7000-8000-000000000555',
            ),
            $ctx,
        );

        self::assertSame(60, $launched->expiresInSeconds);
        self::assertSame('https://aifina.internal.flex1.ru', $launched->audience);

        $redeemAction = new RedeemSiblingLaunchTokenAction($sso);
        $wireCtx = $this->makeContext(self::ACCOUNTANT_ID, ['plan:base', 'app:accounting'], 'wire', 'ai');
        $redeemed = $redeemAction->execute(
            new RedeemSiblingLaunchTokenInput(
                launchToken: $launched->launchToken,
                expectedAudience: 'https://aifina.internal.flex1.ru',
                nonce: $launched->nonce,
            ),
            $wireCtx,
        );

        self::assertSame(900, $redeemed->expiresInSeconds);
        self::assertSame('Bearer', $redeemed->tokenType);
        self::assertSame('read_write', $redeemed->seatAccessMode);
        self::assertSame('app:accounting', $redeemed->tariffSlot);
        self::assertSame(self::SEAT_ALLOC_ID, $redeemed->seatAllocationId);
        self::assertSame(5, $redeemed->revEpoch);
        self::assertSame(12, $redeemed->roleEpoch);
        self::assertSame(64, $redeemed->appSeatEpoch);

        $verifiedObo = $issuer->verifyOboAccessToken(
            $redeemed->accessToken,
            'https://aifina.internal.flex1.ru',
            $now->getTimestamp() + 10,
        );
        self::assertSame(self::ACCOUNTANT_ID, $verifiedObo['sub']);
        self::assertSame(['sub' => 'service:crm.vertical_host'], $verifiedObo['act']);
        self::assertArrayNotHasKey('crm_session_token', $verifiedObo);
        self::assertSame(self::COMPANY_ID, $verifiedObo['flexcrm']['active_company_id']);
        self::assertContains('aifina.payments.draft', $verifiedObo['flexcrm']['granted_scopes']);

        // Internal MCP channel can mint dedicated RFC 8707 `.../mcp` OBO token
        $mcpCtx = $this->makeContext(self::ACCOUNTANT_ID, ['plan:base', 'app:accounting'], 'mcp', 'ai');
        $mcpOboToken = $sso->issueMcpResourceToken(
            ctx: $mcpCtx,
            seatAllocationId: self::SEAT_ALLOC_ID,
            activeCapabilities: ['aifina.ledger.read'],
            nowMonotonicNs: 85_000_000_000,
        );
        $verifiedMcpObo = $issuer->verifyOboAccessToken(
            $mcpOboToken,
            SiblingSsoDelegationService::MCP_AIFINA_AUDIENCE,
            $now->getTimestamp() + 5,
        );
        self::assertSame(SiblingSsoDelegationService::MCP_AIFINA_AUDIENCE, $verifiedMcpObo['aud']);
    }

    #[Test]
    public function refusesLaunchAndRedeemWhenCompanyProofIsMissing(): void
    {
        $now = new DateTimeImmutable('2026-12-04T09:00:00Z', new DateTimeZone('UTC'));
        $issuer = Ed25519SiblingTokenIssuer::generateForTesting();
        $installed = $this->makeInstalledAiFina(AppLifecycleState::Active, $now);
        $epochs = [];
        $jtiStore = [];
        $sso = $this->makeSsoService($installed, $issuer, $now, $epochs, $jtiStore);
        $ctx = $this->makeContext(
            self::ACCOUNTANT_ID,
            ['plan:base', 'app:accounting'],
            companyId: null,
        );

        try {
            $_ = $sso->issueLaunchToken(
                ctx: $ctx,
                appSlug: 'aifina',
                placementCode: 'aifina_main_nav',
                activeCapabilities: ['aifina.ledger.read'],
                seatAllocationId: self::SEAT_ALLOC_ID,
            );
            self::fail('Expected a missing company proof to fail closed.');
        } catch (DomainProblem $e) {
            self::assertSame('vertical_host.active_company_required', $e->errorCode);
            self::assertSame(403, $e->httpStatus());
        }
        self::assertSame([], $jtiStore, 'A refused launch must not store a single-use jti.');

        $nonce = 'company-proof-missing-nonce';
        $forged = $issuer->issueLaunchToken([
            'iss' => Ed25519SiblingTokenIssuer::ISSUER,
            'sub' => self::ACCOUNTANT_ID,
            'aud' => 'https://aifina.internal.flex1.ru',
            'jti' => '01960000-0000-7000-8000-000000009001',
            'nonce' => $nonce,
            'iat' => $now->getTimestamp(),
            'exp' => $now->getTimestamp() + 60,
            'flexcrm_launch' => [
                'account_id' => self::ACCOUNT_ID,
                'active_company_id' => self::ACCOUNT_ID,
                'visible_company_ids' => [],
            ],
        ]);

        try {
            $_ = $sso->redeemLaunchToken(
                launchToken: $forged,
                expectedAudience: 'https://aifina.internal.flex1.ru',
                expectedNonce: $nonce,
                expectedAccountId: self::ACCOUNT_ID,
            );
            self::fail('Expected redeem of an account-id company claim to fail closed.');
        } catch (DomainProblem $e) {
            self::assertSame('vertical_host.active_company_required', $e->errorCode);
            self::assertSame(403, $e->httpStatus());
        }
        self::assertSame([], $jtiStore, 'Company-proof rejection must happen before the jti is consumed.');
    }

    #[Test]
    public function refusesLaunchWhenActiveCompanyIsMissingEvenWithVisibleCompanies(): void
    {
        $now = new DateTimeImmutable('2026-12-04T09:00:00Z', new DateTimeZone('UTC'));
        $issuer = Ed25519SiblingTokenIssuer::generateForTesting();
        $installed = $this->makeInstalledAiFina(AppLifecycleState::Active, $now);
        $epochs = [];
        $jtiStore = [];
        $sso = $this->makeSsoService($installed, $issuer, $now, $epochs, $jtiStore);

        $companyB = '01960000-0000-7000-8000-000000000202';
        $missingActiveCtx = new OperationContext(
            accountId: SdkUuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: null,
            companyMode: 'multi',
            visibleCompanyIds: [$companyB],
            actorUserId: SdkUuidV7::fromString(self::ACCOUNTANT_ID),
            activeRoleId: SdkUuidV7::fromString(self::ROLE_ID),
            orgScopeLtree: 'root.hq',
            licensedAppSlots: ['plan:base', 'app:accounting'],
            policyEpoch: 17,
            operationId: SdkUuidV7::fromString(UuidV7::generate()),
            idempotencyKey: 'idem-'.UuidV7::generate(),
            traceparent: self::TRACEPARENT,
            deadlineMonotonicNs: 90_000_000_000,
            channel: 'rest',
        );

        try {
            $_ = $sso->issueLaunchToken(
                ctx: $missingActiveCtx,
                appSlug: 'aifina',
                placementCode: 'aifina_main_nav',
                activeCapabilities: ['aifina.ledger.read'],
                seatAllocationId: self::SEAT_ALLOC_ID,
            );
            self::fail('Expected missing activeCompanyId with visible company B to fail closed.');
        } catch (DomainProblem $e) {
            self::assertSame('vertical_host.active_company_required', $e->errorCode);
            self::assertSame(403, $e->httpStatus());
        }
        self::assertSame([], $jtiStore, 'Refused launch must not store a jti when falling back to visibleCompanyIds[0] is blocked.');

        $explicitCtx = new OperationContext(
            accountId: SdkUuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: SdkUuidV7::fromString(self::COMPANY_ID),
            companyMode: 'multi',
            visibleCompanyIds: [$companyB, self::COMPANY_ID],
            actorUserId: SdkUuidV7::fromString(self::ACCOUNTANT_ID),
            activeRoleId: SdkUuidV7::fromString(self::ROLE_ID),
            orgScopeLtree: 'root.hq',
            licensedAppSlots: ['plan:base', 'app:accounting'],
            policyEpoch: 17,
            operationId: SdkUuidV7::fromString(UuidV7::generate()),
            idempotencyKey: 'idem-'.UuidV7::generate(),
            traceparent: self::TRACEPARENT,
            deadlineMonotonicNs: 90_000_000_000,
            channel: 'rest',
        );

        $launched = $sso->issueLaunchToken(
            ctx: $explicitCtx,
            appSlug: 'aifina',
            placementCode: 'aifina_main_nav',
            activeCapabilities: ['aifina.ledger.read'],
            seatAllocationId: self::SEAT_ALLOC_ID,
        );
        $redeemed = $sso->redeemLaunchToken(
            launchToken: $launched['launch_token'],
            expectedAudience: SiblingSsoDelegationService::DEFAULT_AIFINA_AUDIENCE,
            expectedNonce: $launched['nonce'],
            expectedAccountId: self::ACCOUNT_ID,
        );
        self::assertSame(self::COMPANY_ID, $redeemed['claims']['flexcrm']['active_company_id']);
        self::assertSame(self::ROLE_ID, $redeemed['claims']['flexcrm']['active_role_id']);
        self::assertSame([], $jtiStore);
    }

    #[Test]
    public function refusesLaunchAndRedeemWhenActiveRoleIsMissingOrEqualsActorUserId(): void
    {
        $now = new DateTimeImmutable('2026-12-04T09:00:00Z', new DateTimeZone('UTC'));
        $issuer = Ed25519SiblingTokenIssuer::generateForTesting();
        $installed = $this->makeInstalledAiFina(AppLifecycleState::Active, $now);
        $epochs = [];
        $jtiStore = [];
        $sso = $this->makeSsoService($installed, $issuer, $now, $epochs, $jtiStore);

        foreach ([null, SdkUuidV7::fromString(self::ACCOUNTANT_ID)] as $invalidRoleId) {
            $ctx = new OperationContext(
                accountId: SdkUuidV7::fromString(self::ACCOUNT_ID),
                activeCompanyId: SdkUuidV7::fromString(self::COMPANY_ID),
                companyMode: 'single',
                visibleCompanyIds: [self::COMPANY_ID],
                actorUserId: SdkUuidV7::fromString(self::ACCOUNTANT_ID),
                activeRoleId: $invalidRoleId,
                orgScopeLtree: 'root.hq',
                licensedAppSlots: ['plan:base', 'app:accounting'],
                policyEpoch: 17,
                operationId: SdkUuidV7::fromString(UuidV7::generate()),
                idempotencyKey: 'idem-'.UuidV7::generate(),
                traceparent: self::TRACEPARENT,
                deadlineMonotonicNs: 90_000_000_000,
                channel: 'rest',
            );

            try {
                $_ = $sso->issueLaunchToken(
                    ctx: $ctx,
                    appSlug: 'aifina',
                    placementCode: 'aifina_main_nav',
                    activeCapabilities: ['aifina.ledger.read'],
                    seatAllocationId: self::SEAT_ALLOC_ID,
                );
                self::fail('Expected missing or actor-substituted activeRoleId to fail closed.');
            } catch (DomainProblem $e) {
                self::assertSame('vertical_host.active_role_required', $e->errorCode);
                self::assertSame(403, $e->httpStatus());
            }
        }
        self::assertSame([], $jtiStore, 'Role rejection must not store a launch jti.');

        // Also reject forged launch tokens missing active_role_id or substituting sub BEFORE consuming jti
        foreach (['', self::ACCOUNTANT_ID] as $idx => $badRole) {
            $jti = sprintf('01960000-0000-7000-8000-00000000910%d', $idx);
            $nonce = 'role-proof-nonce-'.$idx;
            $jtiKey = SiblingSsoDelegationService::jtiRedisKey(self::ACCOUNT_ID, $jti);
            $jtiStore[$jtiKey] = $nonce;

            $forged = $issuer->issueLaunchToken([
                'iss' => Ed25519SiblingTokenIssuer::ISSUER,
                'sub' => self::ACCOUNTANT_ID,
                'aud' => SiblingSsoDelegationService::DEFAULT_AIFINA_AUDIENCE,
                'jti' => $jti,
                'nonce' => $nonce,
                'iat' => $now->getTimestamp(),
                'exp' => $now->getTimestamp() + 60,
                'flexcrm_launch' => [
                    'account_id' => self::ACCOUNT_ID,
                    'installed_app_id' => $installed->id,
                    'app_slug' => 'aifina',
                    'active_company_id' => self::COMPANY_ID,
                    'visible_company_ids' => [self::COMPANY_ID],
                    'active_role_id' => $badRole,
                    'app_grant_epoch' => 1,
                    'candidate_scopes' => ['aifina.ledger.read'],
                ],
            ]);

            try {
                $_ = $sso->redeemLaunchToken(
                    launchToken: $forged,
                    expectedAudience: SiblingSsoDelegationService::DEFAULT_AIFINA_AUDIENCE,
                    expectedNonce: $nonce,
                    expectedAccountId: self::ACCOUNT_ID,
                );
                self::fail('Expected forged launch token with invalid active_role_id to fail closed.');
            } catch (DomainProblem $e) {
                self::assertSame('vertical_host.active_role_required', $e->errorCode);
                self::assertSame(403, $e->httpStatus());
            }
            self::assertArrayHasKey($jtiKey, $jtiStore, 'Invalid role proof must fail before consuming jti.');
        }

        // Also reject forged launch token with mismatched installed_app_id BEFORE consuming jti
        $mismatchJti = '01960000-0000-7000-8000-000000009199';
        $mismatchNonce = 'app-binding-nonce';
        $mismatchKey = SiblingSsoDelegationService::jtiRedisKey(self::ACCOUNT_ID, $mismatchJti);
        $jtiStore[$mismatchKey] = $mismatchNonce;
        $mismatchedToken = $issuer->issueLaunchToken([
            'iss' => Ed25519SiblingTokenIssuer::ISSUER,
            'sub' => self::ACCOUNTANT_ID,
            'aud' => SiblingSsoDelegationService::DEFAULT_AIFINA_AUDIENCE,
            'jti' => $mismatchJti,
            'nonce' => $mismatchNonce,
            'iat' => $now->getTimestamp(),
            'exp' => $now->getTimestamp() + 60,
            'flexcrm_launch' => [
                'account_id' => self::ACCOUNT_ID,
                'installed_app_id' => '01960000-0000-7000-8000-000000000999',
                'app_slug' => 'aifina',
                'active_company_id' => self::COMPANY_ID,
                'visible_company_ids' => [self::COMPANY_ID],
                'active_role_id' => self::ROLE_ID,
                'app_grant_epoch' => 1,
                'candidate_scopes' => ['aifina.ledger.read'],
            ],
        ]);
        try {
            $_ = $sso->redeemLaunchToken(
                launchToken: $mismatchedToken,
                expectedAudience: SiblingSsoDelegationService::DEFAULT_AIFINA_AUDIENCE,
                expectedNonce: $mismatchNonce,
                expectedAccountId: self::ACCOUNT_ID,
            );
            self::fail('Expected mismatched installed_app_id to fail closed.');
        } catch (DomainProblem $e) {
            self::assertSame('vertical_host.app_binding_mismatch', $e->errorCode);
            self::assertSame(409, $e->httpStatus());
        }
        self::assertArrayHasKey($mismatchKey, $jtiStore, 'App binding mismatch must fail before consuming jti.');
    }

    #[Test]
    public function rejectsSessionTokenPassthroughUnknownPlacementAndAudienceOrNonceMismatch(): void
    {
        $now = new DateTimeImmutable('2026-12-04T09:00:00Z', new DateTimeZone('UTC'));
        $issuer = Ed25519SiblingTokenIssuer::generateForTesting();

        try {
            $_ = $issuer->issueLaunchToken([
                'iss' => Ed25519SiblingTokenIssuer::ISSUER,
                'sub' => self::ACCOUNTANT_ID,
                'aud' => 'https://aifina.internal.flex1.ru',
                'iat' => $now->getTimestamp(),
                'exp' => $now->getTimestamp() + 60,
                'crm_session_token' => 'secret-cookie',
            ]);
            self::fail('Expected Zero Token Passthrough guard to reject crm_session_token.');
        } catch (DomainProblem $e) {
            self::assertSame('auth.session_token_passthrough_forbidden', $e->errorCode);
            self::assertSame(403, $e->httpStatus());
        }

        $installed = $this->makeInstalledAiFina(AppLifecycleState::Active, $now);
        $epochs = [];
        $jtiStore = [];
        $sso = $this->makeSsoService($installed, $issuer, $now, $epochs, $jtiStore);
        $ctx = $this->makeContext(self::ACCOUNTANT_ID, ['plan:base', 'app:accounting']);

        try {
            $_ = $sso->issueLaunchToken(
                ctx: $ctx,
                appSlug: 'aifina',
                placementCode: 'aifina_undeclared_phantom_panel',
                activeCapabilities: ['aifina.ledger.read'],
                seatAllocationId: self::SEAT_ALLOC_ID,
            );
            self::fail('Expected unknown placementCode to fail closed with 422.');
        } catch (DomainProblem $e) {
            self::assertSame('vertical_host.unknown_placement_code', $e->errorCode);
            self::assertSame(422, $e->httpStatus());
        }

        $launched = $sso->issueLaunchToken(
            ctx: $ctx,
            appSlug: 'aifina',
            placementCode: 'aifina_main_nav',
            activeCapabilities: ['aifina.ledger.read'],
            seatAllocationId: self::SEAT_ALLOC_ID,
        );

        try {
            $_ = $sso->redeemLaunchToken(
                launchToken: $launched['launch_token'],
                expectedAudience: 'https://evil-partner.example/embed',
                expectedNonce: $launched['nonce'],
                expectedAccountId: self::ACCOUNT_ID,
            );
            self::fail('Expected RFC 8707 audience mismatch 401.');
        } catch (DomainProblem $e) {
            self::assertSame('auth.sibling_token_audience_mismatch', $e->errorCode);
            self::assertSame(401, $e->httpStatus());
        }

        try {
            $_ = $sso->redeemLaunchToken(
                launchToken: $launched['launch_token'],
                expectedAudience: 'https://aifina.internal.flex1.ru',
                expectedNonce: 'wrong-nonce',
                expectedAccountId: self::ACCOUNT_ID,
            );
            self::fail('Expected nonce mismatch 401.');
        } catch (DomainProblem $e) {
            self::assertSame('auth.sibling_launch_nonce_mismatch', $e->errorCode);
            self::assertSame(401, $e->httpStatus());
        }
    }

    #[Test]
    public function rejectsRestAudienceOverrideAndUnconfiguredSeatContextResolver(): void
    {
        $now = new DateTimeImmutable('2026-12-04T09:00:00Z', new DateTimeZone('UTC'));
        $issuer = Ed25519SiblingTokenIssuer::generateForTesting();
        $installed = $this->makeInstalledAiFina(AppLifecycleState::Active, $now);
        $epochs = [];
        $jtiStore = [];
        $sso = $this->makeSsoService($installed, $issuer, $now, $epochs, $jtiStore);
        $restCtx = $this->makeContext(self::ACCOUNTANT_ID, ['plan:base', 'app:accounting'], 'rest');

        // 1. Fail closed when `seatContextResolver` is unconfigured (`null`)
        $unconfiguredAction = new IssueSiblingLaunchTokenAction($sso, null);
        try {
            $_ = $unconfiguredAction->execute(
                new IssueSiblingLaunchTokenInput(appSlug: 'aifina', placementCode: 'aifina_main_nav'),
                $restCtx,
            );
            self::fail('Expected unconfigured seatContextResolver to fail closed.');
        } catch (DomainProblem $e) {
            self::assertSame('vertical_host.seat_context_resolver_unconfigured', $e->errorCode);
            self::assertSame(500, $e->httpStatus());
        }

        $configuredAction = new IssueSiblingLaunchTokenAction(
            ssoService: $sso,
            seatContextResolver: static fn (): array => [
                'capabilities' => ['aifina.ledger.read'],
                'seat_allocation_id' => self::SEAT_ALLOC_ID,
                'rev_epoch' => 1,
                'role_epoch' => 1,
                'app_seat_epoch' => 1,
                'seat_read_only_over_quota' => false,
                'is_account_owner' => false,
                'entitled_features' => [SiblingSsoDelegationService::FEATURE_AIFINA_FEDERATION],
            ],
        );

        // 2. REST caller attempting RFC 8707 audience injection (`.../mcp` or external URL) MUST fail with 403!
        foreach ([
            SiblingSsoDelegationService::MCP_AIFINA_AUDIENCE,
            SiblingSsoDelegationService::DEFAULT_AIFINA_AUDIENCE,
            'https://attacker.example/oauth',
        ] as $forbiddenRestOverride) {
            try {
                $_ = $configuredAction->execute(
                    new IssueSiblingLaunchTokenInput(
                        appSlug: 'aifina',
                        placementCode: 'aifina_main_nav',
                        audienceOverride: $forbiddenRestOverride,
                    ),
                    $restCtx,
                );
                self::fail(sprintf('Expected REST audienceOverride "%s" to be rejected.', $forbiddenRestOverride));
            } catch (DomainProblem $e) {
                self::assertSame('auth.sibling_audience_override_forbidden', $e->errorCode);
                self::assertSame(403, $e->httpStatus());
            }
        }

        // 3. Direct `issueMcpResourceToken()` from REST channel MUST also fail with 403!
        try {
            $_ = $sso->issueMcpResourceToken(
                ctx: $restCtx,
                seatAllocationId: self::SEAT_ALLOC_ID,
                activeCapabilities: ['aifina.ledger.read'],
                nowMonotonicNs: 85_000_000_000,
            );
            self::fail('Expected REST issueMcpResourceToken to be forbidden.');
        } catch (DomainProblem $e) {
            self::assertSame('auth.sibling_audience_override_forbidden', $e->errorCode);
            self::assertSame(403, $e->httpStatus());
        }

        // 4. Internal Wire `ai` cell caller IS permitted to request allowlisted `MCP_AIFINA_AUDIENCE`
        $aiWireCtx = $this->makeContext(self::ACCOUNTANT_ID, ['plan:base', 'app:accounting'], 'wire', 'ai');
        $mcpIssued = $configuredAction->execute(
            new IssueSiblingLaunchTokenInput(
                appSlug: 'aifina',
                placementCode: 'aifina_main_nav',
                audienceOverride: SiblingSsoDelegationService::MCP_AIFINA_AUDIENCE,
            ),
            $aiWireCtx,
        );
        self::assertSame(SiblingSsoDelegationService::MCP_AIFINA_AUDIENCE, $mcpIssued->audience);
    }

    #[Test]
    public function rejectsCrossTenantRedeemSiblingLaunchTokenActionWithoutConsumingJti(): void
    {
        $now = new DateTimeImmutable('2026-12-04T09:00:00Z', new DateTimeZone('UTC'));
        $issuer = Ed25519SiblingTokenIssuer::generateForTesting();
        $installed = $this->makeInstalledAiFina(AppLifecycleState::Active, $now);
        $epochs = [];
        $jtiStore = [];
        $sso = $this->makeSsoService($installed, $issuer, $now, $epochs, $jtiStore);

        $tenantACtx = $this->makeContext(self::ACCOUNTANT_ID, ['plan:base', 'app:accounting'], 'rest', null, self::ACCOUNT_ID);
        $launched = $sso->issueLaunchToken(
            ctx: $tenantACtx,
            appSlug: 'aifina',
            placementCode: 'aifina_main_nav',
            activeCapabilities: ['aifina.ledger.read'],
            seatAllocationId: self::SEAT_ALLOC_ID,
        );

        $redeemAction = new RedeemSiblingLaunchTokenAction($sso);
        $foreignWireCtx = $this->makeContext(self::ACCOUNTANT_ID, ['plan:base', 'app:accounting'], 'wire', 'ai', self::FOREIGN_ACCOUNT_ID);

        try {
            $_ = $redeemAction->execute(
                new RedeemSiblingLaunchTokenInput(
                    launchToken: $launched['launch_token'],
                    expectedAudience: SiblingSsoDelegationService::DEFAULT_AIFINA_AUDIENCE,
                    nonce: $launched['nonce'],
                ),
                $foreignWireCtx,
            );
            self::fail('Expected S08 cross-tenant launch_token redemption to be rejected with 403.');
        } catch (DomainProblem $e) {
            self::assertSame('auth.sibling_tenant_mismatch', $e->errorCode);
            self::assertSame(403, $e->httpStatus());
        }

        // Legitimate Tenant A Wire caller can still redeem because cross-tenant check ran BEFORE JTI consumption!
        $legitWireCtx = $this->makeContext(self::ACCOUNTANT_ID, ['plan:base', 'app:accounting'], 'wire', 'ai', self::ACCOUNT_ID);
        $redeemed = $redeemAction->execute(
            new RedeemSiblingLaunchTokenInput(
                launchToken: $launched['launch_token'],
                expectedAudience: SiblingSsoDelegationService::DEFAULT_AIFINA_AUDIENCE,
                nonce: $launched['nonce'],
            ),
            $legitWireCtx,
        );
        self::assertSame(900, $redeemed->expiresInSeconds);
    }

    #[Test]
    public function rejectsAccountOwnerWithoutPersonalAccountingAppSeatAndMissingTariffSlot(): void
    {
        $now = new DateTimeImmutable('2026-12-04T09:00:00Z', new DateTimeZone('UTC'));
        $issuer = Ed25519SiblingTokenIssuer::generateForTesting();
        $installed = $this->makeInstalledAiFina(AppLifecycleState::Active, $now);
        $epochs = [];
        $jtiStore = [];

        // Missing account-level tariff slot on `TariffGatePort` -> 403 entitlements.tariff_slot_required
        $ssoNoTariff = $this->makeSsoService($installed, $issuer, $now, $epochs, $jtiStore, null, false);
        $accountantCtx = $this->makeContext(self::ACCOUNTANT_ID, ['plan:base', 'app:accounting']);
        try {
            $_ = $ssoNoTariff->issueLaunchToken(
                ctx: $accountantCtx,
                appSlug: 'aifina',
                placementCode: 'aifina_main_nav',
                activeCapabilities: ['aifina.ledger.read'],
                seatAllocationId: self::SEAT_ALLOC_ID,
            );
            self::fail('Expected TariffGatePort denial to reject launch token.');
        } catch (DomainProblem $e) {
            self::assertSame('entitlements.tariff_slot_required', $e->errorCode);
            self::assertSame(403, $e->httpStatus());
        }

        // Account owner without personal `app:accounting` seat -> 403 entitlements.app_seat_required
        $sso = $this->makeSsoService($installed, $issuer, $now, $epochs, $jtiStore);
        $ownerCtxWithoutSeat = $this->makeContext(self::OWNER_ID, ['plan:base']);

        $this->expectException(DomainProblem::class);
        try {
            $_ = $sso->issueLaunchToken(
                ctx: $ownerCtxWithoutSeat,
                appSlug: 'aifina',
                placementCode: 'aifina_main_nav',
                activeCapabilities: ['aifina.ledger.read', 'org.account.manage_ownership'],
                seatAllocationId: '',
                isAccountOwner: true,
            );
        } catch (DomainProblem $e) {
            self::assertSame('entitlements.app_seat_required', $e->errorCode);
            self::assertSame(403, $e->httpStatus());
            throw $e;
        }
    }

    #[Test]
    public function graceOverQuotaDegradesSeatAccessModeAndStripsWriteScopes(): void
    {
        $now = new DateTimeImmutable('2026-12-04T09:00:00Z', new DateTimeZone('UTC'));
        $issuer = Ed25519SiblingTokenIssuer::generateForTesting();
        $installed = $this->makeInstalledAiFina(AppLifecycleState::GraceOverQuota, $now);
        $epochs = [];
        $jtiStore = [];
        $sso = $this->makeSsoService($installed, $issuer, $now, $epochs, $jtiStore);
        $ctx = $this->makeContext(self::ACCOUNTANT_ID, ['plan:base', 'app:accounting']);

        $launched = $sso->issueLaunchToken(
            ctx: $ctx,
            appSlug: 'aifina',
            placementCode: 'aifina_main_nav',
            activeCapabilities: [
                'aifina.ledger.read',
                'aifina.reconciliation.read',
                'aifina.reconciliation.manage',
                'aifina.payments.draft',
                'aifina.settings.manage',
            ],
            seatAllocationId: self::SEAT_ALLOC_ID,
            seatReadOnlyOverQuota: true,
        );

        $redeemed = $sso->redeemLaunchToken(
            launchToken: $launched['launch_token'],
            expectedAudience: 'https://aifina.internal.flex1.ru',
            expectedNonce: $launched['nonce'],
            expectedAccountId: self::ACCOUNT_ID,
        );

        $flex = $redeemed['claims']['flexcrm'];
        self::assertSame('read_only_degraded', $flex['seat_access_mode']);
        self::assertSame(['aifina.ledger.read', 'aifina.reconciliation.read'], $flex['granted_scopes']);
    }

    #[Test]
    public function revocationBumpsGrantEpochInvalidatesPendingLaunchTokensAndSignsStandardWebhook(): void
    {
        $now = new DateTimeImmutable('2026-12-04T09:00:00Z', new DateTimeZone('UTC'));
        $issuer = Ed25519SiblingTokenIssuer::generateForTesting();
        $installed = $this->makeInstalledAiFina(AppLifecycleState::Active, $now);
        $epochs = [];
        $jtiStore = [];

        /** @var list<array<string, mixed>> $dispatchedRequests */
        $dispatchedRequests = [];
        $secret = 'whsec_test_aifina_sibling_secret_key_32b';
        $txLevel = 0;

        $dbGuardStub = new class($txLevel) implements ConnectionInterface
        {
            public function __construct(public int &$level) {}
            public function transactionLevel(): int { return $this->level; }
            public function table($table, $as = null) { throw new \BadMethodCallException(); }
            public function raw($value) { throw new \BadMethodCallException(); }
            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed { return null; }
            public function scalar($query, $bindings = [], $useReadPdo = true): mixed { return null; }
            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array { return []; }
            public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): \Generator { yield from []; }
            public function insert($query, $bindings = []): bool { return true; }
            public function update($query, $bindings = []): int { return 0; }
            public function delete($query, $bindings = []): int { return 0; }
            public function statement($query, $bindings = []): bool { return true; }
            public function affectingStatement($query, $bindings = []): int { return 0; }
            public function unprepared($query): bool { return true; }
            public function prepareBindings(array $bindings): array { return $bindings; }
            public function transaction(Closure $callback, $attempts = 1): mixed { return $callback($this); }
            public function beginTransaction(): void { ++$this->level; }
            public function commit(): void { --$this->level; }
            public function rollBack($toLevel = null): void { $this->level = 0; }
            public function pretend(Closure $callback): array { return []; }
            public function getDatabaseName(): string { return 'acc_test'; }
        };

        $gateway = new ProxymaSiblingGateway(
            transport: static function (array $req) use (&$dispatchedRequests): array {
                $dispatchedRequests[] = $req;

                return ['status' => 202, 'body' => ['accepted' => true]];
            },
            webhookSigningSecret: $secret,
            db: $dbGuardStub,
        );

        $sso = $this->makeSsoService(
            $installed,
            $issuer,
            $now,
            $epochs,
            $jtiStore,
            static function (ExternalSessionRevokedV1 $ev, OperationContext $c) use ($gateway, $now): array {
                $res = $gateway->deliverSessionRevokedWebhook(
                    event: $ev,
                    deadlineMonotonicNs: $c->deadlineMonotonicNs,
                    nowMonotonicNs: $c->deadlineMonotonicNs - 3_000_000_000,
                    unixTimestamp: $now->getTimestamp(),
                );

                return ['delivery_id' => $res['delivery_id'], 'delivered' => $res['delivered']];
            },
        );

        $ctx = $this->makeContext(self::ACCOUNTANT_ID, ['plan:base', 'app:accounting']);
        $launchedBeforeRevoke = $sso->issueLaunchToken(
            ctx: $ctx,
            appSlug: 'aifina',
            placementCode: 'aifina_main_nav',
            activeCapabilities: ['aifina.ledger.read'],
            seatAllocationId: self::SEAT_ALLOC_ID,
        );

        $revokeAction = new RevokeSiblingSessionsAction($sso);
        $revokedOut = $revokeAction->execute(
            new RevokeSiblingSessionsInput(
                appSlug: 'aifina',
                subjectUserId: self::ACCOUNTANT_ID,
                reasonCode: 'seat_revoked',
                minValidAppSeatEpoch: 65,
                minValidRoleEpoch: 12,
                revEpoch: 6,
            ),
            $ctx,
        );

        self::assertTrue($revokedOut->delivered);
        self::assertSame(2, $revokedOut->newAppGrantEpoch);
        self::assertSame(ExternalSessionRevokedV1::EVENT_TYPE, $revokedOut->eventType);
        self::assertCount(1, $dispatchedRequests);
        self::assertStringStartsWith('v1,', $dispatchedRequests[0]['headers']['webhook-signature']);

        // Pending launch_token issued at epoch 1 must now fail closed with 401!
        try {
            $_ = $sso->redeemLaunchToken(
                launchToken: $launchedBeforeRevoke['launch_token'],
                expectedAudience: 'https://aifina.internal.flex1.ru',
                expectedNonce: $launchedBeforeRevoke['nonce'],
                expectedAccountId: self::ACCOUNT_ID,
            );
            self::fail('Expected revoked grant epoch to block pending launch_token redemption.');
        } catch (DomainProblem $e) {
            self::assertSame('auth.sibling_grant_epoch_revoked', $e->errorCode);
            self::assertSame(401, $e->httpStatus());
        }

        // S04 check: ProxymaSiblingGateway rejects webhook I/O inside an open DB transaction
        $dbGuardStub->beginTransaction();
        try {
            $_ = $revokeAction->execute(
                new RevokeSiblingSessionsInput('aifina', self::ACCOUNTANT_ID, 'seat_revoked', 66, 12),
                $ctx,
            );
            self::fail('Expected S04 external I/O inside DB transaction failure.');
        } catch (DomainProblem $e) {
            self::assertSame('vertical_host.external_io_inside_tx_forbidden', $e->errorCode);
        } finally {
            $dbGuardStub->rollBack();
        }
    }

    /**
     * @param array<string, int> $epochs
     * @param array<string, string> $jtiStore
     */
    private function makeSsoService(
        InstalledApp $app,
        Ed25519SiblingTokenIssuer $issuer,
        DateTimeImmutable $now,
        array &$epochs,
        array &$jtiStore,
        ?Closure $webhookSender = null,
        bool $tariffSlotAllowed = true,
    ): SiblingSsoDelegationService {
        $repo = new readonly class($app) implements InstalledAppRepository
        {
            public function __construct(private InstalledApp $app) {}
            public function findBySlug(string $accountId, string $slug): ?InstalledApp
            {
                return ($this->app->accountId === $accountId && $this->app->slug === $slug) ? $this->app : null;
            }
            public function findByAppCode(string $accountId, string $appCode): ?InstalledApp
            {
                return ($this->app->accountId === $accountId && $this->app->appCode->value === $appCode) ? $this->app : null;
            }
            public function listForAccount(string $accountId): array
            {
                return $this->app->accountId === $accountId ? [$this->app] : [];
            }
            public function save(InstalledApp $app): void {}
            public function appendLifecycleEvent(AppLifecycleEvent $event): void {}
        };

        $tariffGate = new readonly class($tariffSlotAllowed) implements TariffGatePort
        {
            public function __construct(private bool $allowed) {}
            public function withinRequest(Closure $work): mixed
            {
                return $work($this);
            }
            public function hasFeature(string $accountId, string $featureKey, bool $write = false, int $minimumEpoch = 1): bool
            {
                return $this->allowed;
            }
            public function requireFeature(string $accountId, string $featureKey, bool $write = false, int $minimumEpoch = 1): EntitlementDecision
            {
                if (! $this->allowed) {
                    throw new RuntimeException('Tariff slot disabled.');
                }

                return new EntitlementDecision(true, $minimumEpoch, 'ok');
            }
            public function limitFor(string $accountId, string $quotaKey, bool $write = false, int $minimumEpoch = 1, bool $localEntityCap = false): ?string
            {
                return null;
            }
        };

        $resolvedWebhookSender = $webhookSender ?? static fn (ExternalSessionRevokedV1 $ev): array => [
            'delivery_id' => 'msg_'.$ev->eventId,
            'delivered' => true,
        ];

        return new SiblingSsoDelegationService(
            installedApps: $repo,
            tokenIssuer: $issuer,
            tariffGate: $tariffGate,
            grantEpochReader: static function (string $key) use (&$epochs): int {
                return $epochs[$key] ?? 1;
            },
            grantEpochIncrementer: static function (string $key) use (&$epochs): int {
                $next = ($epochs[$key] ?? 1) + 1;
                $epochs[$key] = $next;

                return $next;
            },
            launchJtiStore: static function (string $key, string $nonce) use (&$jtiStore): void {
                $jtiStore[$key] = $nonce;
            },
            launchJtiAtomicConsumer: static function (string $key) use (&$jtiStore): ?string {
                if (! isset($jtiStore[$key])) {
                    return null;
                }
                $val = $jtiStore[$key];
                unset($jtiStore[$key]);

                return $val;
            },
            revocationWebhookSender: $resolvedWebhookSender,
            clock: static fn (): DateTimeImmutable => $now,
        );
    }

    private function makeInstalledAiFina(AppLifecycleState $state, DateTimeImmutable $now): InstalledApp
    {
        $module = new AiFinaFederatedModule();
        $manifest = $module->readManifestJson();

        return new InstalledApp(
            id: '01960000-0000-7000-8000-000000000333',
            accountId: self::ACCOUNT_ID,
            appCode: AppCode::fromString('axiomasoft.aifina'),
            slug: 'aifina',
            deliveryTier: 'external_app',
            trustTier: 'first_party_sibling',
            tariffSlot: 'app:accounting',
            companionExternalSlot: null,
            lifecycleState: $state,
            installedVersion: '2.4.0',
            seedChecksumSha256: str_repeat('b', 64),
            manifestSnapshot: $manifest,
            installedBy: self::OWNER_ID,
            installedAt: $now,
            updatedAt: $now,
        );
    }

    /**
     * @param list<string> $licensedSlots
     */
    private function makeContext(
        string $actorId,
        array $licensedSlots,
        string $channel = 'rest',
        ?string $callerCell = null,
        string $accountId = self::ACCOUNT_ID,
        ?string $companyId = self::COMPANY_ID,
    ): OperationContext {
        return new OperationContext(
            accountId: SdkUuidV7::fromString($accountId),
            activeCompanyId: $companyId !== null ? SdkUuidV7::fromString($companyId) : null,
            companyMode: 'single',
            visibleCompanyIds: $companyId !== null ? [$companyId] : [],
            actorUserId: SdkUuidV7::fromString($actorId),
            activeRoleId: SdkUuidV7::fromString(self::ROLE_ID),
            orgScopeLtree: 'root.hq',
            licensedAppSlots: $licensedSlots,
            policyEpoch: 17,
            operationId: SdkUuidV7::fromString(UuidV7::generate()),
            idempotencyKey: 'idem-'.UuidV7::generate(),
            traceparent: self::TRACEPARENT,
            deadlineMonotonicNs: 90_000_000_000,
            channel: $channel,
            callerCell: $callerCell,
        );
    }
}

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
        $ctx = $this->makeContext(self::ACCOUNTANT_ID, ['plan:base', 'app:accounting'], 'wire', 'crm');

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
                'seat_account_id' => self::ACCOUNT_ID,
                'seat_holder_user_id' => self::ACCOUNTANT_ID,
                'seat_expires_at' => '2026-12-04T10:00:00Z',
                'rev_epoch' => 5,
                'role_epoch' => 12,
                'app_seat_epoch' => 64,
                'expected_app_seat_epoch' => 64,
                'expected_policy_epoch' => 17,
                'seat_read_only_over_quota' => false,
                'is_account_owner' => false,
                'entitled_features' => [SiblingSsoDelegationService::FEATURE_AIFINA_FEDERATION],
                'pool_occupancy' => [
                    'pool_id' => '01960000-0000-7000-8000-000000005001',
                    'owner_matches' => true,
                    'granted' => '50',
                    'used' => '1',
                    'held' => '0',
                    'active_count' => 1,
                    'available' => '49',
                    'consistent' => true,
                    'active_allocation_ids' => [self::SEAT_ALLOC_ID],
                ],
            ],
            clock: static fn (): DateTimeImmutable => $now,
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
                'seat_account_id' => self::ACCOUNT_ID,
                'seat_holder_user_id' => self::ACCOUNTANT_ID,
                'seat_expires_at' => '2026-12-04T10:00:00Z',
                'rev_epoch' => 1,
                'role_epoch' => 1,
                'app_seat_epoch' => 1,
                'expected_app_seat_epoch' => 1,
                'expected_policy_epoch' => 17,
                'seat_read_only_over_quota' => false,
                'is_account_owner' => false,
                'entitled_features' => [SiblingSsoDelegationService::FEATURE_AIFINA_FEDERATION],
                'pool_occupancy' => [
                    'pool_id' => '01960000-0000-7000-8000-000000005001',
                    'owner_matches' => true,
                    'granted' => '50',
                    'used' => '1',
                    'held' => '0',
                    'active_count' => 1,
                    'available' => '49',
                    'consistent' => true,
                    'active_allocation_ids' => [self::SEAT_ALLOC_ID],
                ],
            ],
            clock: static fn (): DateTimeImmutable => $now,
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

    #[Test]
    public function z257EnforcesS09SeatOccupancyOwnerFeatureCapabilityAndReadOnlyCounters(): void
    {
        $now = new DateTimeImmutable('2026-12-16T10:00:00Z', new DateTimeZone('UTC'));
        $expiresAt = '2026-12-16T11:00:00Z';
        $poolId = '01960000-0000-7000-8000-000000005050';
        $winnerId = self::ACCOUNTANT_ID;
        $loserId = '01960000-0000-7000-8000-000000000778';
        $winnerSeatId = '01960000-0000-7000-8000-000000008850';
        $newWinnerSeatId = '01960000-0000-7000-8000-000000008851';

        $issuer = Ed25519SiblingTokenIssuer::generateForTesting();
        $installed = $this->makeInstalledAiFina(AppLifecycleState::Active, $now);
        $epochs = [];
        $jtiStore = [];
        $sso = $this->makeSsoService($installed, $issuer, $now, $epochs, $jtiStore);

        // Build 49 existing active allocations in the S09 pool.
        $baseAllocations = [];
        for ($i = 1; $i <= 49; ++$i) {
            $baseAllocations[] = sprintf('01960000-0000-7000-8000-0000000070%02d', $i);
        }

        // Mutable fixture modeling S09 state (only mutated explicitly between assertions to simulate S09 commands).
        $poolState = [
            'pool_id' => $poolId,
            'owner_matches' => true,
            'granted' => '50',
            'used' => '50',
            'held' => '0',
            'active_count' => 50,
            'available' => '0',
            'consistent' => true,
            'active_allocation_ids' => [...$baseAllocations, $winnerSeatId],
            'expires_at' => $expiresAt,
        ];
        $currentSeat = [
            'seat_allocation_id' => $winnerSeatId,
            'seat_account_id' => self::ACCOUNT_ID,
            'seat_holder_user_id' => $winnerId,
            'seat_expires_at' => $expiresAt,
            'app_seat_epoch' => 6,
            'expected_app_seat_epoch' => 6,
            'expected_policy_epoch' => 17,
            'capabilities' => ['aifina.ledger.read', 'aifina.reconciliation.read'],
            'entitled_features' => [SiblingSsoDelegationService::FEATURE_AIFINA_FEDERATION],
            'is_account_owner' => false,
            'can_manage_pool' => false,
            'pool_owner_contact' => 'pool-owner@example.invalid',
        ];
        $beforePool = $poolState;
        $beforeExpiry = $currentSeat['seat_expires_at'];

        $action = new IssueSiblingLaunchTokenAction(
            ssoService: $sso,
            seatContextResolver: static function (OperationContext $ctx) use (&$poolState, &$currentSeat): array {
                return [
                    'capabilities' => $currentSeat['capabilities'],
                    'seat_allocation_id' => $currentSeat['seat_allocation_id'],
                    'seat_account_id' => $currentSeat['seat_account_id'],
                    'seat_holder_user_id' => $currentSeat['seat_holder_user_id'],
                    'seat_expires_at' => $currentSeat['seat_expires_at'],
                    'rev_epoch' => 1,
                    'role_epoch' => 1,
                    'app_seat_epoch' => $currentSeat['app_seat_epoch'],
                    'expected_app_seat_epoch' => $currentSeat['expected_app_seat_epoch'],
                    'expected_policy_epoch' => $currentSeat['expected_policy_epoch'],
                    'seat_active_company_id' => self::COMPANY_ID,
                    'seat_active_role_id' => self::ROLE_ID,
                    'seat_read_only_over_quota' => false,
                    'is_account_owner' => $currentSeat['is_account_owner'],
                    'entitled_features' => $currentSeat['entitled_features'],
                    'pool_owner_contact' => $currentSeat['pool_owner_contact'],
                    'can_manage_pool' => $currentSeat['can_manage_pool'],
                    'pool_occupancy' => $poolState,
                ];
            },
            clock: static fn (): DateTimeImmutable => $now,
        );

        // 1. Winner at 50/50 reads twice -> both succeed, counters & lease expiry strictly unchanged.
        $winnerCtx = $this->makeContext($winnerId, ['plan:base', 'app:accounting'], 'wire', 'crm');
        $first = $action->execute(new IssueSiblingLaunchTokenInput('aifina', 'aifina_deal_postings_tab'), $winnerCtx);
        $second = $action->execute(new IssueSiblingLaunchTokenInput('aifina', 'aifina_deal_postings_tab'), $winnerCtx);
        self::assertNotSame($first->jti, $second->jti);
        self::assertSame($beforePool, $poolState);
        self::assertSame($beforeExpiry, $currentSeat['seat_expires_at']);
        $jtiCountAfterWinnerReads = count($jtiStore);
        self::assertSame(2, $jtiCountAfterWinnerReads);

        // 2. Account owner WITHOUT personal seat at 50/50 -> denied with contact, zero pool composition leak, zero JTI.
        $currentSeat['seat_allocation_id'] = '';
        $currentSeat['seat_holder_user_id'] = self::OWNER_ID;
        $currentSeat['is_account_owner'] = true;
        $ownerCtx = $this->makeContext(self::OWNER_ID, ['plan:base'], 'wire', 'crm');
        try {
            $_ = $action->execute(new IssueSiblingLaunchTokenInput('aifina', 'aifina_deal_postings_tab'), $ownerCtx);
            self::fail('Expected exhausted pool to deny owner without personal seat.');
        } catch (DomainProblem $e) {
            self::assertSame('entitlements.seat_capacity_exhausted', $e->errorCode);
            self::assertSame(403, $e->httpStatus());
            self::assertSame('seat_capacity_exhausted', $e->context['status'] ?? null);
            self::assertSame('pool-owner@example.invalid', $e->context['pool_owner_contact'] ?? null);
            self::assertArrayNotHasKey('pool_management', $e->context);
            self::assertArrayNotHasKey('active_allocation_ids', $e->context);
            self::assertArrayNotHasKey('amount', $e->context);
        }
        self::assertCount($jtiCountAfterWinnerReads, $jtiStore);

        // 3. Authorized pool manager gets pool composition, expiry, and release path on exhaustion.
        $currentSeat['can_manage_pool'] = true;
        try {
            $_ = $action->execute(new IssueSiblingLaunchTokenInput('aifina', 'aifina_deal_postings_tab'), $ownerCtx);
            self::fail('Expected exhausted pool denial for manager without personal seat.');
        } catch (DomainProblem $e) {
            self::assertSame('entitlements.seat_capacity_exhausted', $e->errorCode);
            self::assertSame($poolId, $e->context['pool_management']['pool_id'] ?? null);
            self::assertSame('50', $e->context['pool_management']['granted'] ?? null);
            self::assertSame('50', $e->context['pool_management']['used'] ?? null);
            self::assertSame('0', $e->context['pool_management']['available'] ?? null);
            self::assertSame($expiresAt, $e->context['pool_management']['expires_at'] ?? null);
            self::assertSame(
                IssueSiblingLaunchTokenAction::DEFAULT_POOL_RELEASE_PATH,
                $e->context['pool_management']['release_path'] ?? null,
            );
        }

        // 4. Owner WITH seat but WITHOUT aifina.ledger.read -> 403 denied, zero JTI.
        $currentSeat['seat_allocation_id'] = $winnerSeatId;
        $currentSeat['capabilities'] = ['aifina.reconciliation.read'];
        $currentSeat['can_manage_pool'] = false;
        $ownerWithSlotCtx = $this->makeContext(self::OWNER_ID, ['plan:base', 'app:accounting'], 'wire', 'crm');
        try {
            $_ = $action->execute(new IssueSiblingLaunchTokenInput('aifina', 'aifina_deal_postings_tab'), $ownerWithSlotCtx);
            self::fail('Expected missing aifina.ledger.read to deny even owner with seat.');
        } catch (DomainProblem $e) {
            self::assertSame('access.missing_sibling_capability', $e->errorCode);
            self::assertSame(403, $e->httpStatus());
            self::assertSame('missing_capability', $e->context['status'] ?? null);
        }
        self::assertCount($jtiCountAfterWinnerReads, $jtiStore);

        // 5. Missing entitlement feature even with owner + seat + aifina.ledger.read -> 403 denied, zero JTI.
        $currentSeat['capabilities'] = ['aifina.ledger.read'];
        $currentSeat['entitled_features'] = [];
        try {
            $_ = $action->execute(new IssueSiblingLaunchTokenInput('aifina', 'aifina_deal_postings_tab'), $ownerWithSlotCtx);
            self::fail('Expected missing federation feature to deny even owner.');
        } catch (DomainProblem $e) {
            self::assertSame('entitlements.feature_required', $e->errorCode);
            self::assertSame(403, $e->httpStatus());
            self::assertSame('feature_required', $e->context['status'] ?? null);
        }
        self::assertCount($jtiCountAfterWinnerReads, $jtiStore);

        // 6. Release winner seat (50 -> 49): old seat_allocation_id fails closed; new acquire (49 -> 50) at s6=7 succeeds.
        $currentSeat['entitled_features'] = [SiblingSsoDelegationService::FEATURE_AIFINA_FEDERATION];
        $currentSeat['is_account_owner'] = false;
        $currentSeat['seat_holder_user_id'] = $winnerId;
        $poolState['used'] = '49';
        $poolState['active_count'] = 49;
        $poolState['available'] = '1';
        $poolState['active_allocation_ids'] = $baseAllocations;
        try {
            $_ = $action->execute(new IssueSiblingLaunchTokenInput('aifina', 'aifina_deal_postings_tab'), $winnerCtx);
            self::fail('Expected released seat allocation to fail closed.');
        } catch (DomainProblem $e) {
            self::assertSame('entitlements.app_seat_required', $e->errorCode);
            self::assertSame(403, $e->httpStatus());
        }
        self::assertCount($jtiCountAfterWinnerReads, $jtiStore);

        $poolState['used'] = '50';
        $poolState['active_count'] = 50;
        $poolState['available'] = '0';
        $poolState['active_allocation_ids'] = [...$baseAllocations, $newWinnerSeatId];
        $currentSeat['seat_allocation_id'] = $newWinnerSeatId;
        $currentSeat['seat_holder_user_id'] = $loserId;
        $currentSeat['app_seat_epoch'] = 7;
        $currentSeat['expected_app_seat_epoch'] = 7;
        $loserCtx = $this->makeContext($loserId, ['plan:base', 'app:accounting'], 'wire', 'crm');
        $reacquired = $action->execute(new IssueSiblingLaunchTokenInput('aifina', 'aifina_deal_postings_tab'), $loserCtx);
        self::assertSame(60, $reacquired->expiresInSeconds);
        self::assertCount($jtiCountAfterWinnerReads + 1, $jtiStore);
    }

    #[Test]
    public function z259FailsClosedOnUnknownPoolDriftOwnerExpiryVersionEpochKeyRotationAndDisabledReplay(): void
    {
        $now = new DateTimeImmutable('2026-12-16T10:00:00Z', new DateTimeZone('UTC'));
        $issuer = Ed25519SiblingTokenIssuer::generateForTesting('ed25519:k1');
        $rotatedIssuer = Ed25519SiblingTokenIssuer::generateForTesting('ed25519:k2');
        $installed = $this->makeInstalledAiFina(AppLifecycleState::Active, $now);
        $epochs = [];
        $jtiStore = [];
        $sso = $this->makeSsoService($installed, $issuer, $now, $epochs, $jtiStore);
        $ctx = $this->makeContext(self::ACCOUNTANT_ID, ['plan:base', 'app:accounting'], 'wire', 'crm');

        $valid = static fn (): array => [
            'capabilities' => ['aifina.ledger.read'],
            'seat_allocation_id' => self::SEAT_ALLOC_ID,
            'seat_account_id' => self::ACCOUNT_ID,
            'seat_holder_user_id' => self::ACCOUNTANT_ID,
            'seat_expires_at' => '2026-12-16T11:00:00Z',
            'rev_epoch' => 1,
            'role_epoch' => 1,
            'app_seat_epoch' => 6,
            'expected_app_seat_epoch' => 6,
            'expected_policy_epoch' => 17,
            'seat_read_only_over_quota' => false,
            'is_account_owner' => false,
            'entitled_features' => [SiblingSsoDelegationService::FEATURE_AIFINA_FEDERATION],
            'pool_occupancy' => [
                'pool_id' => '01960000-0000-7000-8000-000000005099',
                'owner_matches' => true,
                'granted' => '50',
                'used' => '1',
                'held' => '0',
                'active_count' => 1,
                'available' => '49',
                'consistent' => true,
                'active_allocation_ids' => [self::SEAT_ALLOC_ID],
            ],
        ];

        $cases = [
            'missing_pool' => [static function (array $r): array { unset($r['pool_occupancy']); return $r; }, 'entitlements.seat_pool_unknown', 503],
            'wrong_pool_owner' => [static function (array $r): array { $r['pool_occupancy']['owner_matches'] = false; return $r; }, 'entitlements.seat_pool_owner_mismatch', 403],
            'drifted_counter' => [static function (array $r): array { $r['pool_occupancy']['used'] = '2'; $r['pool_occupancy']['available'] = '48'; return $r; }, 'entitlements.seat_pool_inconsistent', 503],
            'forged_available' => [static function (array $r): array { $r['pool_occupancy']['available'] = '50'; return $r; }, 'entitlements.seat_pool_inconsistent', 503],
            'seat_holder_mismatch' => [static function (array $r): array { $r['seat_holder_user_id'] = self::OWNER_ID; return $r; }, 'entitlements.seat_owner_mismatch', 403],
            'seat_account_mismatch' => [static function (array $r): array { $r['seat_account_id'] = self::FOREIGN_ACCOUNT_ID; return $r; }, 'entitlements.seat_owner_mismatch', 403],
            'expired_seat' => [static function (array $r): array { $r['seat_expires_at'] = '2026-12-16T10:00:00Z'; return $r; }, 'entitlements.app_seat_expired', 403],
            'missing_expiry' => [static function (array $r): array { unset($r['seat_expires_at']); return $r; }, 'entitlements.app_seat_expired', 403],
            'stale_s6_epoch' => [static function (array $r): array { $r['app_seat_epoch'] = 5; $r['expected_app_seat_epoch'] = 6; return $r; }, 'entitlements.app_seat_epoch_mismatch', 409],
            'unknown_s6_epoch' => [static function (array $r): array { unset($r['expected_app_seat_epoch']); return $r; }, 'entitlements.app_seat_epoch_mismatch', 409],
            'crm_policy_epoch_c4_to_c5' => [static function (array $r): array { $r['expected_policy_epoch'] = 18; return $r; }, 'entitlements.policy_epoch_mismatch', 409],
        ];

        foreach ($cases as $name => [$mutator, $expectedCode, $expectedStatus]) {
            $action = new IssueSiblingLaunchTokenAction(
                ssoService: $sso,
                seatContextResolver: static fn (): array => $mutator($valid()),
                clock: static fn (): DateTimeImmutable => $now,
            );
            try {
                $_ = $action->execute(new IssueSiblingLaunchTokenInput('aifina', 'aifina_deal_postings_tab'), $ctx);
                self::fail(sprintf('Expected Z259 case "%s" to fail closed.', $name));
            } catch (DomainProblem $e) {
                self::assertSame($expectedCode, $e->errorCode, $name);
                self::assertSame($expectedStatus, $e->httpStatus(), $name);
            }
            self::assertSame([], $jtiStore, sprintf('Case "%s" must store zero JTI entries.', $name));
        }

        // Valid launch succeeds under key k1, fails verification after key rotation to k2.
        $goodAction = new IssueSiblingLaunchTokenAction(
            ssoService: $sso,
            seatContextResolver: static fn (): array => $valid(),
            clock: static fn (): DateTimeImmutable => $now,
        );
        $issued = $goodAction->execute(new IssueSiblingLaunchTokenInput('aifina', 'aifina_deal_postings_tab'), $ctx);
        try {
            $_ = $rotatedIssuer->verifyLaunchToken($issued->launchToken, SiblingSsoDelegationService::DEFAULT_AIFINA_AUDIENCE, $now->getTimestamp());
            self::fail('Expected rotated Ed25519 key to reject token signed by previous key.');
        } catch (DomainProblem $e) {
            self::assertSame('auth.sibling_token_bad_signature', $e->errorCode);
            self::assertSame(401, $e->httpStatus());
        }

        // Disabled replay journal fails closed on redeem without issuing OBO token.
        $disabledReplaySso = new SiblingSsoDelegationService(
            installedApps: new readonly class($installed) implements InstalledAppRepository {
                public function __construct(private InstalledApp $app) {}
                public function findBySlug(string $accountId, string $slug): ?InstalledApp { return $this->app; }
                public function findByAppCode(string $accountId, string $appCode): ?InstalledApp { return $this->app; }
                public function listForAccount(string $accountId): array { return [$this->app]; }
                public function save(InstalledApp $app): void {}
                public function appendLifecycleEvent(AppLifecycleEvent $event): void {}
            },
            tokenIssuer: $issuer,
            tariffGate: $sso->tariffGate(),
            grantEpochReader: static fn (): int => 1,
            grantEpochIncrementer: static fn (): int => 2,
            launchJtiStore: static function (): void {},
            launchJtiAtomicConsumer: static function (): ?string { throw new RuntimeException('replay_journal_unavailable'); },
            revocationWebhookSender: static fn (ExternalSessionRevokedV1 $ev): array => ['delivery_id' => 'd', 'delivered' => true],
            clock: static fn (): DateTimeImmutable => $now,
        );
        try {
            $_ = $disabledReplaySso->redeemLaunchToken(
                $issued->launchToken,
                SiblingSsoDelegationService::DEFAULT_AIFINA_AUDIENCE,
                $issued->nonce,
                self::ACCOUNT_ID,
            );
            self::fail('Expected disabled replay journal to fail closed.');
        } catch (RuntimeException $e) {
            self::assertSame('replay_journal_unavailable', $e->getMessage());
        }
    }

    #[Test]
    public function rejectsDirectBrowserF1LaunchAndRedeemAndInvalidLaunchWindows(): void
    {
        $now = new DateTimeImmutable('2026-12-16T10:00:00Z', new DateTimeZone('UTC'));
        $issuer = Ed25519SiblingTokenIssuer::generateForTesting('ed25519:k1');
        $installed = $this->makeInstalledAiFina(AppLifecycleState::Active, $now);
        $epochs = [];
        $jtiStore = [];
        $sso = $this->makeSsoService($installed, $issuer, $now, $epochs, $jtiStore);

        $issueAction = new IssueSiblingLaunchTokenAction(
            ssoService: $sso,
            seatContextResolver: static fn (): array => [
                'capabilities' => ['aifina.ledger.read'],
                'seat_allocation_id' => self::SEAT_ALLOC_ID,
                'seat_account_id' => self::ACCOUNT_ID,
                'seat_holder_user_id' => self::ACCOUNTANT_ID,
                'seat_expires_at' => '2026-12-16T11:00:00Z',
                'rev_epoch' => 1,
                'role_epoch' => 1,
                'app_seat_epoch' => 6,
                'expected_app_seat_epoch' => 6,
                'expected_policy_epoch' => 17,
                'seat_read_only_over_quota' => false,
                'is_account_owner' => false,
                'entitled_features' => [SiblingSsoDelegationService::FEATURE_AIFINA_FEDERATION],
                'pool_occupancy' => [
                    'pool_id' => '01960000-0000-7000-8000-000000005099',
                    'owner_matches' => true,
                    'granted' => '50',
                    'used' => '1',
                    'held' => '0',
                    'active_count' => 1,
                    'available' => '49',
                    'consistent' => true,
                    'active_allocation_ids' => [self::SEAT_ALLOC_ID],
                ],
            ],
            clock: static fn (): DateTimeImmutable => $now,
        );

        $restCtx = $this->makeContext(self::ACCOUNTANT_ID, ['plan:base', 'app:accounting'], 'rest');
        try {
            $_ = $issueAction->execute(new IssueSiblingLaunchTokenInput('aifina', 'aifina_deal_postings_tab'), $restCtx);
            self::fail('Expected direct REST launch ticket issuance for F1 to be closed.');
        } catch (DomainProblem $e) {
            self::assertSame('auth.sibling_direct_browser_launch_forbidden', $e->errorCode);
            self::assertSame(403, $e->httpStatus());
        }
        self::assertSame([], $jtiStore);

        $redeemAction = new RedeemSiblingLaunchTokenAction($sso);
        try {
            $_ = $redeemAction->execute(
                new RedeemSiblingLaunchTokenInput('dummy', SiblingSsoDelegationService::DEFAULT_AIFINA_AUDIENCE, 'nonce'),
                $restCtx,
            );
            self::fail('Expected direct REST redeem to be closed.');
        } catch (DomainProblem $e) {
            self::assertSame('auth.sibling_direct_browser_redeem_forbidden', $e->errorCode);
            self::assertSame(403, $e->httpStatus());
        }

        // Launch token with TTL 61s, future iat (+6s), or zero TTL rejected BEFORE consuming JTI.
        foreach ([
            'ttl_61s' => [$now->getTimestamp(), $now->getTimestamp() + 61],
            'future_iat_plus_6' => [$now->getTimestamp() + 6, $now->getTimestamp() + 66],
            'zero_ttl' => [$now->getTimestamp(), $now->getTimestamp()],
        ] as $case => [$iat, $exp]) {
            $jti = UuidV7::generate();
            $nonce = 'win-nonce-'.$case;
            $jtiKey = SiblingSsoDelegationService::jtiRedisKey(self::ACCOUNT_ID, $jti);
            $jtiStore[$jtiKey] = $nonce;
            $badToken = $issuer->issueLaunchToken([
                'iss' => Ed25519SiblingTokenIssuer::ISSUER,
                'sub' => self::ACCOUNTANT_ID,
                'aud' => SiblingSsoDelegationService::DEFAULT_AIFINA_AUDIENCE,
                'jti' => $jti,
                'nonce' => $nonce,
                'iat' => $iat,
                'exp' => $exp,
                'flexcrm_launch' => [
                    'account_id' => self::ACCOUNT_ID,
                    'installed_app_id' => $installed->id,
                    'app_slug' => 'aifina',
                    'active_company_id' => self::COMPANY_ID,
                    'visible_company_ids' => [self::COMPANY_ID],
                    'active_role_id' => self::ROLE_ID,
                    'app_grant_epoch' => 1,
                    'candidate_scopes' => ['aifina.ledger.read'],
                ],
            ]);
            try {
                $_ = $sso->redeemLaunchToken($badToken, SiblingSsoDelegationService::DEFAULT_AIFINA_AUDIENCE, $nonce, self::ACCOUNT_ID);
                self::fail(sprintf('Expected launch window case "%s" to fail closed.', $case));
            } catch (DomainProblem $e) {
                self::assertSame(401, $e->httpStatus(), $case);
            }
            self::assertArrayHasKey($jtiKey, $jtiStore, sprintf('Case "%s" must not burn JTI.', $case));
            unset($jtiStore[$jtiKey]);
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

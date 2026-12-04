<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\VerticalHost\Application\Actions\IssuePartnerOAuthTokenAction;
use FlexCrm\Modules\VerticalHost\Application\Actions\IssuePartnerOAuthTokenInput;
use FlexCrm\Modules\VerticalHost\Application\Services\ExternalAppSecurityPolicyEvaluator;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\InstalledAppRepository;
use FlexCrm\Modules\VerticalHost\Domain\Entities\AppLifecycleEvent;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppCode;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;
use FlexCrm\Modules\VerticalHost\Infrastructure\ExternalApps\MarketplaceOrderGroupResolver;
use FlexCrm\Modules\VerticalHost\Infrastructure\ExternalApps\PartnerOAuth21PkceService;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

$repoRoot = dirname(__DIR__, 5);
foreach ([
    '/packages/kernel/src/Identifiers/UuidV7.php',
    '/packages/kernel/src/Json/JsonObject.php',
    '/packages/kernel/src/Json/DuplicateJsonKeyException.php',
    '/packages/kernel/src/Json/StreamingJsonLexer.php',
    '/packages/kernel/src/Json/JcsCanonicalizer.php',
    '/packages/kernel/src/Problem/ProblemCategory.php',
    '/packages/kernel/src/Problem/FieldViolation.php',
    '/packages/kernel/src/Problem/DomainProblem.php',
    '/packages/sdk/src/ValueObjects/UuidV7.php',
    '/packages/sdk/src/Attributes/HttpMethod.php',
    '/packages/sdk/src/Attributes/IdempotencyPolicy.php',
    '/packages/sdk/src/Attributes/HitlPolicy.php',
    '/packages/sdk/src/Attributes/Operation.php',
    '/packages/sdk/src/Attributes/ExposeRest.php',
    '/packages/sdk/src/Attributes/ExposeWire.php',
    '/packages/sdk/src/Attributes/RequiresEntitlement.php',
    '/packages/sdk/src/Attributes/RequiresPermission.php',
    '/packages/sdk/src/Operations/OperationContext.php',
    '/modules/crm/VerticalHost/src/Domain/ValueObjects/AppCode.php',
    '/modules/crm/VerticalHost/src/Domain/ValueObjects/AppLifecycleState.php',
    '/modules/crm/VerticalHost/src/Domain/Entities/InstalledApp.php',
    '/modules/crm/VerticalHost/src/Domain/Entities/AppLifecycleEvent.php',
    '/modules/crm/VerticalHost/src/Domain/Contracts/InstalledAppRepository.php',
    '/modules/crm/VerticalHost/src/Application/Services/ExternalAppSecurityPolicyEvaluator.php',
    '/modules/crm/VerticalHost/src/Infrastructure/ExternalApps/MarketplaceOrderGroupResolver.php',
    '/modules/crm/VerticalHost/src/Infrastructure/ExternalApps/PartnerOAuth21PkceService.php',
    '/modules/crm/VerticalHost/src/Application/Actions/IssuePartnerOAuthTokenInput.php',
    '/modules/crm/VerticalHost/src/Application/Actions/IssuePartnerOAuthTokenOutput.php',
    '/modules/crm/VerticalHost/src/Application/Actions/IssuePartnerOAuthTokenAction.php',
] as $rel) {
    if (is_file($repoRoot.$rel)) {
        require_once $repoRoot.$rel;
    }
}

final class PartnerOAuth21PkceAndResourceIndicatorTest extends TestCase
{
    private const string ACCOUNT_ID = '01960000-0000-7000-8000-000000000042';
    private const string COMPANY_ID = '01960000-0000-7000-8000-000000000201';
    private const string ACTOR_ID = '01960000-0000-7000-8000-000000000777';
    private const string ROLE_ID = '01960000-0000-7000-8000-000000000901';
    private const string SERVICE_PRINCIPAL_ID = '01960000-0000-7000-8000-000000009999';
    private const string PARTNER_RESOURCE = 'https://partner.diadoc-ext.ru/mcp';
    private const string TRACEPARENT = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

    #[Test]
    public function issuesScopedTokenWithValidPkceS256AndResourceIndicator(): void
    {
        $now = new DateTimeImmutable('2026-12-04T10:00:00Z', new DateTimeZone('UTC'));
        $partnerApp = $this->makePartnerApp($now);
        $siblingApp = $this->makeSiblingApp($now);
        $repo = $this->makeRepo([$partnerApp, $siblingApp]);

        $dpaKeypair = sodium_crypto_sign_keypair();
        $evaluator = new ExternalAppSecurityPolicyEvaluator(
            controlPlaneEd25519PublicKey: sodium_crypto_sign_publickey($dpaKeypair),
            clock: static fn (): DateTimeImmutable => $now,
        );

        $oauthService = PartnerOAuth21PkceService::generateForTesting(
            installedApps: $repo,
            policyEvaluator: $evaluator,
            clock: static fn (): DateTimeImmutable => $now,
        );

        $action = new IssuePartnerOAuthTokenAction(
            oauthTokenIssuer: $oauthService->issueScopedToken(...),
            seatContextResolver: static fn (): array => [
                'actor_capabilities' => [
                    'partner_diadoc.documents.read',
                    'partner_diadoc.documents.send',
                    'sales.deal.view',
                ],
                'has_active_app_seat' => true,
                'seat_allowed_scopes' => [
                    'partner_diadoc.documents.read',
                ],
                'control_plane_dpa_attestation' => null,
            ],
        );

        $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk_valid_verifier_43plus';
        $challenge = PartnerOAuth21PkceService::computeS256Challenge($verifier);
        $ctx = $this->makeContext(['plan:base', 'app:partner_diadoc']);

        $output = $action->execute(
            new IssuePartnerOAuthTokenInput(
                appSlug: 'partner_diadoc',
                resource: self::PARTNER_RESOURCE,
                codeChallenge: $challenge,
                codeChallengeMethod: 'S256',
                codeVerifier: $verifier,
                requestedScopes: ['partner_diadoc.documents.read', 'partner_diadoc.documents.send', 'partner_diadoc.admin.purge'],
            ),
            $ctx,
        );

        self::assertSame('Bearer', $output->tokenType);
        self::assertSame(900, $output->expiresIn);
        self::assertSame(self::PARTNER_RESOURCE, $output->resource);
        self::assertSame(self::SERVICE_PRINCIPAL_ID, $output->servicePrincipalId);
        // Narrow intersection: manifest ∩ actor_role_caps ∩ active_app_seat
        self::assertSame(['partner_diadoc.documents.read'], $output->grantedScopes);
        self::assertSame('external_partner_untrusted', $output->taintMark);
        self::assertSame('always_confirm', $output->effectiveHitlPolicy);

        // Verify cryptographic Ed25519 JWT and Zero Token Passthrough
        $claims = $oauthService->verifyAccessToken(
            $output->accessToken,
            self::PARTNER_RESOURCE,
            $now->getTimestamp() + 10,
        );
        self::assertSame(self::SERVICE_PRINCIPAL_ID, $claims['sub']);
        self::assertSame(self::PARTNER_RESOURCE, $claims['aud']);
        self::assertSame('partner_diadoc.documents.read', $claims['scope']);
        self::assertArrayNotHasKey('crm_session_token', $claims);
        self::assertArrayNotHasKey('refresh_token', $claims);
        self::assertStringNotContainsString('crm_session_token', json_encode($claims, JSON_THROW_ON_ERROR));

        // Verify ExternalAppSecurityPolicyEvaluator blocks allow-same-origin and unsigned DPA
        $posture = $evaluator->evaluate($partnerApp);
        self::assertSame('always_confirm', $posture['effective_hitl_policy']);
        self::assertSame('external_partner_untrusted', $posture['taint_mark']);
        self::assertNotContains('allow-same-origin', $posture['sandbox_flags']);
        self::assertSame('always_confirm', $evaluator->resolveEffectiveToolHitlPolicy($partnerApp, 'auto_read_only_verified'));

        // Verify MarketplaceOrderGroupResolver: 1st-party sibling -> OrderGroup #1, verified_partner -> OrderGroup #2..N
        $orderGroupResolver = new MarketplaceOrderGroupResolver();
        $siblingGroup = $orderGroupResolver->resolveForApp($siblingApp);
        $partnerGroup = $orderGroupResolver->resolveForApp($partnerApp);
        self::assertSame(1, $siblingGroup['order_group_number']);
        self::assertSame(0, $siblingGroup['partner_commission_bps']);
        self::assertTrue($siblingGroup['unified_invoice']);
        self::assertGreaterThanOrEqual(2, $partnerGroup['order_group_number']);
        self::assertFalse($partnerGroup['unified_invoice']);
    }

    #[Test]
    public function rejectsMissingPkcePlainMethodOrMismatchedResource(): void
    {
        $now = new DateTimeImmutable('2026-12-04T10:00:00Z', new DateTimeZone('UTC'));
        $partnerApp = $this->makePartnerApp($now);
        $dpaKeypair = sodium_crypto_sign_keypair();
        $evaluator = new ExternalAppSecurityPolicyEvaluator(
            controlPlaneEd25519PublicKey: sodium_crypto_sign_publickey($dpaKeypair),
            clock: static fn (): DateTimeImmutable => $now,
        );
        $repo = $this->makeRepo([$partnerApp]);
        $oauthService = PartnerOAuth21PkceService::generateForTesting($repo, $evaluator, static fn (): DateTimeImmutable => $now);
        $ctx = $this->makeContext(['plan:base', 'app:partner_diadoc']);

        $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk_valid_verifier_43plus';
        $challenge = PartnerOAuth21PkceService::computeS256Challenge($verifier);

        // 1. Reject plain PKCE method -> 400 oauth.pkce_s256_required
        try {
            $_ = $oauthService->issueScopedToken(
                ctx: $ctx,
                appSlug: 'partner_diadoc',
                resource: self::PARTNER_RESOURCE,
                codeChallenge: $verifier,
                codeChallengeMethod: 'plain',
                codeVerifier: $verifier,
                actorRoleCapabilities: ['partner_diadoc.documents.read'],
                hasActiveAppSeat: true,
            );
            self::fail('Expected DomainProblem rejecting plain PKCE method.');
        } catch (DomainProblem $e) {
            self::assertSame(400, $e->httpStatus());
            self::assertSame('oauth.pkce_s256_required', $e->errorCode);
        }

        // 2. Reject missing PKCE challenge -> 400 oauth.pkce_s256_required
        try {
            $_ = $oauthService->issueScopedToken(
                ctx: $ctx,
                appSlug: 'partner_diadoc',
                resource: self::PARTNER_RESOURCE,
                codeChallenge: '',
                codeChallengeMethod: '',
                codeVerifier: '',
                actorRoleCapabilities: ['partner_diadoc.documents.read'],
                hasActiveAppSeat: true,
            );
            self::fail('Expected DomainProblem rejecting missing PKCE.');
        } catch (DomainProblem $e) {
            self::assertSame(400, $e->httpStatus());
            self::assertSame('oauth.pkce_s256_required', $e->errorCode);
        }

        // 3. Reject wrong RFC 8707 resource indicator -> 403 oauth.resource_indicator_mismatch
        try {
            $_ = $oauthService->issueScopedToken(
                ctx: $ctx,
                appSlug: 'partner_diadoc',
                resource: 'https://evil-attacker.example.com/mcp',
                codeChallenge: $challenge,
                codeChallengeMethod: 'S256',
                codeVerifier: $verifier,
                actorRoleCapabilities: ['partner_diadoc.documents.read'],
                hasActiveAppSeat: true,
            );
            self::fail('Expected DomainProblem rejecting mismatched RFC 8707 resource.');
        } catch (DomainProblem $e) {
            self::assertSame(403, $e->httpStatus());
            self::assertSame('oauth.resource_indicator_mismatch', $e->errorCode);
        }

        // 4. Reject allow-same-origin sandbox flag -> 403 vertical_host.sandbox_flag_forbidden
        try {
            $_ = $evaluator->resolveSandboxFlags(['allow-scripts', 'allow-same-origin']);
            self::fail('Expected DomainProblem rejecting allow-same-origin sandbox flag.');
        } catch (DomainProblem $e) {
            self::assertSame(403, $e->httpStatus());
            self::assertSame('vertical_host.sandbox_flag_forbidden', $e->errorCode);
        }

        // 5. Reject verified_partner requesting certified_ru_processor_dpa without Control Plane attestation -> 403
        $dpaClaimingPartner = new InstalledApp(
            id: $partnerApp->id,
            accountId: $partnerApp->accountId,
            appCode: $partnerApp->appCode,
            slug: $partnerApp->slug,
            deliveryTier: 'external_app',
            trustTier: 'verified_partner',
            tariffSlot: $partnerApp->tariffSlot,
            companionExternalSlot: null,
            lifecycleState: AppLifecycleState::Active,
            installedVersion: '1.0.0',
            seedChecksumSha256: str_repeat('c', 64),
            manifestSnapshot: [
                'external_runtime' => [
                    'auth_strategy' => 'oauth2_1_pkce_rfc8707',
                    'webhook_endpoint_profile' => 'partner_diadoc_profile',
                    'pii_policy' => 'certified_ru_processor_dpa',
                    'external_mcp' => [
                        'resource_indicator' => self::PARTNER_RESOURCE,
                    ],
                ],
            ],
            installedBy: self::ACTOR_ID,
            installedAt: $now,
            updatedAt: $now,
            servicePrincipalId: self::SERVICE_PRINCIPAL_ID,
        );

        try {
            $_ = $evaluator->evaluate($dpaClaimingPartner, null);
            self::fail('Expected DomainProblem blocking unattested certified_ru_processor_dpa.');
        } catch (DomainProblem $e) {
            self::assertSame(403, $e->httpStatus());
            self::assertSame('vertical_host.dpa_attestation_required', $e->errorCode);
        }

        // Valid signed Control Plane DPA attestation passes
        $dpaClaims = [
            'certified' => true,
            'app_slug' => 'partner_diadoc',
            'account_id' => self::ACCOUNT_ID,
            'pii_policy' => 'certified_ru_processor_dpa',
            'expires_at_unix' => $now->getTimestamp() + 3600,
        ];
        $sig = sodium_crypto_sign_detached(
            (new JcsCanonicalizer())->canonicalizeValue($dpaClaims, true),
            sodium_crypto_sign_secretkey($dpaKeypair),
        );
        $dpaPosture = $evaluator->evaluate($dpaClaimingPartner, [
            'claims' => $dpaClaims,
            'signature_ed25519' => base64_encode($sig),
        ]);
        self::assertSame('certified_ru_processor_dpa', $dpaPosture['pii_policy']);
        self::assertSame('always_confirm', $dpaPosture['effective_hitl_policy']);
    }

    private function makePartnerApp(DateTimeImmutable $now): InstalledApp
    {
        return new InstalledApp(
            id: '01960000-0000-7000-8000-000000001111',
            accountId: self::ACCOUNT_ID,
            appCode: AppCode::fromString('vendor_diadoc.partner_diadoc'),
            slug: 'partner_diadoc',
            deliveryTier: 'external_app',
            trustTier: 'verified_partner',
            tariffSlot: 'app:partner_diadoc',
            companionExternalSlot: null,
            lifecycleState: AppLifecycleState::Active,
            installedVersion: '1.0.0',
            seedChecksumSha256: str_repeat('a', 64),
            manifestSnapshot: [
                'permissions' => [
                    'catalog' => [
                        ['key' => 'partner_diadoc.documents.read'],
                        ['key' => 'partner_diadoc.documents.send'],
                    ],
                ],
                'external_runtime' => [
                    'auth_strategy' => 'oauth2_1_pkce_rfc8707',
                    'webhook_endpoint_profile' => 'partner_diadoc_profile',
                    'pii_policy' => 'mask_strict_152fz',
                    'scopes' => [
                        'partner_diadoc.documents.read',
                        'partner_diadoc.documents.send',
                    ],
                    'external_mcp' => [
                        'transport' => 'streamable_http',
                        'endpoint_url' => self::PARTNER_RESOURCE,
                        'resource_indicator' => self::PARTNER_RESOURCE,
                        'namespace_prefix' => 'ext_diadoc',
                    ],
                ],
            ],
            installedBy: self::ACTOR_ID,
            installedAt: $now,
            updatedAt: $now,
            servicePrincipalId: self::SERVICE_PRINCIPAL_ID,
        );
    }

    private function makeSiblingApp(DateTimeImmutable $now): InstalledApp
    {
        return new InstalledApp(
            id: '01960000-0000-7000-8000-000000002222',
            accountId: self::ACCOUNT_ID,
            appCode: AppCode::fromString('axiomasoft.aifina'),
            slug: 'aifina',
            deliveryTier: 'external_app',
            trustTier: 'first_party_sibling',
            tariffSlot: 'app:accounting',
            companionExternalSlot: null,
            lifecycleState: AppLifecycleState::Active,
            installedVersion: '2.4.0',
            seedChecksumSha256: str_repeat('b', 64),
            manifestSnapshot: [
                'external_runtime' => [
                    'auth_strategy' => 'mtls_hmac_proxyma',
                    'webhook_endpoint_profile' => 'aifina_mtls_sibling',
                    'pii_policy' => 'certified_ru_processor_dpa',
                ],
            ],
            installedBy: self::ACTOR_ID,
            installedAt: $now,
            updatedAt: $now,
            servicePrincipalId: null,
        );
    }

    /**
     * @param list<InstalledApp> $apps
     */
    private function makeRepo(array $apps): InstalledAppRepository
    {
        return new class($apps) implements InstalledAppRepository
        {
            /** @param list<InstalledApp> $apps */
            public function __construct(private readonly array $apps) {}

            public function findBySlug(string $accountId, string $slug): ?InstalledApp
            {
                foreach ($this->apps as $app) {
                    if ($app->accountId === $accountId && $app->slug === $slug) {
                        return $app;
                    }
                }

                return null;
            }

            public function findByAppCode(string $accountId, string $appCode): ?InstalledApp
            {
                return null;
            }

            public function listForAccount(string $accountId): array
            {
                return $this->apps;
            }

            public function save(InstalledApp $app): void {}

            public function appendLifecycleEvent(AppLifecycleEvent $event): void {}
        };
    }

    /**
     * @param list<string> $licensedSlots
     */
    private function makeContext(array $licensedSlots): OperationContext
    {
        return new OperationContext(
            accountId: SdkUuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: SdkUuidV7::fromString(self::COMPANY_ID),
            companyMode: 'single',
            visibleCompanyIds: [self::COMPANY_ID],
            actorUserId: SdkUuidV7::fromString(self::ACTOR_ID),
            activeRoleId: SdkUuidV7::fromString(self::ROLE_ID),
            orgScopeLtree: 'root',
            licensedAppSlots: $licensedSlots,
            policyEpoch: 4,
            operationId: SdkUuidV7::fromString(UuidV7::generate()),
            idempotencyKey: 'partner-oauth-test-'.UuidV7::generate(),
            traceparent: self::TRACEPARENT,
            deadlineMonotonicNs: hrtime(true) + 5_000_000_000,
            channel: 'rest',
        );
    }
}

<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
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
    '/packages/sdk/src/Access/PermissionCatalogContributor.php',
    '/packages/sdk/src/Access/PermissionDefinition.php',
    '/packages/sdk/src/Access/RolePresetGrant.php',
    '/packages/sdk/src/Settings/SettingsScopeLevel.php',
    '/packages/sdk/src/Settings/SettingDefinition.php',
    '/packages/sdk/src/Settings/ModuleSettingsContributor.php',
    '/packages/sdk/src/Entity/EntityTypeKey.php',
    '/packages/sdk/src/Entity/DiscussionProfile.php',
    '/packages/sdk/src/Entity/DriveProfile.php',
    '/packages/sdk/src/Entity/RetentionProfile.php',
    '/packages/sdk/src/Entity/EntityTypeDescriptor.php',
    '/packages/sdk/src/Placements/PlacementSlot.php',
    '/packages/sdk/src/Placements/PlacementSurfaceMode.php',
    '/packages/sdk/src/Placements/AppPlacementDescriptor.php',
    '/packages/sdk/src/FederatedModuleContract.php',
    '/packages/sdk/src/Federation/FederatedModule.php',
    '/modules/crm/Access/src/Contracts/FieldPolicyMode.php',
    '/modules/crm/Access/src/Contracts/ResolvedFieldPolicy.php',
    '/modules/crm/Access/src/Contracts/FieldPolicyEnforcer.php',
    '/modules/crm/VerticalHost/src/Domain/ValueObjects/AppCode.php',
    '/modules/crm/VerticalHost/src/Domain/ValueObjects/AppLifecycleState.php',
    '/modules/crm/VerticalHost/src/Domain/ValueObjects/PlacementMatchContext.php',
    '/modules/crm/VerticalHost/src/Domain/Entities/InstalledApp.php',
    '/modules/crm/VerticalHost/src/Domain/Entities/AppLifecycleEvent.php',
    '/modules/crm/VerticalHost/src/Domain/Events/ExternalSessionRevokedV1.php',
    '/modules/crm/VerticalHost/src/Domain/Contracts/InstalledAppRepository.php',
    '/modules/crm/VerticalHost/src/Domain/Contracts/SiblingTokenIssuer.php',
    '/modules/crm/VerticalHost/src/Presentation/SduiPayloadSanitizer.php',
    '/modules/crm/VerticalHost/src/Infrastructure/Security/Ed25519SiblingTokenIssuer.php',
    '/modules/crm/VerticalHost/src/Infrastructure/Federation/AiFinaFederatedModule.php',
    '/modules/crm/VerticalHost/src/Infrastructure/Federation/ProxymaSiblingGateway.php',
    '/modules/crm/VerticalHost/src/Application/Services/SiblingSsoDelegationService.php',
    '/modules/crm/VerticalHost/src/Application/Actions/IssueSiblingLaunchTokenInput.php',
    '/modules/crm/VerticalHost/src/Application/Actions/IssueSiblingLaunchTokenOutput.php',
    '/modules/crm/VerticalHost/src/Application/Actions/IssueSiblingLaunchTokenAction.php',
    '/modules/crm/VerticalHost/src/Application/Actions/RedeemSiblingLaunchTokenInput.php',
    '/modules/crm/VerticalHost/src/Application/Actions/RedeemSiblingLaunchTokenOutput.php',
    '/modules/crm/VerticalHost/src/Application/Actions/RedeemSiblingLaunchTokenAction.php',
    '/modules/crm/VerticalHost/src/Application/Actions/RevokeSiblingSessionsInput.php',
    '/modules/crm/VerticalHost/src/Application/Actions/RevokeSiblingSessionsOutput.php',
    '/modules/crm/VerticalHost/src/Application/Actions/RevokeSiblingSessionsAction.php',
] as $rel) {
    if (is_file($repoRoot.$rel)) {
        require_once $repoRoot.$rel;
    }
}

final class SiblingSsoDelegationServiceTest extends TestCase
{
    private const string ACCOUNT_ID = '01960000-0000-7000-8000-000000000042';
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
    }

    #[Test]
    public function rejectsSessionTokenPassthroughAndAudienceOrNonceMismatch(): void
    {
        $now = new DateTimeImmutable('2026-12-04T09:00:00Z', new DateTimeZone('UTC'));
        $issuer = Ed25519SiblingTokenIssuer::generateForTesting();

        try {
            $_tok = $issuer->issueLaunchToken([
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

        $launched = $sso->issueLaunchToken(
            ctx: $ctx,
            appSlug: 'aifina',
            placementCode: 'aifina_main_nav',
            activeCapabilities: ['aifina.ledger.read'],
            seatAllocationId: self::SEAT_ALLOC_ID,
        );

        try {
            $_badAud = $sso->redeemLaunchToken(
                launchToken: $launched['launch_token'],
                expectedAudience: 'https://evil-partner.example/embed',
                expectedNonce: $launched['nonce'],
            );
            self::fail('Expected RFC 8707 audience mismatch 401.');
        } catch (DomainProblem $e) {
            self::assertSame('auth.sibling_token_audience_mismatch', $e->errorCode);
            self::assertSame(401, $e->httpStatus());
        }

        try {
            $_badNonce = $sso->redeemLaunchToken(
                launchToken: $launched['launch_token'],
                expectedAudience: 'https://aifina.internal.flex1.ru',
                expectedNonce: 'wrong-nonce',
            );
            self::fail('Expected nonce mismatch 401.');
        } catch (DomainProblem $e) {
            self::assertSame('auth.sibling_launch_nonce_mismatch', $e->errorCode);
            self::assertSame(401, $e->httpStatus());
        }
    }

    #[Test]
    public function rejectsAccountOwnerWithoutPersonalAccountingAppSeat(): void
    {
        $now = new DateTimeImmutable('2026-12-04T09:00:00Z', new DateTimeZone('UTC'));
        $issuer = Ed25519SiblingTokenIssuer::generateForTesting();
        $installed = $this->makeInstalledAiFina(AppLifecycleState::Active, $now);
        $epochs = [];
        $jtiStore = [];
        $sso = $this->makeSsoService($installed, $issuer, $now, $epochs, $jtiStore);

        $ownerCtxWithoutSeat = $this->makeContext(self::OWNER_ID, ['plan:base']);

        $this->expectException(DomainProblem::class);
        try {
            $_denied = $sso->issueLaunchToken(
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
            public function transaction(\Closure $callback, $attempts = 1): mixed { return $callback($this); }
            public function beginTransaction(): void { ++$this->level; }
            public function commit(): void { --$this->level; }
            public function rollBack($toLevel = null): void { $this->level = 0; }
            public function pretend(\Closure $callback): array { return []; }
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
            $_lateRedeem = $sso->redeemLaunchToken(
                launchToken: $launchedBeforeRevoke['launch_token'],
                expectedAudience: 'https://aifina.internal.flex1.ru',
                expectedNonce: $launchedBeforeRevoke['nonce'],
            );
            self::fail('Expected revoked grant epoch to block pending launch_token redemption.');
        } catch (DomainProblem $e) {
            self::assertSame('auth.sibling_grant_epoch_revoked', $e->errorCode);
            self::assertSame(401, $e->httpStatus());
        }

        // S04 check: ProxymaSiblingGateway rejects webhook I/O inside an open DB transaction
        $dbGuardStub->beginTransaction();
        try {
            $_inTx = $revokeAction->execute(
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
        ?\Closure $webhookSender = null,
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

        return new SiblingSsoDelegationService(
            installedApps: $repo,
            tokenIssuer: $issuer,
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
            revocationWebhookSender: $webhookSender,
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
    ): OperationContext {
        return new OperationContext(
            accountId: SdkUuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: SdkUuidV7::fromString(self::COMPANY_ID),
            companyMode: 'single',
            visibleCompanyIds: [self::COMPANY_ID],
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

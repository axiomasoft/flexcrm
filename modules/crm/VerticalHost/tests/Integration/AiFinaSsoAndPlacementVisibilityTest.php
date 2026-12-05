<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Integration;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Entitlements\EntitlementDecision;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\VerticalHost\Application\Actions\RevokeSiblingSessionsAction;
use FlexCrm\Modules\VerticalHost\Application\Actions\RevokeSiblingSessionsInput;
use FlexCrm\Modules\VerticalHost\Application\Queries\ResolveExternalEntityLinksInput;
use FlexCrm\Modules\VerticalHost\Application\Queries\ResolveExternalEntityLinksQuery;
use FlexCrm\Modules\VerticalHost\Application\Services\PlacementResolver;
use FlexCrm\Modules\VerticalHost\Application\Services\SiblingSsoDelegationService;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\ExternalEntityLinkRepository;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\InstalledAppRepository;
use FlexCrm\Modules\VerticalHost\Domain\Entities\AppLifecycleEvent;
use FlexCrm\Modules\VerticalHost\Domain\Entities\ExternalEntityLink;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use FlexCrm\Modules\VerticalHost\Domain\Events\ExternalSessionRevokedV1;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppCode;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\PlacementMatchContext;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaEntityAuthorityAdapter;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaFederatedModule;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\ProxymaSiblingGateway;
use FlexCrm\Modules\VerticalHost\Infrastructure\Security\Ed25519SiblingTokenIssuer;
use FlexCrm\Modules\VerticalHost\Presentation\SduiPayloadSanitizer;
use FlexCrm\Sdk\Entity\EntityAccessRequestItem;
use FlexCrm\Sdk\Entity\EntityRef;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AiFinaSsoAndPlacementVisibilityTest extends TestCase
{
    private const string ACCOUNT_ID = '01960000-0000-7000-8000-000000000042';
    private const string COMPANY_ID = '01960000-0000-7000-8000-000000000201';
    private const string INVOICE_ID = '01960000-0000-7000-8000-000000000801';
    private const string ACT_ID = '01960000-0000-7000-8000-000000000802';
    private const string JOURNAL_ID = '01960000-0000-7000-8000-000000000803';
    private const string TRACEPARENT = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

    #[Test]
    public function twoAccountantsSeeAllSixPlacementsAndCompleteOneTimeSsoRedeem(): void
    {
        $now = new DateTimeImmutable('2026-12-04T09:00:00Z', new DateTimeZone('UTC'));
        $federatedModule = new AiFinaFederatedModule();
        $installed = $this->makeInstalledAiFina($federatedModule, AppLifecycleState::Active, $now);
        $appRepo = $this->makeAppRepo($installed);

        $flsEnforcer = $this->makeFieldPolicyEnforcer(['hidden_internal_note']);
        $sanitizer = new SduiPayloadSanitizer($flsEnforcer);
        $resolver = new PlacementResolver($appRepo, $sanitizer->sanitize(...));

        $gateway = new ProxymaSiblingGateway(
            transport: static fn (): array => [
                'status' => 200,
                'body' => [
                    'component' => 'BalanceCard',
                    'onClick' => 'evil()',
                    'data' => [
                        'receivable_62_minor' => 14500000,
                        'overdue_minor' => 0,
                        'hidden_internal_note' => 'secret',
                    ],
                ],
            ],
            webhookSigningSecret: 'whsec_test_secret_32_bytes_minimum',
            sduiSanitizer: $sanitizer,
        );

        $sanitizedSdui = $gateway->fetchCounterpartyBalanceSdui(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            counterpartyCompanyRef: 'sales.company:01960000-0000-7000-8000-000000000222',
            fieldPolicy: ResolvedFieldPolicy::fromRules(['hidden_internal_note' => ['mode' => FieldPolicyMode::Hidden]]),
            deadlineMonotonicNs: 10_000_000_000,
            nowMonotonicNs: 8_000_000_000,
        );
        self::assertStringNotContainsString('hidden_internal_note', $sanitizedSdui);
        self::assertStringNotContainsString('onClick', $sanitizedSdui);
        self::assertStringContainsString('receivable_62_minor', $sanitizedSdui);

        $issuer = Ed25519SiblingTokenIssuer::generateForTesting();
        $epochs = [];
        $jtiStore = [];
        $sso = $this->makeSso($appRepo, $issuer, $now, $epochs, $jtiStore);

        $chiefAccountantCaps = [
            'aifina.ledger.read',
            'aifina.reconciliation.read',
            'aifina.reconciliation.manage',
            'aifina.payments.draft',
            'aifina.settings.manage',
        ];

        for ($idx = 1; $idx <= 2; ++$idx) {
            $userId = sprintf('01960000-0000-7000-8000-%012d', $idx);
            $seatId = sprintf('01960000-0000-7000-8000-9900000000%02d', $idx);

            $collectedCodes = [];
            foreach ([
                ['navigation.sidebar.item', null],
                ['entity.card.sidebar', 'sales.company:01960000-0000-7000-8000-000000000222'],
                ['entity.card.tab', 'sales.company:01960000-0000-7000-8000-000000000222'],
                ['entity.card.tab', 'sales.deal:01960000-0000-7000-8000-000000000333'],
                ['entity.card.tab', 'construction.ks2_act:01960000-0000-7000-8000-000000000444'],
                ['settings.module.panel', null],
            ] as [$slot, $entityRef]) {
                $resolved = $resolver->resolve(new PlacementMatchContext(
                    accountId: self::ACCOUNT_ID,
                    actorUserId: $userId,
                    activeCompanyId: self::COMPANY_ID,
                    slot: $slot,
                    entityRef: $entityRef,
                    activeCapabilities: $chiefAccountantCaps,
                    assignedAppSlots: ['plan:base', 'app:accounting'],
                    entitledTariffSlots: ['plan:base', 'app:accounting'],
                    entitledFeatures: ['accounting.aifina_federation.enabled'],
                ));
                foreach ($resolved as $pl) {
                    $collectedCodes[] = $pl->placementCode;
                }
            }

            self::assertSame([
                'aifina_main_nav',
                'aifina_counterparty_balance_widget',
                'aifina_company_reconciliation_tab',
                'aifina_deal_postings_tab',
                'aifina_ks2_accounting_tab',
                'aifina_settings_panel',
            ], $collectedCodes);

            $ctx = $this->makeContext($userId, ['plan:base', 'app:accounting']);
            $launched = $sso->issueLaunchToken(
                ctx: $ctx,
                appSlug: 'aifina',
                placementCode: 'aifina_ks2_accounting_tab',
                activeCapabilities: $chiefAccountantCaps,
                seatAllocationId: $seatId,
                entityRef: 'construction.ks2_act:01960000-0000-7000-8000-000000000444',
            );
            $redeemed = $sso->redeemLaunchToken(
                launchToken: $launched['launch_token'],
                expectedAudience: 'https://aifina.internal.flex1.ru',
                expectedNonce: $launched['nonce'],
                expectedAccountId: self::ACCOUNT_ID,
            );
            self::assertSame(900, $redeemed['expires_in']);
            self::assertSame('read_write', $redeemed['claims']['flexcrm']['seat_access_mode']);
        }
    }

    #[Test]
    public function ninetyEightBaseUsersGetZeroPlacementsZeroMcpToolsAndRedactedBadge(): void
    {
        $now = new DateTimeImmutable('2026-12-04T09:00:00Z', new DateTimeZone('UTC'));
        $federatedModule = new AiFinaFederatedModule();
        $installed = $this->makeInstalledAiFina($federatedModule, AppLifecycleState::Active, $now);
        $appRepo = $this->makeAppRepo($installed);
        $flsEnforcer = $this->makeFieldPolicyEnforcer([]);
        $sanitizer = new SduiPayloadSanitizer($flsEnforcer);
        $resolver = new PlacementResolver($appRepo, $sanitizer->sanitize(...));

        $linkRepo = $this->makeSeededLinkRepository($now);
        $authority = new AiFinaEntityAuthorityAdapter(
            links: $linkRepo,
            fieldPolicyEnforcer: $flsEnforcer,
            capabilitiesResolver: static fn (OperationContext $c): array => $c->hasLicensedAppSlot('app:accounting')
                ? ['aifina.ledger.read', 'aifina.reconciliation.read']
                : ['sales.deals.read'],
        );
        $query = new ResolveExternalEntityLinksQuery(
            links: $linkRepo,
            fieldPolicyEnforcer: $flsEnforcer,
            capabilitiesResolver: static fn (OperationContext $c): array => $c->hasLicensedAppSlot('app:accounting')
                ? ['aifina.ledger.read', 'aifina.reconciliation.read']
                : ['sales.deals.read'],
        );

        for ($userNo = 3; $userNo <= 100; ++$userNo) {
            $userId = sprintf('01960000-0000-7000-8000-%012d', $userNo);
            $isAccountOwnerWithoutSeat = ($userNo === 3);

            foreach ([
                ['navigation.sidebar.item', null],
                ['entity.card.sidebar', 'sales.company:01960000-0000-7000-8000-000000000222'],
                ['entity.card.tab', 'sales.company:01960000-0000-7000-8000-000000000222'],
                ['entity.card.tab', 'sales.deal:01960000-0000-7000-8000-000000000333'],
                ['entity.card.tab', 'construction.ks2_act:01960000-0000-7000-8000-000000000444'],
                ['settings.module.panel', null],
            ] as [$slot, $entityRef]) {
                $matchCtx = new PlacementMatchContext(
                    accountId: self::ACCOUNT_ID,
                    actorUserId: $userId,
                    activeCompanyId: self::COMPANY_ID,
                    slot: $slot,
                    entityRef: $entityRef,
                    activeCapabilities: ['sales.deals.read', 'aifina.ledger.read'],
                    assignedAppSlots: ['plan:base'],
                    entitledTariffSlots: ['plan:base', 'app:accounting'],
                    entitledFeatures: ['accounting.aifina_federation.enabled'],
                    isAccountOwner: $isAccountOwnerWithoutSeat,
                );
                self::assertSame([], $resolver->resolve($matchCtx));
                self::assertSame([], $federatedModule->resolveVisibleMcpTools($installed, $matchCtx));
            }

            $opCtx = $this->makeContext($userId, ['plan:base']);
            $batch = $authority->resolveSummaryBatch(
                refs: [
                    'aifina.invoice:'.self::INVOICE_ID,
                    'aifina.act_reconciliation:'.self::ACT_ID,
                    'aifina.posting_journal:'.self::JOURNAL_ID,
                ],
                ctx: $opCtx,
                activeCapabilities: ['sales.deals.read'],
            );

            self::assertSame('redacted_badge', $batch['aifina.invoice:'.self::INVOICE_ID]['status']);
            self::assertSame('accounting_restricted', $batch['aifina.invoice:'.self::INVOICE_ID]['badge_kind']);
            self::assertNull($batch['aifina.invoice:'.self::INVOICE_ID]['amount']);

            self::assertSame('redacted_badge', $batch['aifina.act_reconciliation:'.self::ACT_ID]['status']);
            self::assertNull($batch['aifina.act_reconciliation:'.self::ACT_ID]['amount']);

            // Anti-oracle ADR-N12: `aifina.posting_journal` returns `not_found` without seat
            self::assertSame('not_found', $batch['aifina.posting_journal:'.self::JOURNAL_ID]['status']);
            self::assertFalse($batch['aifina.posting_journal:'.self::JOURNAL_ID]['visible']);

            if ($isAccountOwnerWithoutSeat) {
                $queryOut = $query->execute(
                    new ResolveExternalEntityLinksInput(
                        externalEntityRefs: [
                            'aifina.invoice:'.self::INVOICE_ID,
                            'aifina.posting_journal:'.self::JOURNAL_ID,
                        ],
                    ),
                    $opCtx,
                );
                $decoded = $queryOut->decodedSummariesByRef();
                self::assertTrue($decoded['aifina.invoice:'.self::INVOICE_ID]['redacted']);
                self::assertSame('not_found', $decoded['aifina.posting_journal:'.self::JOURNAL_ID]['status']);
            }
        }
    }

    #[Test]
    public function localEntityLinkLookupRefusesAccountIdWhenCompanyProofIsMissing(): void
    {
        $probe = new \stdClass();
        $probe->companies = [];
        $links = new class($probe) implements ExternalEntityLinkRepository
        {
            public function __construct(private \stdClass $probe) {}

            public function upsert(ExternalEntityLink $link): ExternalEntityLink
            {
                return $link;
            }

            public function findByLocalEntityRef(string $accountId, string $companyId, string $localEntityRef): array
            {
                $this->probe->companies[] = $companyId;

                return [];
            }

            public function findByExternalEntityRefs(string $accountId, array $visibleCompanyIds, array $externalEntityRefs): array
            {
                return [];
            }
        };
        $query = new ResolveExternalEntityLinksQuery($links);
        $ctx = new OperationContext(
            accountId: SdkUuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: null,
            companyMode: 'single',
            visibleCompanyIds: [],
            actorUserId: SdkUuidV7::fromString('01960000-0000-7000-8000-000000000777'),
            activeRoleId: SdkUuidV7::fromString('01960000-0000-7000-8000-000000000901'),
            orgScopeLtree: 'root.hq',
            licensedAppSlots: ['app:accounting'],
            policyEpoch: 5,
            operationId: SdkUuidV7::fromString(UuidV7::generate()),
            idempotencyKey: 'idem-missing-company',
            traceparent: self::TRACEPARENT,
            deadlineMonotonicNs: 50_000_000_000,
            channel: 'rest',
        );

        try {
            $_ = $query->execute(
                new ResolveExternalEntityLinksInput(localEntityRef: 'sales.deal:01960000-0000-7000-8000-000000000333'),
                $ctx,
            );
            self::fail('Expected a missing company proof to fail closed.');
        } catch (DomainProblem $problem) {
            self::assertSame('vertical_host.active_company_required', $problem->errorCode);
            self::assertSame(403, $problem->httpStatus());
        }
        self::assertSame([], $probe->companies, 'The lookup must not run with the account id as a company.');

        $proven = new OperationContext(
            accountId: SdkUuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: null,
            companyMode: 'single',
            visibleCompanyIds: [self::COMPANY_ID],
            actorUserId: SdkUuidV7::fromString('01960000-0000-7000-8000-000000000777'),
            activeRoleId: SdkUuidV7::fromString('01960000-0000-7000-8000-000000000901'),
            orgScopeLtree: 'root.hq',
            licensedAppSlots: ['app:accounting'],
            policyEpoch: 5,
            operationId: SdkUuidV7::fromString(UuidV7::generate()),
            idempotencyKey: 'idem-visible-company',
            traceparent: self::TRACEPARENT,
            deadlineMonotonicNs: 50_000_000_000,
            channel: 'rest',
        );
        $resolved = $query->execute(
            new ResolveExternalEntityLinksInput(localEntityRef: 'sales.deal:01960000-0000-7000-8000-000000000333'),
            $proven,
        );
        self::assertSame([self::COMPANY_ID], $probe->companies);
        self::assertSame(0, $resolved->totalCount);
    }

    #[Test]
    public function postingJournalAntiOracleExistsAndResolveAccessPreventExistenceLeak(): void
    {
        $now = new DateTimeImmutable('2026-12-04T09:00:00Z', new DateTimeZone('UTC'));
        $linkRepo = $this->makeSeededLinkRepository($now);

        $invoiceRef = EntityRef::of('aifina.invoice', self::INVOICE_ID);
        $journalRef = EntityRef::of('aifina.posting_journal', self::JOURNAL_ID);

        $authority = new AiFinaEntityAuthorityAdapter(
            links: $linkRepo,
            capabilitiesResolver: static fn (OperationContext $c): array => $c->hasLicensedAppSlot('app:accounting')
                ? ['aifina.reconciliation.read'] // intentionally omit `aifina.ledger.read` on fallback!
                : ['sales.deals.read'],
        );

        // 1. Base employee WITHOUT `app:accounting` seat -> `exists()` returns FALSE for `aifina.posting_journal` (ADR-N12 anti-oracle!)
        $baseUserCtx = $this->makeContext('01960000-0000-7000-8000-000000000050', ['plan:base']);
        $existsForBaseUser = $authority->exists([$invoiceRef, $journalRef], $baseUserCtx, ['aifina.ledger.read']);
        self::assertTrue($existsForBaseUser[$invoiceRef->toUrn()]);
        self::assertFalse($existsForBaseUser[$journalRef->toUrn()]);

        // 2. Seat holder WITH `app:accounting` seat but WITHOUT `aifina.ledger.read` capability -> `exists()` STILL returns FALSE!
        $reconciliationOnlySeatCtx = $this->makeContext('01960000-0000-7000-8000-000000000002', ['plan:base', 'app:accounting']);
        $existsWithoutLedgerPerm = $authority->exists([$invoiceRef, $journalRef], $reconciliationOnlySeatCtx);
        self::assertTrue($existsWithoutLedgerPerm[$invoiceRef->toUrn()]);
        self::assertFalse($existsWithoutLedgerPerm[$journalRef->toUrn()]);

        $accessDecisions = $authority->resolveAccess(
            [
                new EntityAccessRequestItem($invoiceRef->type, $invoiceRef->id),
                new EntityAccessRequestItem($journalRef->type, $journalRef->id),
            ],
            $reconciliationOnlySeatCtx,
            ['aifina.reconciliation.read'],
        );
        self::assertTrue($accessDecisions[$invoiceRef->toUrn()]->visible);
        self::assertFalse($accessDecisions[$journalRef->toUrn()]->visible);

        // 3. Authorized accountant WITH `app:accounting` seat AND `aifina.ledger.read` -> `exists()` returns TRUE!
        $existsForAccountant = $authority->exists(
            [$invoiceRef, $journalRef],
            $reconciliationOnlySeatCtx,
            ['aifina.reconciliation.read', 'aifina.ledger.read'],
        );
        self::assertTrue($existsForAccountant[$invoiceRef->toUrn()]);
        self::assertTrue($existsForAccountant[$journalRef->toUrn()]);
    }

    #[Test]
    public function replayedLaunchTokenRejectedAndSeatRevocationTriggersWebhook(): void
    {
        $now = new DateTimeImmutable('2026-12-04T09:00:00Z', new DateTimeZone('UTC'));
        $federatedModule = new AiFinaFederatedModule();
        $installed = $this->makeInstalledAiFina($federatedModule, AppLifecycleState::Active, $now);
        $appRepo = $this->makeAppRepo($installed);
        $issuer = Ed25519SiblingTokenIssuer::generateForTesting();

        $epochs = [];
        $jtiStore = [];
        /** @var list<array<string, mixed>> $sentWebhooks */
        $sentWebhooks = [];

        $gateway = new ProxymaSiblingGateway(
            transport: static function (array $req) use (&$sentWebhooks): array {
                $sentWebhooks[] = $req;

                return ['status' => 200, 'body' => ['ok' => true]];
            },
            webhookSigningSecret: 'whsec_test_aifina_revocation_secret_key',
        );

        $sso = $this->makeSso(
            $appRepo,
            $issuer,
            $now,
            $epochs,
            $jtiStore,
            static function (ExternalSessionRevokedV1 $ev, OperationContext $c) use ($gateway, $now): array {
                $res = $gateway->deliverSessionRevokedWebhook(
                    event: $ev,
                    deadlineMonotonicNs: $c->deadlineMonotonicNs,
                    nowMonotonicNs: $c->deadlineMonotonicNs - 2_000_000_000,
                    unixTimestamp: $now->getTimestamp(),
                );

                return ['delivery_id' => $res['delivery_id'], 'delivered' => $res['delivered']];
            },
        );

        $accountantId = '01960000-0000-7000-8000-000000000001';
        $ctx = $this->makeContext($accountantId, ['plan:base', 'app:accounting']);

        $launched = $sso->issueLaunchToken(
            ctx: $ctx,
            appSlug: 'aifina',
            placementCode: 'aifina_main_nav',
            activeCapabilities: ['aifina.ledger.read'],
            seatAllocationId: '01960000-0000-7000-8000-990000000001',
        );

        $firstRedeem = $sso->redeemLaunchToken(
            launchToken: $launched['launch_token'],
            expectedAudience: 'https://aifina.internal.flex1.ru',
            expectedNonce: $launched['nonce'],
            expectedAccountId: self::ACCOUNT_ID,
        );
        self::assertNotEmpty($firstRedeem['access_token']);

        // Replay of the exact same launch_token MUST fail with 401!
        try {
            $_ = $sso->redeemLaunchToken(
                launchToken: $launched['launch_token'],
                expectedAudience: 'https://aifina.internal.flex1.ru',
                expectedNonce: $launched['nonce'],
                expectedAccountId: self::ACCOUNT_ID,
            );
            self::fail('Expected replayed launch_token to be rejected with 401.');
        } catch (DomainProblem $e) {
            self::assertSame('auth.sibling_launch_token_replayed', $e->errorCode);
            self::assertSame(401, $e->httpStatus());
        }

        // Revoking `app:accounting` bumps app_grant_epoch and sends Standard Webhooks 1.0
        $revokeAction = new RevokeSiblingSessionsAction($sso);
        $revoked = $revokeAction->execute(
            new RevokeSiblingSessionsInput(
                appSlug: 'aifina',
                subjectUserId: $accountantId,
                reasonCode: 'app_seat_revoked',
                minValidAppSeatEpoch: 10,
                minValidRoleEpoch: 4,
            ),
            $ctx,
        );

        self::assertTrue($revoked->delivered);
        self::assertSame(2, $revoked->newAppGrantEpoch);
        self::assertCount(1, $sentWebhooks);
        self::assertArrayHasKey('webhook-id', $sentWebhooks[0]['headers']);
        self::assertArrayHasKey('webhook-timestamp', $sentWebhooks[0]['headers']);
        self::assertStringStartsWith('v1,', $sentWebhooks[0]['headers']['webhook-signature']);
        self::assertStringContainsString('flexcrm.sibling.session_revoked.v1', $sentWebhooks[0]['body']);
    }

    #[Test]
    public function graceOverQuotaStripsWriteScopesFromOboToken(): void
    {
        $now = new DateTimeImmutable('2026-12-04T09:00:00Z', new DateTimeZone('UTC'));
        $federatedModule = new AiFinaFederatedModule();
        $installed = $this->makeInstalledAiFina($federatedModule, AppLifecycleState::GraceOverQuota, $now);
        $appRepo = $this->makeAppRepo($installed);
        $issuer = Ed25519SiblingTokenIssuer::generateForTesting();

        $epochs = [];
        $jtiStore = [];
        $sso = $this->makeSso($appRepo, $issuer, $now, $epochs, $jtiStore);

        $accountantId = '01960000-0000-7000-8000-000000000001';
        $ctx = $this->makeContext($accountantId, ['plan:base', 'app:accounting']);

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
            seatAllocationId: '01960000-0000-7000-8000-990000000001',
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
        self::assertNotContains('aifina.payments.draft', $flex['granted_scopes']);
        self::assertNotContains('aifina.reconciliation.manage', $flex['granted_scopes']);
        self::assertNotContains('aifina.settings.manage', $flex['granted_scopes']);
        self::assertSame(['aifina.ledger.read', 'aifina.reconciliation.read'], $flex['granted_scopes']);
    }

    private function makeInstalledAiFina(
        AiFinaFederatedModule $module,
        AppLifecycleState $state,
        DateTimeImmutable $now,
    ): InstalledApp {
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
            seedChecksumSha256: str_repeat('d', 64),
            manifestSnapshot: $module->readManifestJson(),
            installedBy: '01960000-0000-7000-8000-000000000003',
            installedAt: $now,
            updatedAt: $now,
        );
    }

    private function makeAppRepo(InstalledApp $app): InstalledAppRepository
    {
        return new readonly class($app) implements InstalledAppRepository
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
    }

    /**
     * @param array<string, int> $epochs
     * @param array<string, string> $jtiStore
     */
    private function makeSso(
        InstalledAppRepository $appRepo,
        Ed25519SiblingTokenIssuer $issuer,
        DateTimeImmutable $now,
        array &$epochs,
        array &$jtiStore,
        ?Closure $webhookSender = null,
    ): SiblingSsoDelegationService {
        $tariffGate = new readonly class implements TariffGatePort
        {
            public function withinRequest(Closure $work): mixed
            {
                return $work($this);
            }
            public function hasFeature(string $accountId, string $featureKey, bool $write = false, int $minimumEpoch = 1): bool
            {
                return true;
            }
            public function requireFeature(string $accountId, string $featureKey, bool $write = false, int $minimumEpoch = 1): EntitlementDecision
            {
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
            installedApps: $appRepo,
            tokenIssuer: $issuer,
            tariffGate: $tariffGate,
            grantEpochReader: static fn (string $k): int => $epochs[$k] ?? 1,
            grantEpochIncrementer: static function (string $k) use (&$epochs): int {
                $epochs[$k] = ($epochs[$k] ?? 1) + 1;

                return $epochs[$k];
            },
            launchJtiStore: static function (string $k, string $nonce) use (&$jtiStore): void {
                $jtiStore[$k] = $nonce;
            },
            launchJtiAtomicConsumer: static function (string $k) use (&$jtiStore): ?string {
                if (! isset($jtiStore[$k])) {
                    return null;
                }
                $v = $jtiStore[$k];
                unset($jtiStore[$k]);

                return $v;
            },
            revocationWebhookSender: $resolvedWebhookSender,
            clock: static fn (): DateTimeImmutable => $now,
        );
    }

    private function makeSeededLinkRepository(DateTimeImmutable $now): ExternalEntityLinkRepository
    {
        $items = [
            new ExternalEntityLink(
                id: UuidV7::generate(),
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_ID,
                externalEntityType: 'aifina.invoice',
                externalEntityId: self::INVOICE_ID,
                externalDocNumber: 'INV-2026-0041',
                externalDocDate: '2026-12-01',
                externalStatus: 'posted',
                localEntityRef: 'sales.deal:01960000-0000-7000-8000-000000000333',
                linkRole: 'primary_source',
                accountingAccountCode: '62.01',
                totalNetMinor: 10000000,
                totalVatMinor: 2200000,
                totalGrossMinor: 12200000,
                currency: 'RUB',
                lastOperationId: UuidV7::generate(),
                lastSyncedAt: $now,
            ),
            new ExternalEntityLink(
                id: UuidV7::generate(),
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_ID,
                externalEntityType: 'aifina.act_reconciliation',
                externalEntityId: self::ACT_ID,
                externalDocNumber: 'ACT-2026-0009',
                externalDocDate: '2026-12-02',
                externalStatus: 'posted',
                localEntityRef: 'sales.company:01960000-0000-7000-8000-000000000222',
                linkRole: 'reconciliation_subject',
                accountingAccountCode: '62.01',
                totalNetMinor: 10000000,
                totalVatMinor: 2200000,
                totalGrossMinor: 12200000,
                currency: 'RUB',
                lastOperationId: UuidV7::generate(),
                lastSyncedAt: $now,
            ),
            new ExternalEntityLink(
                id: UuidV7::generate(),
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_ID,
                externalEntityType: 'aifina.posting_journal',
                externalEntityId: self::JOURNAL_ID,
                externalDocNumber: 'GL-62-0088',
                externalDocDate: '2026-12-02',
                externalStatus: 'posted',
                localEntityRef: 'construction.ks2_act:01960000-0000-7000-8000-000000000444',
                linkRole: 'posting_result',
                accountingAccountCode: '62.01',
                totalNetMinor: 10000000,
                totalVatMinor: 2200000,
                totalGrossMinor: 12200000,
                currency: 'RUB',
                lastOperationId: UuidV7::generate(),
                lastSyncedAt: $now,
            ),
        ];

        return new class($items) implements ExternalEntityLinkRepository
        {
            /** @var list<ExternalEntityLink> */
            private array $store;

            /** @param list<ExternalEntityLink> $seed */
            public function __construct(array $seed)
            {
                $this->store = $seed;
            }

            public function upsert(ExternalEntityLink $link): ExternalEntityLink
            {
                $this->store[] = $link;

                return $link;
            }

            public function findByLocalEntityRef(string $accountId, string $companyId, string $localEntityRef): array
            {
                return array_values(array_filter(
                    $this->store,
                    static fn (ExternalEntityLink $l): bool => $l->accountId === $accountId
                        && $l->companyId === $companyId
                        && $l->localEntityRef === $localEntityRef,
                ));
            }

            public function findByExternalEntityRefs(string $accountId, array $visibleCompanyIds, array $externalEntityRefs): array
            {
                $out = [];
                foreach ($this->store as $link) {
                    if (
                        $link->accountId === $accountId
                        && in_array($link->companyId, $visibleCompanyIds, true)
                        && in_array($link->externalEntityRef(), $externalEntityRefs, true)
                    ) {
                        $out[$link->externalEntityRef()] = $link;
                    }
                }

                return $out;
            }
        };
    }

    /**
     * @param list<string> $hiddenFields
     */
    private function makeFieldPolicyEnforcer(array $hiddenFields): FieldPolicyEnforcer
    {
        return new readonly class($hiddenFields) implements FieldPolicyEnforcer
        {
            /** @param list<string> $hidden */
            public function __construct(private array $hidden) {}
            public function assertWrite(ResolvedFieldPolicy $policy, array $input): void {}
            public function assertQuery(ResolvedFieldPolicy $policy, array $query): void {}
            public function projectRead(ResolvedFieldPolicy $policy, array $record): array
            {
                foreach ($this->hidden as $f) {
                    unset($record[$f]);
                }

                return $record;
            }
            public function redactForAi(ResolvedFieldPolicy $policy, array $record): array
            {
                return $this->projectRead($policy, $record);
            }
        };
    }

    /**
     * @param list<string> $slots
     */
    private function makeContext(string $actorUserId, array $slots): OperationContext
    {
        return new OperationContext(
            accountId: SdkUuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: SdkUuidV7::fromString(self::COMPANY_ID),
            companyMode: 'single',
            visibleCompanyIds: [self::COMPANY_ID],
            actorUserId: SdkUuidV7::fromString($actorUserId),
            activeRoleId: SdkUuidV7::fromString('01960000-0000-7000-8000-000000000901'),
            orgScopeLtree: 'root.hq',
            licensedAppSlots: $slots,
            policyEpoch: 5,
            operationId: SdkUuidV7::fromString(UuidV7::generate()),
            idempotencyKey: 'idem-'.UuidV7::generate(),
            traceparent: self::TRACEPARENT,
            deadlineMonotonicNs: 50_000_000_000,
            channel: 'rest',
        );
    }
}

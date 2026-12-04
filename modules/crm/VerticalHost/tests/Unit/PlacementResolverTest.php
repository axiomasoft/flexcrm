<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Entitlements\EntitlementDecision;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\VerticalHost\Application\Queries\ResolvePlacementsInput;
use FlexCrm\Modules\VerticalHost\Application\Queries\ResolvePlacementsQuery;
use FlexCrm\Modules\VerticalHost\Application\Services\PlacementResolver;
use FlexCrm\Modules\VerticalHost\Application\Services\ThreeWaySeedSynchronizer;
use FlexCrm\Modules\VerticalHost\Application\Services\VerticalCoreWiringOrchestrator;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\InstalledAppRepository;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\SeededArtifactRepository;
use FlexCrm\Modules\VerticalHost\Domain\Entities\AppLifecycleEvent;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use FlexCrm\Modules\VerticalHost\Domain\Entities\SeededArtifact;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppCode;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\PlacementMatchContext;
use FlexCrm\Modules\VerticalHost\Infrastructure\Packman\CompiledVerticalRegistry;
use FlexCrm\Modules\VerticalHost\Infrastructure\Packman\PackmanVerticalAdapter;
use FlexCrm\Modules\VerticalHost\Presentation\SduiPayloadSanitizer;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionNamedType;

$repoRoot = dirname(__DIR__, 5);
require_once $repoRoot.'/packages/kernel/src/Identifiers/UuidV7.php';
require_once $repoRoot.'/packages/kernel/src/Json/JsonObject.php';
require_once $repoRoot.'/packages/kernel/src/Json/DuplicateJsonKeyException.php';
require_once $repoRoot.'/packages/kernel/src/Json/StreamingJsonLexer.php';
require_once $repoRoot.'/packages/kernel/src/Json/JcsCanonicalizer.php';
require_once $repoRoot.'/packages/kernel/src/Problem/ProblemCategory.php';
require_once $repoRoot.'/packages/kernel/src/Problem/FieldViolation.php';
require_once $repoRoot.'/packages/kernel/src/Problem/DomainProblem.php';
require_once $repoRoot.'/packages/kernel/src/Entitlements/EntitlementDecision.php';
require_once $repoRoot.'/packages/kernel/src/Entitlements/TariffGatePort.php';
require_once $repoRoot.'/packages/sdk/src/ValueObjects/UuidV7.php';
require_once $repoRoot.'/packages/sdk/src/Attributes/HttpMethod.php';
require_once $repoRoot.'/packages/sdk/src/Attributes/IdempotencyPolicy.php';
require_once $repoRoot.'/packages/sdk/src/Attributes/HitlPolicy.php';
require_once $repoRoot.'/packages/sdk/src/Attributes/Operation.php';
require_once $repoRoot.'/packages/sdk/src/Attributes/ExposeRest.php';
require_once $repoRoot.'/packages/sdk/src/Attributes/ExposeWire.php';
require_once $repoRoot.'/packages/sdk/src/Attributes/ExposeMcp.php';
require_once $repoRoot.'/packages/sdk/src/Attributes/RequiresPermission.php';
require_once $repoRoot.'/packages/sdk/src/Attributes/FromQuery.php';
require_once $repoRoot.'/packages/sdk/src/Operations/OperationContext.php';
require_once $repoRoot.'/packages/sdk/src/Verticals/PurgeBlocker.php';
require_once $repoRoot.'/packages/sdk/src/Verticals/VerticalEntityTypeContributor.php';
require_once $repoRoot.'/packages/sdk/src/Verticals/VerticalLifecycleHook.php';
require_once $repoRoot.'/packages/sdk/src/Verticals/VerticalModule.php';
require_once $repoRoot.'/modules/crm/Access/src/Contracts/FieldPolicyMode.php';
require_once $repoRoot.'/modules/crm/Access/src/Contracts/ResolvedFieldPolicy.php';
require_once $repoRoot.'/modules/crm/Access/src/Contracts/FieldPolicyEnforcer.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Domain/ValueObjects/AppCode.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Domain/ValueObjects/AppLifecycleState.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Domain/ValueObjects/PlacementMatchContext.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Domain/ValueObjects/ResolvedPlacement.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Domain/Entities/InstalledApp.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Domain/Entities/SeededArtifact.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Domain/Entities/AppLifecycleEvent.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Domain/Contracts/InstalledAppRepository.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Domain/Contracts/SeededArtifactRepository.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Domain/Contracts/VerticalRegistry.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Presentation/SduiPayloadSanitizer.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Application/Services/PlacementResolver.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Application/Services/ThreeWaySeedSynchronizer.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Application/Services/VerticalCoreWiringOrchestrator.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Application/Queries/ResolvePlacementsInput.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Application/Queries/ResolvePlacementsOutput.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Application/Queries/ResolvePlacementsQuery.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Infrastructure/Packman/CompiledVerticalRegistry.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Infrastructure/Packman/PackmanVerticalAdapter.php';

final class PlacementResolverTest extends TestCase
{
    private const string ACCOUNT_ID = '0194f3a0-0901-7000-8000-000000000010';
    private const string COMPANY_ID = '0194f3a0-0901-7000-8000-000000000011';
    private const string USER_ID = '0194f3a0-0901-7000-8000-000000000012';
    private const string OWNER_ID = '0194f3a0-0901-7000-8000-000000000013';

    #[Test]
    public function returnsPlacementsOnlyWhenAllFiveFactorsMatch(): void
    {
        $installed = $this->makeInstalledAccountingApp();
        $repoCalls = 0;
        $repo = $this->singleAppRepo($installed, $repoCalls);

        $sanitizer = $this->makeSanitizer();

        /** @var array<string, string> $redisStore */
        $redisStore = [];
        $resolver = new PlacementResolver(
            installedApps: $repo,
            sduiSanitizer: $sanitizer,
            cacheReader: static function (string $key) use (&$redisStore): ?string {
                return $redisStore[$key] ?? null;
            },
            cacheWriter: static function (string $key, string $val) use (&$redisStore): void {
                $redisStore[$key] = $val;
            },
        );

        $ctxEpoch1 = new PlacementMatchContext(
            accountId: self::ACCOUNT_ID,
            actorUserId: self::USER_ID,
            activeCompanyId: self::COMPANY_ID,
            slot: 'entity.card.sidebar',
            entityRef: 'sales.company:0194f3a0-0901-7000-8000-000000000099',
            roleEpoch: 3,
            appSeatEpoch: 7,
            activeCapabilities: ['aifina.ledger.read'],
            assignedAppSlots: ['plan:base', 'app:accounting'],
            entitledTariffSlots: ['plan:base', 'app:accounting'],
            entitledFeatures: ['accounting.aifina_federation.enabled'],
        );

        self::assertStringStartsWith('{ui:'.self::ACCOUNT_ID.'}:placements:', $ctxEpoch1->redisCacheKey());

        $firstResolved = $resolver->resolve($ctxEpoch1);
        self::assertCount(1, $firstResolved);
        self::assertSame('aifina_counterparty_balance_widget', $firstResolved[0]->placementCode);
        self::assertSame(1, $repoCalls);

        // Second call at same role_epoch=3 & appSeatEpoch=7 hits Redis `{ui:<acc>}` cache (0 DB queries)
        $cachedResolved = $resolver->resolve($ctxEpoch1);
        self::assertCount(1, $cachedResolved);
        self::assertSame(1, $repoCalls);

        // Bumping appSeatEpoch (7 -> 8) or roleEpoch (3 -> 4) invalidates cache key and re-evaluates!
        $ctxSeatEpochBumped = new PlacementMatchContext(
            accountId: self::ACCOUNT_ID,
            actorUserId: self::USER_ID,
            activeCompanyId: self::COMPANY_ID,
            slot: 'entity.card.sidebar',
            entityRef: 'sales.company:0194f3a0-0901-7000-8000-000000000099',
            roleEpoch: 3,
            appSeatEpoch: 8,
            activeCapabilities: ['aifina.ledger.read'],
            assignedAppSlots: ['plan:base'],
            entitledTariffSlots: ['plan:base', 'app:accounting'],
            entitledFeatures: ['accounting.aifina_federation.enabled'],
        );
        self::assertSame([], $resolver->resolve($ctxSeatEpochBumped));
        self::assertSame(2, $repoCalls);

        // Non-matching target entity (`tasks.task`) returns empty
        $wrongEntityCtx = new PlacementMatchContext(
            accountId: self::ACCOUNT_ID,
            actorUserId: self::USER_ID,
            activeCompanyId: self::COMPANY_ID,
            slot: 'entity.card.sidebar',
            entityRef: 'tasks.task:0194f3a0-0901-7000-8000-000000000099',
            roleEpoch: 3,
            appSeatEpoch: 7,
            activeCapabilities: ['aifina.ledger.read'],
            assignedAppSlots: ['plan:base', 'app:accounting'],
            entitledTariffSlots: ['plan:base', 'app:accounting'],
            entitledFeatures: ['accounting.aifina_federation.enabled'],
        );
        self::assertSame([], $resolver->resolve($wrongEntityCtx));

        // PlacementResolver unconditionally routes raw SDUI payloads through SduiPayloadSanitizer
        // (even when fieldPolicy is null, forbidden keys/handlers and unsafe URIs are stripped/rejected!)
        $sduiNoPolicyCtx = new PlacementMatchContext(
            accountId: self::ACCOUNT_ID,
            actorUserId: self::USER_ID,
            activeCompanyId: self::COMPANY_ID,
            slot: 'entity.card.sidebar',
            entityRef: 'sales.company:0194f3a0-0901-7000-8000-000000000099',
            roleEpoch: 3,
            appSeatEpoch: 7,
            activeCapabilities: ['aifina.ledger.read'],
            assignedAppSlots: ['plan:base', 'app:accounting'],
            entitledTariffSlots: ['plan:base', 'app:accounting'],
            entitledFeatures: ['accounting.aifina_federation.enabled'],
            fieldPolicy: null,
            rawSduiPayloadsByCode: [
                'aifina_counterparty_balance_widget' => [
                    'widget' => 'balance_card',
                    'onClick' => 'evil()',
                    'dangerouslySetInnerHTML' => '<b>x</b>',
                    'rawHtml' => '<i>y</i>',
                    'script' => 'alert(1)',
                    'data' => ['receivable_minor' => 150000],
                ],
            ],
        );
        $resolvedNoPolicy = $resolver->resolve($sduiNoPolicyCtx);
        self::assertCount(1, $resolvedNoPolicy);
        $sanitizedNoPolicy = (string) $resolvedNoPolicy[0]->sanitizedSduiJson;
        self::assertStringNotContainsString('onClick', $sanitizedNoPolicy);
        self::assertStringNotContainsString('dangerouslySetInnerHTML', $sanitizedNoPolicy);
        self::assertStringNotContainsString('rawHtml', $sanitizedNoPolicy);
        self::assertStringNotContainsString('script', $sanitizedNoPolicy);
        self::assertStringContainsString('receivable_minor', $sanitizedNoPolicy);

        // With FieldPolicy, PlacementResolver::resolve() also runs FLS projection via SduiPayloadSanitizer
        $dummyPolicy = ResolvedFieldPolicy::fromRules([]);
        $sduiWithPolicyCtx = new PlacementMatchContext(
            accountId: self::ACCOUNT_ID,
            actorUserId: self::USER_ID,
            activeCompanyId: self::COMPANY_ID,
            slot: 'entity.card.sidebar',
            entityRef: 'sales.company:0194f3a0-0901-7000-8000-000000000099',
            roleEpoch: 3,
            appSeatEpoch: 7,
            activeCapabilities: ['aifina.ledger.read'],
            assignedAppSlots: ['plan:base', 'app:accounting'],
            entitledTariffSlots: ['plan:base', 'app:accounting'],
            entitledFeatures: ['accounting.aifina_federation.enabled'],
            fieldPolicy: $dummyPolicy,
            rawSduiPayloadsByCode: [
                'aifina_counterparty_balance_widget' => [
                    'widget' => 'balance_card',
                    'onClick' => 'evil()',
                    'data' => [
                        'receivable_minor' => 150000,
                        'internal_margin_minor' => 45000,
                    ],
                ],
            ],
        );
        $resolvedWithPolicy = $resolver->resolve($sduiWithPolicyCtx);
        self::assertCount(1, $resolvedWithPolicy);
        $sanitized = (string) $resolvedWithPolicy[0]->sanitizedSduiJson;
        self::assertStringNotContainsString('internal_margin_minor', $sanitized);
        self::assertStringNotContainsString('onClick', $sanitized);
        self::assertStringContainsString('receivable_minor', $sanitized);

        // Unsafe javascript: URI in SDUI payload is rejected fail-closed during PlacementResolver::resolve()
        $unsafeUriCtx = new PlacementMatchContext(
            accountId: self::ACCOUNT_ID,
            actorUserId: self::USER_ID,
            activeCompanyId: self::COMPANY_ID,
            slot: 'entity.card.sidebar',
            entityRef: 'sales.company:0194f3a0-0901-7000-8000-000000000099',
            roleEpoch: 3,
            appSeatEpoch: 7,
            activeCapabilities: ['aifina.ledger.read'],
            assignedAppSlots: ['plan:base', 'app:accounting'],
            entitledTariffSlots: ['plan:base', 'app:accounting'],
            entitledFeatures: ['accounting.aifina_federation.enabled'],
            rawSduiPayloadsByCode: [
                'aifina_counterparty_balance_widget' => ['link' => 'javascript:alert(1)'],
            ],
        );
        try {
            $_bad = $resolver->resolve($unsafeUriCtx);
            self::fail('Expected DomainProblem rejecting unsafe javascript: URI.');
        } catch (DomainProblem $problem) {
            self::assertSame('vertical_host.unsafe_sdui_uri', $problem->errorCode);
        }
    }

    #[Test]
    public function resolvePlacementsQueryRequiresPermissionAndFailsClosedWithoutSeatHydrator(): void
    {
        $queryRef = new ReflectionClass(ResolvePlacementsQuery::class);
        $permAttrs = $queryRef->getAttributes(RequiresPermission::class);
        self::assertCount(1, $permAttrs);
        /** @var RequiresPermission $permAttr */
        $permAttr = $permAttrs[0]->newInstance();
        self::assertSame('vertical_host.placements.view', $permAttr->permissionKey);

        $installed = $this->makeInstalledAccountingApp();
        $calls = 0;
        $resolver = new PlacementResolver($this->singleAppRepo($installed, $calls), $this->makeSanitizer());

        $opCtx = new OperationContext(
            accountId: SdkUuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: SdkUuidV7::fromString(self::COMPANY_ID),
            companyMode: 'company',
            visibleCompanyIds: [self::COMPANY_ID],
            actorUserId: SdkUuidV7::fromString(self::OWNER_ID),
            activeRoleId: SdkUuidV7::fromString('0194f3a0-0901-7000-8000-000000000021'),
            orgScopeLtree: 'root',
            licensedAppSlots: ['plan:base', 'app:accounting'],
            policyEpoch: 1,
            operationId: SdkUuidV7::fromString('0194f3a0-0901-7000-8000-000000000022'),
            idempotencyKey: null,
            traceparent: '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
            deadlineMonotonicNs: hrtime(true) + 5_000_000_000,
            channel: 'rest',
        );

        // Without personal AppSeat hydrator, ResolvePlacementsQuery must fail closed (NEVER copy licensedAppSlots!)
        $unhydratedQuery = new ResolvePlacementsQuery($resolver);
        try {
            $_out = $unhydratedQuery->execute(new ResolvePlacementsInput('entity.card.sidebar', 'sales.company:1'), $opCtx);
            self::fail('Expected ResolvePlacementsQuery to fail closed when seat hydrator is absent.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('entitlements.app_seat_required', $problem->errorCode);
        }

        // With real hydrator returning empty personal assignedAppSlots, actor gets 0 placements
        $hydratedNoSeatQuery = new ResolvePlacementsQuery(
            $resolver,
            static fn (OperationContext $c, ResolvePlacementsInput $in): PlacementMatchContext => new PlacementMatchContext(
                accountId: $c->accountId->value,
                actorUserId: $c->actorUserId->value,
                activeCompanyId: $c->activeCompanyId?->value ?? $c->accountId->value,
                slot: $in->slot,
                entityRef: $in->entity_ref,
                activeCapabilities: ['aifina.ledger.read'],
                assignedAppSlots: ['plan:base'],
                entitledTariffSlots: $c->licensedAppSlots,
                entitledFeatures: ['accounting.aifina_federation.enabled'],
                isAccountOwner: true,
            ),
        );
        $out = $hydratedNoSeatQuery->execute(
            new ResolvePlacementsInput('entity.card.sidebar', 'sales.company:0194f3a0-0901-7000-8000-000000000099'),
            $opCtx,
        );
        self::assertSame(0, $out->totalCount);
        self::assertSame([], $out->placements);
    }

    #[Test]
    public function bindsPackmanSpiContractsByPureCompositionWithoutInheritance(): void
    {
        $ref = new ReflectionClass(PackmanVerticalAdapter::class);
        self::assertFalse($ref->getParentClass(), 'PackmanVerticalAdapter must have zero extends (pure composition).');

        $expectedContracts = PackmanVerticalAdapter::expectedContractInterfaces();
        self::assertCount(9, $expectedContracts);

        $ctor = $ref->getConstructor();
        self::assertNotNull($ctor);
        $paramTypeNames = [];
        foreach ($ctor->getParameters() as $param) {
            $type = $param->getType();
            if ($type instanceof ReflectionNamedType) {
                $paramTypeNames[] = $type->getName();
            }
        }

        self::assertNotContains(\Closure::class, $paramTypeNames, 'Untyped Closure registrar delegate must not be used.');
        foreach ($expectedContracts as $contractFqcn) {
            self::assertContains($contractFqcn, $paramTypeNames, sprintf('Missing typed composition dependency for %s.', $contractFqcn));
        }

        $installed = $this->makeInstalledAccountingApp();
        $calls = 0;
        $repo = $this->singleAppRepo($installed, $calls);
        $resolver = new PlacementResolver($repo, $this->makeSanitizer());
        $seedRepo = new class implements SeededArtifactRepository
        {
            public function listByInstalledApp(string $accountId, string $installedAppId): array { return []; }
            public function upsert(SeededArtifact $artifact): void {}
        };
        $sync = new ThreeWaySeedSynchronizer($seedRepo);
        $wiring = new VerticalCoreWiringOrchestrator();
        $registry = new CompiledVerticalRegistry(['aifina' => ['slug' => 'aifina', 'delivery_tier' => 'external_app', 'tariff_slot' => 'app:accounting']]);

        // Fail-closed TariffGatePort check when null
        $failClosedAdapter = new PackmanVerticalAdapter(
            verticalRegistry: $registry,
            installedApps: $repo,
            seedSynchronizer: $sync,
            wiringOrchestrator: $wiring,
            placementResolver: $resolver,
            tariffGate: null,
        );
        try {
            $_allowed = $failClosedAdapter->assertActivationAllowed(self::ACCOUNT_ID, 'aifina');
            self::fail('Expected PackmanVerticalAdapter::assertActivationAllowed() to fail closed when TariffGatePort is null.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('entitlements.tariff_slot_required', $problem->errorCode);
        }

        if (interface_exists(\Packman\Modules\Contracts\Definition\ModuleRegistrar::class)) {
            $registrar = $this->createStub(\Packman\Modules\Contracts\Definition\ModuleRegistrar::class);
            $activationGate = $this->createStub(\Packman\Modules\Contracts\Lifecycle\ModuleActivationGate::class);
            $enableHook = $this->createStub(\Packman\Modules\Contracts\Lifecycle\EnableHook::class);
            $upgradeHook = $this->createStub(\Packman\Modules\Contracts\Lifecycle\UpgradeHook::class);
            $disableHook = $this->createStub(\Packman\Modules\Contracts\Lifecycle\DisableHook::class);
            $purgeHook = $this->createStub(\Packman\Modules\Contracts\Lifecycle\PurgeHook::class);
            $entityHook = $this->createStub(\Packman\Modules\Contracts\Entities\EntityRegistryHook::class);
            $panelPlugin = $this->createStub(\Packman\Panels\Contracts\Registry\PanelPlugin::class);
            $panelAdmissionGate = $this->createStub(\Packman\Panels\Contracts\Admission\PanelAdmissionGate::class);

            $boundAdapter = new PackmanVerticalAdapter(
                verticalRegistry: $registry,
                installedApps: $repo,
                seedSynchronizer: $sync,
                wiringOrchestrator: $wiring,
                placementResolver: $resolver,
                tariffGate: null,
                moduleRegistrar: $registrar,
                moduleActivationGate: $activationGate,
                enableHook: $enableHook,
                upgradeHook: $upgradeHook,
                disableHook: $disableHook,
                purgeHook: $purgeHook,
                entityRegistryHook: $entityHook,
                panelPlugin: $panelPlugin,
                panelAdmissionGate: $panelAdmissionGate,
            );
            $composed = $boundAdapter->composedContracts();
            self::assertCount(9, $composed);
            foreach ($expectedContracts as $contractFqcn) {
                self::assertArrayHasKey($contractFqcn, $composed);
                self::assertInstanceOf($contractFqcn, $composed[$contractFqcn]);
            }
        }
    }

    #[Test]
    public function deniesAccountOwnerWithoutPersonalAppSeat(): void
    {
        $installed = $this->makeInstalledAccountingApp();
        $calls = 0;
        $repo = $this->singleAppRepo($installed, $calls);
        $resolver = new PlacementResolver($repo, $this->makeSanitizer());

        // Account owner holds full capabilities (`org.account.manage_ownership`, `aifina.ledger.read`)
        // and account has `app:accounting` on tariff, BUT owner has NO personal seat in `access.acc_app_seat_assignments`!
        $ownerWithoutSeatCtx = new PlacementMatchContext(
            accountId: self::ACCOUNT_ID,
            actorUserId: self::OWNER_ID,
            activeCompanyId: self::COMPANY_ID,
            slot: 'entity.card.sidebar',
            entityRef: 'sales.company:0194f3a0-0901-7000-8000-000000000099',
            roleEpoch: 1,
            appSeatEpoch: 1,
            activeCapabilities: ['org.account.manage_ownership', 'org.seats.manage', 'aifina.ledger.read'],
            assignedAppSlots: ['plan:base'],
            entitledTariffSlots: ['plan:base', 'app:accounting'],
            entitledFeatures: ['accounting.aifina_federation.enabled'],
            isAccountOwner: true,
        );

        // 1. Owner without personal AppSeat receives ZERO placements
        self::assertSame([], $resolver->resolve($ownerWithoutSeatCtx));

        // 2. Owner without personal AppSeat receives 403 entitlements.app_seat_required on app entry
        try {
            $_ok = $resolver->assertAppEntryAllowed($installed, $ownerWithoutSeatCtx);
            self::fail('Expected DomainProblem 403 entitlements.app_seat_required.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('entitlements.app_seat_required', $problem->errorCode);
        }
    }

    private function makeSanitizer(): SduiPayloadSanitizer
    {
        $enforcer = new class implements FieldPolicyEnforcer
        {
            public function assertWrite(ResolvedFieldPolicy $policy, array $input): void {}

            public function assertQuery(ResolvedFieldPolicy $policy, array $query): void {}

            public function projectRead(ResolvedFieldPolicy $policy, array $record): array
            {
                unset($record['internal_margin_minor']);

                return $record;
            }

            public function redactForAi(ResolvedFieldPolicy $policy, array $record): array
            {
                return $this->projectRead($policy, $record);
            }
        };

        return new SduiPayloadSanitizer($enforcer);
    }

    private function makeInstalledAccountingApp(): InstalledApp
    {
        $now = new DateTimeImmutable('2026-09-01T00:00:00Z', new DateTimeZone('UTC'));

        return new InstalledApp(
            id: '0194f3a0-0901-7000-8000-000000000055',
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
                'permissions' => ['requires_app_seat' => true],
                'placements' => [
                    [
                        'placement_code' => 'aifina_counterparty_balance_widget',
                        'slot' => 'entity.card.sidebar',
                        'i18n_title_key' => 'apps.aifina.widget.counterparty_balance',
                        'icon' => 'scale',
                        'priority' => 20,
                        'target_filter' => ['entity_types' => ['sales.company']],
                        'access_gate' => [
                            'require_app_seat' => true,
                            'required_capabilities' => ['aifina.ledger.read'],
                            'min_tariff_feature' => 'accounting.aifina_federation.enabled',
                        ],
                        'render_mode' => 'declarative_sdui',
                        'sdui_source' => [
                            'endpoint_path' => '/federated/v1/sdui/counterparty-balance',
                        ],
                    ],
                ],
            ],
            installedBy: self::OWNER_ID,
            installedAt: $now,
            updatedAt: $now,
        );
    }

    private function singleAppRepo(InstalledApp $app, int &$callCounter): InstalledAppRepository
    {
        return new class($app, $callCounter) implements InstalledAppRepository
        {
            public function __construct(
                private InstalledApp $app,
                private int &$counter,
            ) {}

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
                ++$this->counter;

                return $this->app->accountId === $accountId ? [$this->app] : [];
            }

            public function save(InstalledApp $app): void
            {
                $this->app = $app;
            }

            public function appendLifecycleEvent(AppLifecycleEvent $event): void {}
        };
    }
}

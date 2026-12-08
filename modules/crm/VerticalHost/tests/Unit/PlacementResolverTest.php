<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use Closure;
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
use FlexCrm\Sdk\Access\PermissionCatalogContributor;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Entity\DiscussionProfile;
use FlexCrm\Sdk\Entity\DriveProfile;
use FlexCrm\Sdk\Entity\EntityTypeDescriptor;
use FlexCrm\Sdk\Entity\EntityTypeKey;
use FlexCrm\Sdk\Entity\RetentionProfile;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\Settings\ModuleSettingsContributor;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use FlexCrm\Sdk\Verticals\PurgeBlocker;
use FlexCrm\Sdk\Verticals\VerticalEntityTypeContributor;
use FlexCrm\Sdk\Verticals\VerticalLifecycleHook;
use FlexCrm\Sdk\Verticals\VerticalModule;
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
require_once $repoRoot.'/packages/sdk/src/Attributes/RequiresEntitlement.php';
require_once $repoRoot.'/packages/sdk/src/Attributes/RequiresPermission.php';
require_once $repoRoot.'/packages/sdk/src/Attributes/FromQuery.php';
require_once $repoRoot.'/packages/sdk/src/Operations/OperationContext.php';
require_once $repoRoot.'/packages/sdk/src/Access/PermissionCatalogContributor.php';
require_once $repoRoot.'/packages/sdk/src/Settings/ModuleSettingsContributor.php';
require_once $repoRoot.'/packages/sdk/src/Entity/EntityTypeKey.php';
require_once $repoRoot.'/packages/sdk/src/Entity/DiscussionProfile.php';
require_once $repoRoot.'/packages/sdk/src/Entity/DriveProfile.php';
require_once $repoRoot.'/packages/sdk/src/Entity/RetentionProfile.php';
require_once $repoRoot.'/packages/sdk/src/Entity/EntityTypeContributor.php';
require_once $repoRoot.'/packages/sdk/src/Entity/EntityTypeDescriptor.php';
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
            $registeredProviders = [];
            $registrar = new class($registeredProviders) implements \Packman\Modules\Contracts\Definition\ModuleRegistrar
            {
                /** @param list<class-string> $registered */
                public function __construct(private array &$registered) {}

                public function register(string ...$providers): void
                {
                    foreach ($providers as $provider) {
                        $this->registered[] = $provider;
                    }
                }

                public function registered(): array
                {
                    return $this->registered;
                }
            };

            $gateCalls = [];
            $gateAllow = true;
            $activationGate = new class($gateCalls, $gateAllow) implements \Packman\Modules\Contracts\Lifecycle\ModuleActivationGate
            {
                /** @param list<array{account: string, module: string, edition: string}> $calls */
                public function __construct(private array &$calls, private bool &$allow) {}

                public function check(
                    \Packman\Context\Contracts\ContextScopeInterface $ctx,
                    string $module,
                    string $edition,
                ): \Packman\Modules\Data\Lifecycle\ModuleActivationDecision {
                    $this->calls[] = ['account' => $ctx->id(), 'module' => $module, 'edition' => $edition];

                    return $this->allow
                        ? \Packman\Modules\Data\Lifecycle\ModuleActivationDecision::allow()
                        : \Packman\Modules\Data\Lifecycle\ModuleActivationDecision::deny('Upgrade required for module.', 'pro');
                }
            };

            $hookEvents = [];
            $enableHook = new class($hookEvents) implements \Packman\Modules\Contracts\Lifecycle\EnableHook
            {
                /** @param list<string> $events */
                public function __construct(private array &$events) {}

                public function __invoke(\Packman\Modules\Data\Lifecycle\ModuleRuntimeContext $ctx): void
                {
                    $this->events[] = 'enable:'.$ctx->module.':'.$ctx->tenant->id();
                }
            };
            $upgradeHook = new class($hookEvents) implements \Packman\Modules\Contracts\Lifecycle\UpgradeHook
            {
                /** @param list<string> $events */
                public function __construct(private array &$events) {}

                public function __invoke(\Packman\Modules\Data\Lifecycle\ModuleRuntimeContext $ctx): void
                {
                    $this->events[] = 'upgrade:'.$ctx->module.':'.$ctx->tenant->id();
                }
            };
            $disableHook = new class($hookEvents) implements \Packman\Modules\Contracts\Lifecycle\DisableHook
            {
                /** @param list<string> $events */
                public function __construct(private array &$events) {}

                public function __invoke(\Packman\Modules\Data\Lifecycle\ModuleRuntimeContext $ctx): void
                {
                    $this->events[] = 'disable:'.$ctx->module.':'.$ctx->tenant->id();
                }
            };
            $purgeHook = new class($hookEvents) implements \Packman\Modules\Contracts\Lifecycle\PurgeHook
            {
                /** @param list<string> $events */
                public function __construct(private array &$events) {}

                public function __invoke(\Packman\Modules\Data\Lifecycle\ModuleRuntimeContext $ctx): void
                {
                    $this->events[] = 'purge:'.$ctx->module.':'.$ctx->tenant->id();
                }
            };

            $wiredEntityHandles = [];
            $entityHook = new class($wiredEntityHandles) implements \Packman\Modules\Contracts\Entities\EntityRegistryHook
            {
                /** @param list<string> $handles */
                public function __construct(private array &$handles) {}

                public function wire(\Packman\Modules\Contracts\Entities\EntityRegistry $registry): void
                {
                    foreach ($registry->all() as $definition) {
                        if ($registry->has($definition->handle)) {
                            $this->handles[] = $registry->get($definition->handle)->handle;
                        }
                    }
                }
            };

            $panelPluginCalls = [];
            $panelPlugin = new class($panelPluginCalls) implements \Packman\Panels\Contracts\Registry\PanelPlugin
            {
                /** @param list<string> $calls */
                public function __construct(private array &$calls) {}

                public function id(): string
                {
                    return 'vertical-host-panel-plugin';
                }

                public function register(
                    \Packman\Panels\Builder\PanelBuilder $panel,
                    \Packman\Panels\Data\Panel\PanelPluginContext $context,
                ): void {
                    $this->calls[] = $context->panelId().':'.$context->pluginId();
                    $panel->slots([new \Packman\Panels\Data\Panel\PanelSlot('entity.card.sidebar', ['vertical.panel'])]);
                }
            };

            $admissionAllowEntry = true;
            $admissionCalls = [];
            $panelAdmissionGate = new class($admissionAllowEntry, $admissionCalls, self::COMPANY_ID) implements \Packman\Panels\Contracts\Admission\PanelAdmissionGate
            {
                /** @param list<string> $calls */
                public function __construct(private bool &$allowEntry, private array &$calls, private string $companyId) {}

                public function isMember(
                    \Packman\Panels\Builder\Panel $panel,
                    object $subject,
                    \Packman\Context\Contracts\ContextScopeInterface $tenant,
                    ?string $scopeType = null,
                    ?string $scopeId = null,
                ): bool {
                    $this->calls[] = 'isMember:'.$panel->id().':'.$tenant->id();

                    return true;
                }

                public function hasRole(
                    \Packman\Panels\Builder\Panel $panel,
                    object $subject,
                    \Packman\Context\Contracts\ContextScopeInterface $tenant,
                    ?string $scopeType = null,
                    ?string $scopeId = null,
                ): bool {
                    $this->calls[] = 'hasRole:'.$panel->id();

                    return true;
                }

                public function childScopesWithRole(
                    \Packman\Panels\Builder\Panel $panel,
                    object $subject,
                    \Packman\Context\Contracts\ContextScopeInterface $tenant,
                    string $scopeType,
                ): array {
                    $this->calls[] = 'childScopesWithRole:'.$scopeType;

                    return [$this->companyId];
                }

                public function allowsEntry(
                    \Packman\Panels\Builder\Panel $panel,
                    object $subject,
                    \Packman\Context\Contracts\ContextScopeInterface $tenant,
                    string|\UnitEnum $permission,
                    ?string $scopeType = null,
                    ?string $scopeId = null,
                ): bool {
                    $this->calls[] = 'allowsEntry:'.(is_string($permission) ? $permission : $permission->name);

                    return $this->allowEntry;
                }
            };

            $allowingTariffGate = new class implements TariffGatePort
            {
                public function withinRequest(Closure $work): mixed
                {
                    return $work($this);
                }

                public function hasFeature(string $accountId, string $featureKey, bool $write = false, int $minimumEpoch = 1): bool
                {
                    return true;
                }

                public function requireFeature(
                    string $accountId,
                    string $featureKey,
                    bool $write = false,
                    int $minimumEpoch = 1,
                ): EntitlementDecision {
                    return new EntitlementDecision(policyEpoch: $minimumEpoch, allowed: true);
                }

                public function limitFor(
                    string $accountId,
                    string $quotaKey,
                    bool $write = false,
                    int $minimumEpoch = 1,
                    bool $localEntityCap = false,
                ): ?string {
                    return null;
                }
            };

            $panelApp = $this->makeInstalledNativePanelApp();
            $panelCalls = 0;
            $panelRepo = $this->singleAppRepo($panelApp, $panelCalls);
            $panelResolver = new PlacementResolver($panelRepo, $this->makeSanitizer());
            $nativeRegistry = new CompiledVerticalRegistry([
                'construction' => [
                    'slug' => 'construction',
                    'app_code' => 'axiomasoft.construction',
                    'version' => '2.1.0',
                    'delivery_tier' => 'native_vertical',
                    'tariff_slot' => 'app:construction',
                    'database' => ['schema_name' => 'vert_construction'],
                    'php_entrypoints' => ['module_class' => \FlexCrm\Verticals\Construction\ConstructionModule::class],
                ],
            ]);

            $boundAdapter = new PackmanVerticalAdapter(
                verticalRegistry: $nativeRegistry,
                installedApps: $panelRepo,
                seedSynchronizer: $sync,
                wiringOrchestrator: $wiring,
                placementResolver: $panelResolver,
                tariffGate: $allowingTariffGate,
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

            // The native SDK entry point is not a Laravel service provider.
            $compiled = $boundAdapter->registerCompiledModules();
            self::assertArrayHasKey('construction', $compiled);
            self::assertFalse($compiled['construction']['packman_registered']);
            self::assertSame([], $registeredProviders);

            // 2. ModuleActivationGate: allow then deny
            self::assertTrue($boundAdapter->assertActivationAllowed(self::ACCOUNT_ID, 'construction', 1, null, 'enterprise'));
            self::assertSame([['account' => self::ACCOUNT_ID, 'module' => 'construction', 'edition' => 'enterprise']], $gateCalls);
            $gateAllow = false;
            try {
                $_denied = $boundAdapter->assertActivationAllowed(self::ACCOUNT_ID, 'construction');
                self::fail('Expected ModuleActivationGate denial to throw DomainProblem.');
            } catch (DomainProblem $problem) {
                self::assertSame(403, $problem->httpStatus());
                self::assertSame('Upgrade required for module.', $problem->getMessage());
                self::assertSame('pro', $problem->context['upgrade_hint'] ?? null);
            }

            // Build a concrete VerticalModule fixture for lifecycle + entity registry hooks
            $purgeBlockers = [new PurgeBlocker('statutory.tax_hold', '5-year statutory retention hold')];
            $verticalModule = $this->makeVerticalModuleFixture($purgeBlockers);

            // 3. EnableHook + RecordsRegistrar
            $claimedRecords = [];
            $recordsRegistrar = new class($claimedRecords) implements \Packman\Modules\Contracts\Lifecycle\RecordsRegistrar
            {
                /** @param list<string> $claimed */
                public function __construct(private array &$claimed) {}

                public function claim(string $module, string $recordType, string $reference, array $meta = []): void
                {
                    $this->claimed[] = $module.':'.$recordType.':'.$reference;
                }

                public function release(string $module, string $recordType, string $reference): void {}
            };
            $runtimeCtx = new \Packman\Modules\Data\Lifecycle\ModuleRuntimeContext(
                module: 'construction',
                tenant: new readonly class(self::ACCOUNT_ID) implements \Packman\Context\Contracts\ContextScopeInterface
                {
                    public function __construct(private string $id) {}

                    public function id(): string
                    {
                        return $this->id;
                    }
                },
                records: $recordsRegistrar,
            );
            $enableResult = $boundAdapter->onEnable($verticalModule, self::ACCOUNT_ID, $panelApp->id, '2.1.0', null, $runtimeCtx);
            self::assertSame(['settings_defaults:default_currency'], $enableResult['created_keys']);
            self::assertSame(['construction:seed_artifact:settings_defaults:default_currency'], $claimedRecords);
            self::assertContains('enable:construction:'.self::ACCOUNT_ID, $hookEvents);

            // 4. UpgradeHook
            $upgradeResult = $boundAdapter->onUpgrade($verticalModule, self::ACCOUNT_ID, $panelApp->id, '2.1.0', '2.2.0', [], null, $runtimeCtx);
            self::assertArrayHasKey('seed_checksum_sha256', $upgradeResult);
            self::assertContains('upgrade:construction:'.self::ACCOUNT_ID, $hookEvents);

            // 5. DisableHook
            $disabledState = $boundAdapter->onDisable(self::ACCOUNT_ID, 'construction', null, $runtimeCtx);
            self::assertSame(AppLifecycleState::SuspendedReadonly, $disabledState);
            self::assertContains('disable:construction:'.self::ACCOUNT_ID, $hookEvents);

            // 6. PurgeHook: blocked when statutory blockers exist, invoked when clear
            try {
                $_purgeBlocked = $boundAdapter->assertPurgePermitted($verticalModule, self::ACCOUNT_ID, $runtimeCtx);
                self::fail('Expected statutory retention blocker to prevent purge.');
            } catch (DomainProblem $problem) {
                self::assertSame('vertical_host.purge_blocked_by_retention', $problem->errorCode);
            }
            self::assertNotContains('purge:construction:'.self::ACCOUNT_ID, $hookEvents);
            $purgeBlockers = [];
            self::assertSame([], $boundAdapter->assertPurgePermitted($verticalModule, self::ACCOUNT_ID, $runtimeCtx));
            self::assertContains('purge:construction:'.self::ACCOUNT_ID, $hookEvents);

            // 7. EntityRegistryHook
            $wiredContours = $boundAdapter->registerEntityTypes($verticalModule);
            self::assertArrayHasKey('construction.site', $wiredContours);
            self::assertSame(['construction.site'], $wiredEntityHandles);

            // 8. PanelPlugin + PanelAdmissionGate (admitted vs denied)
            $panelRepo->save($panelApp);
            $panelCtx = new PlacementMatchContext(
                accountId: self::ACCOUNT_ID,
                actorUserId: self::USER_ID,
                activeCompanyId: self::COMPANY_ID,
                slot: 'entity.card.sidebar',
                entityRef: 'sales.company:0194f3a0-0901-7000-8000-000000000099',
                roleEpoch: 1,
                appSeatEpoch: 1,
                activeCapabilities: ['construction.site.view'],
                assignedAppSlots: ['app:construction'],
                entitledTariffSlots: ['app:construction'],
                entitledFeatures: [],
            );
            $panelBuilder = new \Packman\Panels\Builder\PanelBuilder(
                new \Packman\Panels\Internal\Catalogue\PanelRecipe('vertical-host'),
            );
            $admittedPanels = $boundAdapter->resolveAdmittedPanels(
                ctx: $panelCtx,
                scopeType: 'company',
                scopeId: self::COMPANY_ID,
                panelBuilder: $panelBuilder,
            );
            self::assertCount(1, $admittedPanels);
            self::assertSame('construction_site_panel', $admittedPanels[0]->placementCode);
            self::assertSame(['vertical-host:vertical-host-panel-plugin'], $panelPluginCalls);
            self::assertContains('isMember:vertical-host:'.self::ACCOUNT_ID, $admissionCalls);
            self::assertContains('hasRole:vertical-host', $admissionCalls);
            self::assertContains('childScopesWithRole:company', $admissionCalls);
            self::assertContains('allowsEntry:entity.card.sidebar', $admissionCalls);

            $admissionAllowEntry = false;
            self::assertSame([], $boundAdapter->resolveAdmittedPanels($panelCtx, scopeType: 'company'));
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

    /**
     * @return Closure(array<string, mixed>|string, ?ResolvedFieldPolicy): string
     */
    private function makeSanitizer(): Closure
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

        $sanitizer = new SduiPayloadSanitizer($enforcer);

        return $sanitizer->sanitize(...);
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

    private function makeInstalledNativePanelApp(): InstalledApp
    {
        $now = new DateTimeImmutable('2026-09-01T00:00:00Z', new DateTimeZone('UTC'));

        return new InstalledApp(
            id: '0194f3a0-0901-7000-8000-000000000077',
            accountId: self::ACCOUNT_ID,
            appCode: AppCode::fromString('axiomasoft.construction'),
            slug: 'construction',
            deliveryTier: 'native_vertical',
            trustTier: 'first_party_native',
            tariffSlot: 'app:construction',
            companionExternalSlot: null,
            lifecycleState: AppLifecycleState::Active,
            installedVersion: '2.1.0',
            seedChecksumSha256: str_repeat('c', 64),
            manifestSnapshot: [
                'permissions' => ['requires_app_seat' => true],
                'placements' => [
                    [
                        'placement_code' => 'construction_site_panel',
                        'slot' => 'entity.card.sidebar',
                        'i18n_title_key' => 'apps.construction.panel.site',
                        'icon' => 'hard-hat',
                        'priority' => 10,
                        'target_filter' => ['entity_types' => ['sales.company']],
                        'access_gate' => [
                            'require_app_seat' => true,
                            'required_capabilities' => ['construction.site.view'],
                        ],
                        'render_mode' => 'native_packman_panel',
                    ],
                ],
            ],
            installedBy: self::OWNER_ID,
            installedAt: $now,
            updatedAt: $now,
        );
    }

    /**
     * @param list<PurgeBlocker> $purgeBlockers
     */
    private function makeVerticalModuleFixture(array &$purgeBlockers): VerticalModule
    {
        return new class($purgeBlockers) implements VerticalModule
        {
            /** @param list<PurgeBlocker> $purgeBlockers */
            public function __construct(private array &$purgeBlockers) {}

            public function manifestPath(): string
            {
                return '/tmp/construction-app-manifest.v2.json';
            }

            public function slug(): string
            {
                return 'construction';
            }

            public function entityTypes(): VerticalEntityTypeContributor
            {
                return new class implements VerticalEntityTypeContributor
                {
                    public function verticalSlug(): string
                    {
                        return 'construction';
                    }

                    public function entityTypes(): array
                    {
                        return [
                            new EntityTypeDescriptor(
                                typeKey: EntityTypeKey::fromString('construction.site'),
                                ownerCell: 'crm',
                                qualifiedTable: 'vert_construction.cns_sites',
                                displayName: 'Construction Site',
                                discussionProfile: new DiscussionProfile(enabled: true),
                                driveProfile: new DriveProfile(enabled: true),
                                retentionProfile: new RetentionProfile(),
                                supportsBoards: true,
                                supportsSavedViews: true,
                            ),
                        ];
                    }
                };
            }

            public function permissions(): PermissionCatalogContributor
            {
                return new class implements PermissionCatalogContributor
                {
                    public function permissions(): array { return []; }

                    public function rolePresetGrants(): array { return []; }
                };
            }

            public function settings(): ModuleSettingsContributor
            {
                return new class implements ModuleSettingsContributor
                {
                    public function settings(): array { return []; }
                };
            }

            public function lifecycle(): VerticalLifecycleHook
            {
                return new class($this->purgeBlockers) implements VerticalLifecycleHook
                {
                    /** @param list<PurgeBlocker> $purgeBlockers */
                    public function __construct(private array &$purgeBlockers) {}

                    public function seedDefaults(string $accountId, string $installedVersion): array
                    {
                        return [
                            [
                                'artifact_kind' => 'settings_defaults',
                                'artifact_key' => 'default_currency',
                                'payload' => ['currency' => 'RUB'],
                            ],
                        ];
                    }

                    public function upgradeSeeded(string $accountId, string $fromVersion, string $toVersion): array
                    {
                        return [
                            [
                                'artifact_kind' => 'settings_defaults',
                                'artifact_key' => 'default_currency',
                                'payload' => ['currency' => 'RUB', 'scale' => 2],
                            ],
                        ];
                    }

                    public function inspectPurgeBlockers(string $accountId): array
                    {
                        return $this->purgeBlockers;
                    }
                };
            }
        };
    }
}

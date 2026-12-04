<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\VerticalHost\Application\Services\PlacementResolver;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\InstalledAppRepository;
use FlexCrm\Modules\VerticalHost\Domain\Entities\AppLifecycleEvent;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppCode;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\PlacementMatchContext;
use FlexCrm\Modules\VerticalHost\Presentation\SduiPayloadSanitizer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

$repoRoot = dirname(__DIR__, 5);
require_once $repoRoot.'/packages/kernel/src/Json/JsonObject.php';
require_once $repoRoot.'/packages/kernel/src/Json/DuplicateJsonKeyException.php';
require_once $repoRoot.'/packages/kernel/src/Json/StreamingJsonLexer.php';
require_once $repoRoot.'/packages/kernel/src/Json/JcsCanonicalizer.php';
require_once $repoRoot.'/packages/kernel/src/Problem/ProblemCategory.php';
require_once $repoRoot.'/packages/kernel/src/Problem/FieldViolation.php';
require_once $repoRoot.'/packages/kernel/src/Problem/DomainProblem.php';
require_once $repoRoot.'/modules/crm/Access/src/Contracts/FieldPolicyMode.php';
require_once $repoRoot.'/modules/crm/Access/src/Contracts/ResolvedFieldPolicy.php';
require_once $repoRoot.'/modules/crm/Access/src/Contracts/FieldPolicyEnforcer.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Domain/ValueObjects/AppCode.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Domain/ValueObjects/AppLifecycleState.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Domain/ValueObjects/PlacementMatchContext.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Domain/ValueObjects/ResolvedPlacement.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Domain/Entities/InstalledApp.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Domain/Entities/AppLifecycleEvent.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Domain/Contracts/InstalledAppRepository.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Application/Services/PlacementResolver.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Presentation/SduiPayloadSanitizer.php';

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

        /** @var array<string, string> $redisStore */
        $redisStore = [];
        $resolver = new PlacementResolver(
            installedApps: $repo,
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

        // SduiPayloadSanitizer strips forbidden secret fields via FieldPolicyEnforcer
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
        $dummyPolicy = ResolvedFieldPolicy::fromRules([]);
        $sanitized = $sanitizer->sanitize([
            'widget' => 'balance_card',
            'onClick' => 'evil()',
            'data' => [
                'receivable_minor' => 150000,
                'internal_margin_minor' => 45000,
            ],
        ], $dummyPolicy);

        self::assertStringNotContainsString('internal_margin_minor', $sanitized);
        self::assertStringNotContainsString('onClick', $sanitized);
        self::assertStringContainsString('receivable_minor', $sanitized);
    }

    #[Test]
    public function deniesAccountOwnerWithoutPersonalAppSeat(): void
    {
        $installed = $this->makeInstalledAccountingApp();
        $calls = 0;
        $repo = $this->singleAppRepo($installed, $calls);
        $resolver = new PlacementResolver($repo);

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

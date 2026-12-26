<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgConnectionResolver;
use FlexCrm\Modules\Organization\Presentation\Http\Controllers\ShellBootstrapController;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppCode;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\PlacementMatchContext;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaFederatedModule;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaNavigationExtensionAdapter;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AiFinaNavigationExtensionAdapterTest extends TestCase
{
    private const string ACCOUNT_ID = '01960000-0000-7000-8000-000000000042';
    private const string COMPANY_A = '01960000-0000-7000-8000-000000000201';
    private const string COMPANY_B = '01960000-0000-7000-8000-000000000202';
    private const string ACTOR_ID = '01960000-0000-7000-8000-000000000777';
    private const string ROLE_ID = '01960000-0000-7000-8000-000000000901';

    #[Test]
    public function projectsExactlyOneAuthorizedMainNavItemViaRealC25Resolver(): void
    {
        $adapter = new AiFinaNavigationExtensionAdapter(fn (AccessProof $proof): array => [
            'app' => $this->installedApp(),
            'context' => $this->matchContext($proof),
        ]);

        $data = $this->runBootstrap($adapter);
        $sidebar = $data['navigation']['sidebar'];
        $verticalItems = array_values(array_filter(
            $sidebar,
            static fn (array $item): bool => str_starts_with((string) ($item['route'] ?? ''), '/vertical/'),
        ));

        self::assertCount(1, $verticalItems);
        self::assertSame('aifina_main_nav', $verticalItems[0]['id']);
        self::assertSame('/vertical/aifina', $verticalItems[0]['route']);
        self::assertSame('Бухгалтерия', $verticalItems[0]['title']);
        self::assertArrayNotHasKey('top_menu', $verticalItems[0]);
        self::assertArrayNotHasKey('quick_create', $verticalItems[0]);

        $json = json_encode($data, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('new_receipt', $json);
        self::assertStringNotContainsString('aifina_settings_panel', $json);
        self::assertStringNotContainsString('aifina_company_reconciliation_tab', $json);
    }

    #[Test]
    public function returnsZeroItemsOnVersionMismatchMissingSeatMissingFeatureCompanyToggleOrRevocation(): void
    {
        $scenarios = [
            'incompatible_adapter_version' => fn (AccessProof $p): array => [
                'app' => $this->installedApp(),
                'context' => $this->matchContext($p),
                'adapter_version' => 'v2',
            ],
            'incompatible_ui_schema' => fn (AccessProof $p): array => [
                'app' => $this->installedApp(),
                'context' => $this->matchContext($p),
                'ui_schema_version' => 'aifina.ui/v9',
            ],
            'incompatible_transport' => fn (AccessProof $p): array => [
                'app' => $this->installedApp(),
                'context' => $this->matchContext($p),
                'transport_version' => 'v9',
            ],
            'missing_personal_seat_even_for_owner' => fn (AccessProof $p): array => [
                'app' => $this->installedApp(),
                'context' => $this->matchContext($p, assignedAppSlots: [], isOwner: true),
            ],
            'missing_tariff_feature_with_seat_kept' => fn (AccessProof $p): array => [
                'app' => $this->installedApp(),
                'context' => $this->matchContext($p, entitledFeatures: []),
            ],
            'missing_capability' => fn (AccessProof $p): array => [
                'app' => $this->installedApp(),
                'context' => $this->matchContext($p, activeCapabilities: []),
            ],
            'company_not_enabled' => fn (AccessProof $p): array => [
                'app' => $this->installedApp(),
                'context' => $this->matchContext($p),
                'enabled_company_ids' => [self::COMPANY_B],
            ],
            'placement_disabled_for_company' => fn (AccessProof $p): array => [
                'app' => $this->installedApp(),
                'context' => $this->matchContext($p),
                'disabled_placements_by_company' => [self::COMPANY_A => ['aifina_main_nav']],
            ],
            'app_offboarding' => fn (AccessProof $p): array => [
                'app' => $this->installedApp(AppLifecycleState::OffboardingExport),
                'context' => $this->matchContext($p),
            ],
            'app_purged' => fn (AccessProof $p): array => [
                'app' => $this->installedApp(AppLifecycleState::Purged),
                'context' => $this->matchContext($p),
            ],
            'cross_company_context_mismatch' => fn (AccessProof $p): array => [
                'app' => $this->installedApp(),
                'context' => $this->matchContext($p, companyId: self::COMPANY_B),
            ],
            'unknown_manifest_schema_version' => fn (AccessProof $p): array => [
                'app' => $this->installedApp(manifestOverride: ['manifest_schema_version' => '1.0']),
                'context' => $this->matchContext($p),
            ],
        ];

        foreach ($scenarios as $name => $provider) {
            $adapter = new AiFinaNavigationExtensionAdapter($provider);
            $data = $this->runBootstrap($adapter);
            $ids = array_column($data['navigation']['sidebar'], 'id');
            self::assertNotContains('aifina_main_nav', $ids, "Scenario {$name} must omit aifina_main_nav");
            self::assertContains('sales', $ids, "Scenario {$name} must keep sibling CRM sections");
        }
    }

    #[Test]
    public function hidesItemAndChangesCapabilitiesHashWhenSeatRevokedBetweenReads(): void
    {
        $assignedSlots = [AiFinaFederatedModule::TARIFF_SLOT];
        $adapter = new AiFinaNavigationExtensionAdapter(function (AccessProof $p) use (&$assignedSlots): array {
            return [
                'app' => $this->installedApp(),
                'context' => $this->matchContext($p, assignedAppSlots: $assignedSlots),
            ];
        });

        $first = $this->runBootstrap($adapter);
        $assignedSlots = [];
        $second = $this->runBootstrap($adapter);

        self::assertContains('aifina_main_nav', array_column($first['navigation']['sidebar'], 'id'));
        self::assertNotContains('aifina_main_nav', array_column($second['navigation']['sidebar'], 'id'));
        self::assertNotSame(
            $first['context']['ui_capabilities_hash'],
            $second['context']['ui_capabilities_hash'],
        );
    }

    /**
     * @param array<string, mixed> $manifestOverride
     */
    private function installedApp(
        AppLifecycleState $state = AppLifecycleState::Active,
        array $manifestOverride = [],
    ): InstalledApp {
        $manifestPath = dirname(__DIR__, 2).'/manifests/aifina/app-manifest.v2.json';
        /** @var array<string, mixed> $manifest */
        $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
        $manifest = array_replace($manifest, $manifestOverride);
        $now = new DateTimeImmutable('2026-12-26T12:00:00Z', new DateTimeZone('UTC'));

        return new InstalledApp(
            id: '01960000-0000-7000-8000-000000000301',
            accountId: self::ACCOUNT_ID,
            appCode: AppCode::fromString(AiFinaFederatedModule::APP_CODE),
            slug: AiFinaFederatedModule::APP_SLUG,
            deliveryTier: AiFinaFederatedModule::DELIVERY_TIER,
            trustTier: AiFinaFederatedModule::TRUST_TIER,
            tariffSlot: AiFinaFederatedModule::TARIFF_SLOT,
            companionExternalSlot: null,
            lifecycleState: $state,
            installedVersion: '2.0.0',
            seedChecksumSha256: str_repeat('a', 64),
            manifestSnapshot: $manifest,
            installedBy: self::ACTOR_ID,
            installedAt: $now,
            updatedAt: $now,
        );
    }

    /**
     * @param list<string>|null $activeCapabilities
     * @param list<string>|null $assignedAppSlots
     * @param list<string>|null $entitledFeatures
     */
    private function matchContext(
        AccessProof $proof,
        ?array $activeCapabilities = null,
        ?array $assignedAppSlots = null,
        ?array $entitledFeatures = null,
        bool $isOwner = false,
        ?string $companyId = null,
    ): PlacementMatchContext {
        return new PlacementMatchContext(
            accountId: $proof->accountId(),
            actorUserId: $proof->actorId(),
            activeCompanyId: $companyId ?? $proof->companyId(),
            slot: 'navigation.sidebar.item',
            activeCapabilities: $activeCapabilities ?? ['aifina.ledger.read'],
            assignedAppSlots: $assignedAppSlots ?? [AiFinaFederatedModule::TARIFF_SLOT],
            entitledTariffSlots: ['plan:base', AiFinaFederatedModule::TARIFF_SLOT],
            entitledFeatures: $entitledFeatures ?? [AiFinaFederatedModule::MIN_TARIFF_FEATURE],
            isAccountOwner: $isOwner,
        );
    }

    /** @return array<string, mixed> */
    private function runBootstrap(AiFinaNavigationExtensionAdapter $adapter): array
    {
        $controller = new ShellBootstrapController(
            $this->passthroughTransaction(),
            new PgConnectionResolver($this->stubConnection()),
            $adapter,
        );
        $request = Request::create('/api/v1/ui/bootstrap', 'GET', server: ['HTTP_HOST' => 'app.example']);
        $request->attributes->set(AccessProof::REQUEST_ATTRIBUTE, $this->makeProof());
        $request->attributes->set('flexcrm.tenant_route_meta', [
            'companies' => [(object) ['company_id' => self::COMPANY_A, 'name' => 'Co A', 'is_primary' => true]],
            'account_slug' => 'tenant-u',
        ]);

        /** @var array<string, mixed> $data */
        $data = $controller($request)->getData(true);

        return $data;
    }

    private function passthroughTransaction(): OrgTransaction
    {
        return new class implements OrgTransaction {
            public function run(callable $fn): mixed { return $fn(); }
            public function isActive(): bool { return true; }
            public function afterCommit(callable $fn): void {}
            public function scope(): ScopeContext { throw new \LogicException('Not used'); }
            public function acquireAdvisoryXactLock(string $lockKey): bool { return true; }
        };
    }

    private function stubConnection(): Connection
    {
        $userRow = (object) [
            'id' => self::ACTOR_ID,
            'email' => 'user@example.test',
            'full_name' => 'Test User',
            'locale' => 'ru-RU',
            'timezone' => 'Europe/Moscow',
        ];
        $usersQuery = self::createStub(Builder::class);
        $usersQuery->method('where')->willReturnSelf();
        $usersQuery->method('whereNull')->willReturnSelf();
        $usersQuery->method('first')->willReturn($userRow);

        $rolesQuery = self::createStub(Builder::class);
        $rolesQuery->method('join')->willReturnSelf();
        $rolesQuery->method('where')->willReturnSelf();
        $rolesQuery->method('whereNull')->willReturnSelf();
        $rolesQuery->method('whereRaw')->willReturnSelf();
        $rolesQuery->method('orderByDesc')->willReturnSelf();
        $rolesQuery->method('orderBy')->willReturnSelf();
        $rolesQuery->method('get')->willReturn(collect([
            (object) ['role_id' => self::ROLE_ID, 'code' => 'accountant', 'name' => 'Главбух'],
        ]));

        $conn = self::createStub(Connection::class);
        $conn->method('table')->willReturnCallback(
            static fn (string $table): Builder => str_contains($table, 'org_users') ? $usersQuery : $rolesQuery,
        );

        return $conn;
    }

    private function makeProof(): AccessProof
    {
        return new readonly class(self::ACCOUNT_ID, self::COMPANY_A, self::ACTOR_ID, self::ROLE_ID) implements AccessProof {
            public function __construct(
                private string $accountId,
                private string $companyId,
                private string $actorId,
                private string $roleId,
            ) {}

            public function allows(string $capability): bool { return $capability === 'aifina.ledger.read'; }
            public function accountId(): string { return $this->accountId; }
            public function companyId(): string { return $this->companyId; }
            public function actorId(): string { return $this->actorId; }
            public function roleId(): string { return $this->roleId; }
            public function principalType(): string { return 'user'; }
            public function principalId(): string { return $this->actorId; }
            public function accessEpoch(): int { return 1; }
            public function policyEpoch(): int { return 1; }
            public function orgEpoch(): int { return 1; }
            public function effectivePermissions(): array { return ['aifina.ledger.read']; }
            public function tokenAbilities(): array { return []; }
            public function sessionEpoch(): int { return 1; }
            public function roleRevision(): int { return 1; }
            public function sessionKey(): ?string { return null; }
            public function assignableRoleIds(): array { return []; }
        };
    }
}

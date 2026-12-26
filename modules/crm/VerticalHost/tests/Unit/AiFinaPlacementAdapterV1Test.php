<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppCode;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\PlacementMatchContext;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaFederatedModule;
use FlexCrm\Sdk\Placements\PlacementSlot;
use FlexCrm\Sdk\Placements\PlacementSurfaceMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AiFinaPlacementAdapterV1Test extends TestCase
{
    private const string ACCOUNT_ID = '01960000-0000-7000-8000-000000000042';
    private const string FOREIGN_ACCOUNT_ID = '01960000-0000-7000-8000-000000000099';
    private const string COMPANY_A = '01960000-0000-7000-8000-000000000201';
    private const string COMPANY_B = '01960000-0000-7000-8000-000000000202';
    private const string USER_ID = '01960000-0000-7000-8000-000000000777';

    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        $this->tempFiles = [];
    }

    #[Test]
    public function mapsAllSixCanonicalV2DescriptorsUnambiguously(): void
    {
        $module = new AiFinaFederatedModule();
        $descriptors = $module->placements();

        self::assertCount(6, $descriptors);

        $byId = [];
        foreach ($descriptors as $descriptor) {
            $byId[$descriptor->placementId] = $descriptor;
        }

        self::assertSame(PlacementSlot::LEFT_NAV_APPS, $byId['aifina_main_nav']->slot);
        self::assertSame(PlacementSurfaceMode::FEDERATED_SIBLING_SHELL, $byId['aifina_main_nav']->surfaceMode);
        self::assertSame('aifina.ledger.read', $byId['aifina_main_nav']->requiredPermission);
        self::assertSame([], $byId['aifina_main_nav']->targetEntityTypes);
        self::assertSame('apps.aifina.nav.accounting', $byId['aifina_main_nav']->title);

        self::assertSame(PlacementSlot::ENTITY_TIMELINE_WIDGET, $byId['aifina_counterparty_balance_widget']->slot);
        self::assertSame(PlacementSurfaceMode::NATIVE_VUE, $byId['aifina_counterparty_balance_widget']->surfaceMode);
        self::assertSame('aifina.ledger.read', $byId['aifina_counterparty_balance_widget']->requiredPermission);
        self::assertSame(['sales.company'], $byId['aifina_counterparty_balance_widget']->targetEntityTypes);
        self::assertSame('/federated/v1/sdui/counterparty-balance', $byId['aifina_counterparty_balance_widget']->entrypoint);

        self::assertSame(PlacementSlot::ENTITY_CARD_TAB, $byId['aifina_company_reconciliation_tab']->slot);
        self::assertSame('aifina.reconciliation.read', $byId['aifina_company_reconciliation_tab']->requiredPermission);
        self::assertSame(['sales.company'], $byId['aifina_company_reconciliation_tab']->targetEntityTypes);

        self::assertSame(PlacementSlot::ENTITY_CARD_TAB, $byId['aifina_deal_postings_tab']->slot);
        self::assertSame('aifina.ledger.read', $byId['aifina_deal_postings_tab']->requiredPermission);
        self::assertSame(['sales.deal'], $byId['aifina_deal_postings_tab']->targetEntityTypes);

        self::assertSame(PlacementSlot::ENTITY_CARD_TAB, $byId['aifina_ks2_accounting_tab']->slot);
        self::assertSame('aifina.ledger.read', $byId['aifina_ks2_accounting_tab']->requiredPermission);
        self::assertSame(['construction.ks2_act'], $byId['aifina_ks2_accounting_tab']->targetEntityTypes);

        self::assertSame(PlacementSlot::SETTINGS_SECTION, $byId['aifina_settings_panel']->slot);
        self::assertSame('aifina.settings.manage', $byId['aifina_settings_panel']->requiredPermission);
        self::assertSame([], $byId['aifina_settings_panel']->targetEntityTypes);
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $mutator
     */
    #[Test]
    #[DataProvider('invalidManifestProvider')]
    public function rejectsInvalidDescriptorsAndUnsupportedManifestVersion(
        callable $mutator,
        string $expectedErrorCode,
        int $expectedHttpStatus,
    ): void {
        $base = (new AiFinaFederatedModule())->readManifestJson();
        $mutated = $mutator($base);
        $path = $this->writeTempManifest($mutated);
        $module = new AiFinaFederatedModule($path);

        try {
            $_ = $module->placements();
            self::fail(sprintf('Expected DomainProblem(%s) for invalid manifest.', $expectedErrorCode));
        } catch (DomainProblem $e) {
            self::assertSame($expectedErrorCode, $e->errorCode);
            self::assertSame($expectedHttpStatus, $e->httpStatus());
        }
    }

    /**
     * @return iterable<string, array{callable(array<string, mixed>): array<string, mixed>, string, int}>
     */
    public static function invalidManifestProvider(): iterable
    {
        yield 'unknown slot' => [
            static function (array $m): array {
                $m['placements'][0]['slot'] = 'unknown.bogus.slot';

                return $m;
            },
            'vertical_host.aifina_placement_invalid',
            422,
        ];

        yield 'second capability rejected instead of picking first' => [
            static function (array $m): array {
                $m['placements'][0]['access_gate']['required_capabilities'] = [
                    'aifina.ledger.read',
                    'aifina.settings.manage',
                ];

                return $m;
            },
            'vertical_host.aifina_placement_invalid',
            422,
        ];

        yield 'empty capabilities rejected' => [
            static function (array $m): array {
                $m['placements'][0]['access_gate']['required_capabilities'] = [];

                return $m;
            },
            'vertical_host.aifina_placement_invalid',
            422,
        ];

        yield 'unknown render mode rejected' => [
            static function (array $m): array {
                $m['placements'][0]['render_mode'] = 'unknown_bogus_mode';

                return $m;
            },
            'vertical_host.aifina_placement_invalid',
            422,
        ];

        yield 'sandboxed_frame forbidden in v1 adapter' => [
            static function (array $m): array {
                $m['placements'][0]['render_mode'] = 'sandboxed_frame';

                return $m;
            },
            'vertical_host.aifina_placement_invalid',
            422,
        ];

        yield 'dot-notation placement code rejected' => [
            static function (array $m): array {
                $m['placements'][0]['placement_code'] = 'aifina.main.nav';

                return $m;
            },
            'vertical_host.aifina_placement_invalid',
            422,
        ];

        yield 'duplicate placement code rejected' => [
            static function (array $m): array {
                $m['placements'][1]['placement_code'] = $m['placements'][0]['placement_code'];

                return $m;
            },
            'vertical_host.aifina_placement_invalid',
            422,
        ];

        yield 'missing i18n_title_key rejected' => [
            static function (array $m): array {
                unset($m['placements'][0]['i18n_title_key']);

                return $m;
            },
            'vertical_host.aifina_placement_invalid',
            422,
        ];

        yield 'missing require_app_seat rejected' => [
            static function (array $m): array {
                unset($m['placements'][0]['access_gate']['require_app_seat']);

                return $m;
            },
            'vertical_host.aifina_placement_invalid',
            422,
        ];

        yield 'false require_app_seat rejected' => [
            static function (array $m): array {
                $m['placements'][0]['access_gate']['require_app_seat'] = false;

                return $m;
            },
            'vertical_host.aifina_placement_invalid',
            422,
        ];

        yield 'missing min_tariff_feature rejected' => [
            static function (array $m): array {
                unset($m['placements'][0]['access_gate']['min_tariff_feature']);

                return $m;
            },
            'vertical_host.aifina_placement_invalid',
            422,
        ];

        yield 'entity-scoped slot without target_filter rejected' => [
            static function (array $m): array {
                unset($m['placements'][3]['target_filter']);

                return $m;
            },
            'vertical_host.aifina_placement_invalid',
            422,
        ];

        yield 'global slot with target_filter rejected' => [
            static function (array $m): array {
                $m['placements'][0]['target_filter'] = ['entity_types' => ['sales.deal']];

                return $m;
            },
            'vertical_host.aifina_placement_invalid',
            422,
        ];

        yield 'sdui timeout above 1500ms rejected' => [
            static function (array $m): array {
                $m['placements'][1]['sdui_source']['timeout_ms'] = 1501;

                return $m;
            },
            'vertical_host.aifina_placement_invalid',
            422,
        ];

        yield 'unsupported manifest schema version rejected' => [
            static function (array $m): array {
                $m['manifest_schema_version'] = '3.0';

                return $m;
            },
            'vertical_host.aifina_adapter_version_unsupported',
            409,
        ];
    }

    #[Test]
    public function f1ProfileExposesAtMostTwoEntriesAndEnforcesFeatureSeatCompanyAndPerPlacementToggles(): void
    {
        $module = new AiFinaFederatedModule();
        $manifest = $module->readManifestJson();
        $app = $this->makeInstalledApp($manifest);

        $allCaps = [
            'aifina.ledger.read',
            'aifina.reconciliation.read',
            'aifina.reconciliation.manage',
            'aifina.payments.draft',
            'aifina.settings.manage',
        ];
        $allCodes = [
            'aifina_main_nav',
            'aifina_counterparty_balance_widget',
            'aifina_company_reconciliation_tab',
            'aifina_deal_postings_tab',
            'aifina_ks2_accounting_tab',
            'aifina_settings_panel',
        ];

        // Even with all 5 capabilities and all 6 codes requested, F1 exposes strictly 2 entries.
        $ctx = $this->makeContext(self::COMPANY_A, $allCaps, ['accounting.aifina_federation.enabled']);
        $f1Placements = $module->resolveInstalledPlacements(
            app: $app,
            ctx: $ctx,
            f1ReadOnlyProfile: true,
            enabledPlacementCodes: $allCodes,
        );
        self::assertSame(
            ['aifina_main_nav', 'aifina_deal_postings_tab'],
            array_map(static fn ($p): string => $p->placementId, $f1Placements),
        );

        // Removing feature while keeping app:accounting seat closes both entries (Z270).
        $noFeatureCtx = $this->makeContext(self::COMPANY_A, $allCaps, []);
        self::assertSame([], $module->resolveInstalledPlacements(
            app: $app,
            ctx: $noFeatureCtx,
            f1ReadOnlyProfile: true,
            enabledPlacementCodes: $allCodes,
        ));

        // Account owner without personal seat receives 0 entries (C14, zero owner bypass).
        $ownerNoSeatCtx = $this->makeContext(
            companyId: self::COMPANY_A,
            caps: $allCaps,
            features: ['accounting.aifina_federation.enabled'],
            assignedSlots: ['plan:base'],
            isAccountOwner: true,
        );
        self::assertSame([], $module->resolveInstalledPlacements(
            app: $app,
            ctx: $ownerNoSeatCtx,
            f1ReadOnlyProfile: true,
            enabledPlacementCodes: $allCodes,
        ));

        // Per-company allowlist blocks company B while keeping company A active.
        $companyBCtx = $this->makeContext(self::COMPANY_B, $allCaps, ['accounting.aifina_federation.enabled']);
        self::assertSame([], $module->resolveInstalledPlacements(
            app: $app,
            ctx: $companyBCtx,
            f1ReadOnlyProfile: true,
            enabledPlacementCodes: $allCodes,
            enabledCompanyIds: [self::COMPANY_A],
        ));
        self::assertCount(2, $module->resolveInstalledPlacements(
            app: $app,
            ctx: $ctx,
            f1ReadOnlyProfile: true,
            enabledPlacementCodes: $allCodes,
            enabledCompanyIds: [self::COMPANY_A],
        ));

        // Per-company, per-placement toggle disables only aifina_deal_postings_tab in company A.
        $partialA = $module->resolveInstalledPlacements(
            app: $app,
            ctx: $ctx,
            f1ReadOnlyProfile: true,
            enabledPlacementCodes: $allCodes,
            disabledPlacementsByCompany: [self::COMPANY_A => ['aifina_deal_postings_tab']],
        );
        self::assertSame(['aifina_main_nav'], array_map(static fn ($p): string => $p->placementId, $partialA));
        // Company B still sees both entries.
        $fullB = $module->resolveInstalledPlacements(
            app: $app,
            ctx: $companyBCtx,
            f1ReadOnlyProfile: true,
            enabledPlacementCodes: $allCodes,
            disabledPlacementsByCompany: [self::COMPANY_A => ['aifina_deal_postings_tab']],
        );
        self::assertSame(
            ['aifina_main_nav', 'aifina_deal_postings_tab'],
            array_map(static fn ($p): string => $p->placementId, $fullB),
        );

        // Foreign account fails closed.
        $foreignApp = $this->makeInstalledApp($manifest, self::FOREIGN_ACCOUNT_ID);
        self::assertSame([], $module->resolveInstalledPlacements(
            app: $foreignApp,
            ctx: $ctx,
            f1ReadOnlyProfile: true,
            enabledPlacementCodes: $allCodes,
        ));
    }

    #[Test]
    public function unknownVersionClosesEntryAndIncompatibleRowIsIsolatedFromValidNeighbor(): void
    {
        $module = new AiFinaFederatedModule();
        $manifest = $module->readManifestJson();
        $app = $this->makeInstalledApp($manifest);
        $ctx = $this->makeContext(self::COMPANY_A, ['aifina.ledger.read'], ['accounting.aifina_federation.enabled']);

        // Direct version check fails closed with standalone fallback metadata.
        try {
            $module->assertAdapterV1Versions(
                manifestSchemaVersion: '2.0',
                adapterVersion: 'v2',
            );
            self::fail('Expected adapterVersion=v2 to throw DomainProblem.');
        } catch (DomainProblem $e) {
            self::assertSame('vertical_host.aifina_adapter_version_unsupported', $e->errorCode);
            self::assertSame(409, $e->httpStatus());
            self::assertSame('standalone_entry_without_ticket', $e->context['fallback']);
        }

        // In resolveInstalledPlacements, version mismatch yields [] without breaking sibling CRM sections.
        self::assertSame([], $module->resolveInstalledPlacements(app: $app, ctx: $ctx, adapterVersion: 'v2'));
        self::assertSame([], $module->resolveInstalledPlacements(app: $app, ctx: $ctx, uiSchemaVersion: 'aifina.ui/v1'));
        self::assertSame([], $module->resolveInstalledPlacements(app: $app, ctx: $ctx, transportVersion: 'v2'));

        // Restoring the compatible tuple recovers the exact 2 entries.
        $recovered = $module->resolveInstalledPlacements(app: $app, ctx: $ctx);
        self::assertSame(
            ['aifina_main_nav', 'aifina_deal_postings_tab'],
            array_map(static fn ($p): string => $p->placementId, $recovered),
        );

        // Corrupt aifina_deal_postings_tab with a 2nd capability; valid neighbor aifina_main_nav stays available.
        $corrupted = $manifest;
        $corrupted['placements'][3]['access_gate']['required_capabilities'] = [
            'aifina.ledger.read',
            'aifina.settings.manage',
        ];
        $corruptedApp = $this->makeInstalledApp($corrupted);
        $isolated = $module->resolveInstalledPlacements(app: $corruptedApp, ctx: $ctx);
        self::assertSame(['aifina_main_nav'], array_map(static fn ($p): string => $p->placementId, $isolated));

        // Slot + entity scoping check on sales.deal returns only aifina_deal_postings_tab.
        $dealCtx = new PlacementMatchContext(
            accountId: self::ACCOUNT_ID,
            actorUserId: self::USER_ID,
            activeCompanyId: self::COMPANY_A,
            slot: 'entity.card.tab',
            entityRef: 'sales.deal:01960000-0000-7000-8000-000000000555',
            activeCapabilities: ['aifina.ledger.read'],
            assignedAppSlots: ['plan:base', 'app:accounting'],
            entitledTariffSlots: ['plan:base', 'app:accounting'],
            entitledFeatures: ['accounting.aifina_federation.enabled'],
        );
        self::assertSame(
            ['aifina_deal_postings_tab'],
            array_map(static fn ($p): string => $p->placementId, $module->resolveInstalledPlacements(app: $app, ctx: $dealCtx)),
        );
    }

    /**
     * @param array<string, mixed> $manifest
     */
    private function makeInstalledApp(array $manifest, string $accountId = self::ACCOUNT_ID): InstalledApp
    {
        $now = new DateTimeImmutable('2026-12-16T10:00:00Z', new DateTimeZone('UTC'));

        return new InstalledApp(
            id: '01960000-0000-7000-8000-00000000cc01',
            accountId: $accountId,
            appCode: AppCode::fromString('axiomasoft.aifina'),
            slug: 'aifina',
            deliveryTier: 'external_app',
            trustTier: 'first_party_sibling',
            tariffSlot: 'app:accounting',
            companionExternalSlot: null,
            lifecycleState: AppLifecycleState::Active,
            installedVersion: '2.4.0',
            seedChecksumSha256: str_repeat('a', 64),
            manifestSnapshot: $manifest,
            installedBy: '01960000-0000-7000-8000-000000000001',
            installedAt: $now,
            updatedAt: $now,
        );
    }

    /**
     * @param list<string> $caps
     * @param list<string> $features
     * @param list<string> $assignedSlots
     */
    private function makeContext(
        string $companyId,
        array $caps,
        array $features,
        array $assignedSlots = ['plan:base', 'app:accounting'],
        bool $isAccountOwner = false,
    ): PlacementMatchContext {
        return new PlacementMatchContext(
            accountId: self::ACCOUNT_ID,
            actorUserId: self::USER_ID,
            activeCompanyId: $companyId,
            slot: '*',
            entityRef: null,
            activeCapabilities: $caps,
            assignedAppSlots: $assignedSlots,
            entitledTariffSlots: ['plan:base', 'app:accounting'],
            entitledFeatures: $features,
            isAccountOwner: $isAccountOwner,
        );
    }

    /**
     * @param array<string, mixed> $manifest
     */
    private function writeTempManifest(array $manifest): string
    {
        $path = sys_get_temp_dir().'/aifina_c25b_'.bin2hex(random_bytes(8)).'.json';
        file_put_contents($path, json_encode($manifest, JSON_THROW_ON_ERROR));
        $this->tempFiles[] = $path;

        return $path;
    }
}

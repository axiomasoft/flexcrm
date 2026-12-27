<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppCode;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\PlacementMatchContext;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaFederatedModule;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * C70a contract regression suite (`Z310`):
 * - Validates `contracts/crm/aifina/installation-diagnostics.v1.schema.json` and examples
 *   using `Opis\JsonSchema\Validator` and RFC 8785 JCS (`zeroFloat=true`).
 * - Verifies all positive samples pass schema validation and all negative samples fail closed.
 * - Cross-checks the live `app-manifest.v2.json` and `AiFinaFederatedModule` to prove the
 *   workspace panel (`aifina_settings_panel`) ALWAYS requires a personal `app:accounting` seat
 *   (zero owner bypass) before and after seat assignment.
 *
 * Explicit neighbor stubs:
 * - Static JSON samples in `installation-diagnostics.v1.examples.json` represent the future
 *   pre-seat CRM admin endpoint contract (runtime adapter implementation is in `C70b`/`C70c`).
 */
final class InstallationDiagnosticsV1ContractTest extends TestCase
{
    private const string SCHEMA_REL = '/contracts/crm/aifina/installation-diagnostics.v1.schema.json';
    private const string EXAMPLES_REL = '/contracts/crm/aifina/installation-diagnostics.v1.examples.json';
    private const string ACCOUNT_ID = '01960000-0000-7000-8000-000000000042';
    private const string COMPANY_A = '01960000-0000-7000-8000-000000000201';
    private const string USER_ID = '01960000-0000-7000-8000-000000000777';

    #[Test]
    public function schemaAndPositiveSamplesPassJsonSchemaAndJcs(): void
    {
        $schemaRaw = $this->readRaw(self::SCHEMA_REL);
        $schemaArr = $this->decodeAssoc($schemaRaw);
        $examples = $this->decodeAssoc($this->readRaw(self::EXAMPLES_REL));

        self::assertSame('https://json-schema.org/draft/2020-12/schema', $schemaArr['$schema']);
        self::assertSame('urn:flexcrm:crm:aifina.installation_diagnostics.v1', $schemaArr['$id']);
        self::assertSame('installation.diagnostics.v1', $examples['contractVersion']);
        self::assertCount(3, $examples['compatibilityMatrix']);
        self::assertCount(7, $examples['fieldOwners']);
        self::assertSame('pending', $examples['ownerDecisionRecord']['status']);
        self::assertTrue($examples['manifestV2Comparison']['workspaceRequiresAppSeatInEveryVersion']);
        self::assertFalse($examples['manifestV2Comparison']['diagnosticsRequiresAppSeat']);

        foreach ($examples['compatibilityMatrix'] as $row) {
            self::assertTrue($row['workspaceRequiresAppSeat'], 'Every compatibility profile must require a workspace seat.');
        }

        $validator = new Validator();
        $schemaObj = json_decode($schemaRaw, false, 64, JSON_THROW_ON_ERROR);
        $canonicalizer = new JcsCanonicalizer();

        self::assertGreaterThanOrEqual(7, count($examples['positive']));
        foreach ($examples['positive'] as $sample) {
            $json = json_encode($sample['payload'], JSON_THROW_ON_ERROR);
            self::assertNotSame('', $canonicalizer->canonicalize($json, true), $sample['name']);

            $dataObj = json_decode($json, false, 64, JSON_THROW_ON_ERROR);
            $result = $validator->validate($dataObj, $schemaObj);
            self::assertTrue(
                $result->isValid(),
                sprintf('Positive sample "%s" failed schema validation.', $sample['name']),
            );
            self::assertFalse($sample['payload']['containsFinancialData'], $sample['name']);
            self::assertSame(0, $sample['payload']['effectsCount'], $sample['name']);
            self::assertTrue($sample['payload']['workspaceRequiresAppSeat'], $sample['name']);
        }
    }

    #[Test]
    public function negativeSamplesAreRejectedByJsonSchema(): void
    {
        $schemaObj = json_decode($this->readRaw(self::SCHEMA_REL), false, 64, JSON_THROW_ON_ERROR);
        $examples = $this->decodeAssoc($this->readRaw(self::EXAMPLES_REL));
        $validator = new Validator();

        self::assertGreaterThanOrEqual(8, count($examples['negative']));
        foreach ($examples['negative'] as $sample) {
            $json = json_encode($sample['payload'], JSON_THROW_ON_ERROR);
            $dataObj = json_decode($json, false, 64, JSON_THROW_ON_ERROR);
            $result = $validator->validate($dataObj, $schemaObj);

            self::assertFalse(
                $result->isValid(),
                sprintf('Negative sample "%s" must fail schema validation (%s).', $sample['name'], $sample['expectedReason']),
            );
        }
    }

    #[Test]
    public function z310LiveManifestV2AndVerticalHostAlwaysRequirePersonalSeatForWorkspacePanel(): void
    {
        $module = new AiFinaFederatedModule();
        $manifest = $module->readManifestJson();

        // 1. Live app-manifest.v2.json enforces personal app seat globally and on aifina_settings_panel.
        self::assertTrue($manifest['permissions']['requires_app_seat']);
        self::assertTrue($manifest['licensing']['owner_bypass_forbidden']);

        $settingsPanel = null;
        foreach ($manifest['placements'] as $placement) {
            if (($placement['placement_code'] ?? null) === 'aifina_settings_panel') {
                $settingsPanel = $placement;
                break;
            }
        }
        self::assertIsArray($settingsPanel);
        self::assertSame('settings.module.panel', $settingsPanel['slot']);
        self::assertTrue($settingsPanel['access_gate']['require_app_seat']);
        self::assertSame(['aifina.settings.manage'], $settingsPanel['access_gate']['required_capabilities']);

        // 2. Even account owner with aifina.settings.manage and crm.installations.diagnose WITHOUT personal seat
        // gets ZERO workspace placements and 403 on direct workspace connection status link.
        $app = $this->makeInstalledApp($manifest);
        $noSeatCtx = new PlacementMatchContext(
            accountId: self::ACCOUNT_ID,
            actorUserId: self::USER_ID,
            activeCompanyId: self::COMPANY_A,
            slot: 'settings.module.panel',
            entityRef: null,
            roleEpoch: 7,
            appSeatEpoch: 1,
            activeCapabilities: ['crm.installations.diagnose', 'aifina.settings.manage'],
            assignedAppSlots: [],
            entitledTariffSlots: ['app:accounting'],
            entitledFeatures: ['accounting.aifina_federation.enabled'],
            isAccountOwner: true,
        );

        $placements = $module->resolveInstalledPlacements(
            app: $app,
            ctx: $noSeatCtx,
            f1ReadOnlyProfile: false,
            enabledPlacementCodes: ['aifina_settings_panel'],
        );
        self::assertSame([], $placements);

        try {
            $_ = $module->resolveConnectionStatusRead(
                app: $app,
                ctx: $noSeatCtx,
                pairBindings: [$this->validBinding()],
                permissionsVersion: 'rv_7',
            );
            self::fail('Expected 403 when opening workspace panel without personal app:accounting seat.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('aifina.connection_status_access_denied', $problem->errorCode);
            self::assertSame('rv_7', $problem->context['permissions_version']);
            self::assertSame('/settings', $problem->context['return_parent']);
            self::assertSame(0, $problem->context['effects_created']);
        }

        // 3. After unambiguous single binding AND personal seat assignment, workspace admission succeeds with 0 effects.
        $withSeatCtx = new PlacementMatchContext(
            accountId: self::ACCOUNT_ID,
            actorUserId: self::USER_ID,
            activeCompanyId: self::COMPANY_A,
            slot: 'settings.module.panel',
            entityRef: null,
            roleEpoch: 8,
            appSeatEpoch: 2,
            activeCapabilities: ['crm.installations.diagnose', 'aifina.settings.manage'],
            assignedAppSlots: ['app:accounting'],
            entitledTariffSlots: ['app:accounting'],
            entitledFeatures: ['accounting.aifina_federation.enabled'],
            isAccountOwner: true,
        );

        /** @var array<string, mixed> $authorized */
        $authorized = $module->resolveConnectionStatusRead(
            app: $app,
            ctx: $withSeatCtx,
            pairBindings: [$this->validBinding()],
            permissionsVersion: 'rv_8',
        );
        self::assertTrue($authorized['authorized']);
        self::assertSame('aifina_settings_panel', $authorized['placement_code']);
        self::assertSame('rv_8', $authorized['permissions_version']);
        self::assertSame(0, $authorized['effects_created']);
        self::assertFalse($authorized['allows_rebind']);
        self::assertFalse($authorized['grants_transfer_rights']);
    }

    /**
     * @return array<string, mixed>
     */
    private function validBinding(): array
    {
        return [
            'company_id' => self::COMPANY_A,
            'installation_id' => 'inst_01J00000000000000000000001',
            'org_id' => 'org_01J00000000000000000000001',
            'environment' => 'cloud',
            'mapping_version' => 'm3',
            'mapping_confirmed' => true,
            'assignment_epoch' => 8,
            'owner_decision_confirmed' => true,
            'owner_contact' => 'owner-ops@example.invalid',
        ];
    }

    /**
     * @param array<string, mixed> $manifest
     */
    private function makeInstalledApp(array $manifest): InstalledApp
    {
        $now = new DateTimeImmutable('2026-12-16T10:00:00Z', new DateTimeZone('UTC'));

        return new InstalledApp(
            id: '01960000-0000-7000-8000-00000000c70a',
            accountId: self::ACCOUNT_ID,
            appCode: AppCode::fromString(AiFinaFederatedModule::APP_CODE),
            slug: AiFinaFederatedModule::APP_SLUG,
            deliveryTier: AiFinaFederatedModule::DELIVERY_TIER,
            trustTier: AiFinaFederatedModule::TRUST_TIER,
            tariffSlot: AiFinaFederatedModule::TARIFF_SLOT,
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

    private function readRaw(string $relPath): string
    {
        $path = dirname(__DIR__, 5).$relPath;
        if (! is_file($path)) {
            throw new RuntimeException(sprintf('Contract file not found: %s', $path));
        }
        $raw = file_get_contents($path);
        if (! is_string($raw)) {
            throw new RuntimeException(sprintf('Unable to read contract file: %s', $path));
        }

        return $raw;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeAssoc(string $raw): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);

        return $decoded;
    }
}

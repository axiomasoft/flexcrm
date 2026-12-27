<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppCode;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\PlacementMatchContext;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaFederatedModule;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\InstallationDiagnosticsAdapter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * C70b regression tests for `InstallationDiagnosticsAdapter` (`Z310`).
 *
 * Explicit neighbor stubs:
 * - Installation registry metadata, pair binding rows, seat pool snapshots, and owner decision
 *   records are passed as arrays simulating upstream CRM / Entitlements / Owner services.
 * - Workspace panel entry check calls the real `AiFinaFederatedModule::resolveConnectionStatusRead()`
 *   (`C69b`) against the live `app-manifest.v2.json`.
 */
final class InstallationDiagnosticsC70bTest extends TestCase
{
    private const string SCHEMA_REL = '/contracts/crm/aifina/installation-diagnostics.v1.schema.json';
    private const string ACCOUNT_ID = '01960000-0000-7000-8000-000000000042';
    private const string COMPANY_A = '01960000-0000-7000-8000-000000000201';
    private const string COMPANY_B = '01960000-0000-7000-8000-000000000202';
    private const string USER_ID = '01960000-0000-7000-8000-000000000777';
    private const string INSTALL_ID = 'inst_01J00000000000000000000001';
    private const string ORG_A = 'org_01J00000000000000000000001';
    private const string OWNER_CONTACT = 'owner-ops@example.invalid';

    private object $schemaObj;
    private Validator $validator;
    private JcsCanonicalizer $canonicalizer;
    private InstallationDiagnosticsAdapter $adapter;
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $root = dirname(__DIR__, 5);
        $raw = file_get_contents($root . self::SCHEMA_REL);
        if (! is_string($raw)) {
            throw new RuntimeException('Cannot read installation-diagnostics schema.');
        }
        $this->schemaObj = json_decode($raw, false, 64, JSON_THROW_ON_ERROR);
        $this->validator = new Validator();
        $this->canonicalizer = new JcsCanonicalizer();
        $this->adapter = new InstallationDiagnosticsAdapter();
        $this->now = new DateTimeImmutable('2026-12-27T11:30:00Z', new DateTimeZone('UTC'));
    }

    #[Test]
    public function z310AdminGetsPreSeatDiagnosticsWithoutFinancialsAndWorkspaceRequiresPersonalSeat(): void
    {
        $diag = $this->adapter->diagnoseOrProblem(
            activeCompanyId: self::COMPANY_A,
            actorRoles: ['crm.installation_admin'],
            actorCapabilities: ['crm.installations.diagnose'],
            policyEpoch: 7,
            permissionsVersion: 'rv_7',
            installationMetadata: $this->installationMeta(),
            pairBindings: [$this->singleBinding()],
            seatPoolMetadata: ['status' => 'no_seat_assigned', 'assignedSeatPresent' => false, 'poolConsistent' => true],
            ownerDecision: ['status' => 'confirmed', 'ownerContact' => self::OWNER_CONTACT, 'decidedAtUtc' => '2026-12-27T09:00:00Z'],
            nowUtc: $this->now,
            isAccountOwner: true,
        );

        $this->assertMatchesSchemaAndJcs($diag, 'z310_admin_pre_seat_ready');
        self::assertSame('installation_diagnostics', $diag['kind']);
        self::assertSame('ready_for_seat_assignment', $diag['overallStatus']);
        self::assertSame('assign_seat_and_retry_workspace', $diag['recoveryAction']);
        self::assertFalse($diag['requiresAppSeat']);
        self::assertTrue($diag['workspaceRequiresAppSeat']);
        self::assertFalse($diag['containsFinancialData']);
        self::assertFalse($diag['grantsWorkspaceAccess']);
        self::assertFalse($diag['grantsTransferRights']);
        self::assertFalse($diag['allowsRebind']);
        self::assertSame(0, $diag['effectsCount']);
        self::assertSame('rv_7', $diag['permissionsVersion']);
        self::assertSame('/admin/installations', $diag['returnParent']);
        self::assertArrayNotHasKey('orgId', $diag['installation']);

        // Direct link to workspace panel WITHOUT personal app:accounting seat fails closed even for account owner!
        $app = $this->makeInstalledApp();
        $noSeatCtx = $this->makeWorkspaceContext(assignedSlots: [], roleEpoch: 7);
        $blockedWorkspace = $this->adapter->checkWorkspacePanelEntry(
            app: $app,
            ctx: $noSeatCtx,
            pairBindings: [$this->singleBinding()],
            permissionsVersion: 'rv_7',
            ownerContact: self::OWNER_CONTACT,
        );

        $this->assertMatchesSchemaAndJcs($blockedWorkspace, 'z310_workspace_blocked_without_seat');
        self::assertSame('problem', $blockedWorkspace['kind']);
        self::assertSame(403, $blockedWorkspace['status']);
        self::assertSame('installation.diagnostics.workspace_seat_required', $blockedWorkspace['code']);
        self::assertTrue($blockedWorkspace['workspaceRequiresAppSeat']);
        self::assertFalse($blockedWorkspace['containsFinancialData']);
        self::assertSame(0, $blockedWorkspace['effectsCount']);
        self::assertSame('rv_7', $blockedWorkspace['permissionsVersion']);
        self::assertSame('/admin/installations', $blockedWorkspace['returnParent']);

        // After assigning personal app:accounting seat with unambiguous m3 binding, repeat diagnostics and workspace entry.
        $diagAfterSeat = $this->adapter->diagnoseOrProblem(
            activeCompanyId: self::COMPANY_A,
            actorRoles: ['crm.installation_admin'],
            actorCapabilities: ['crm.installations.diagnose'],
            policyEpoch: 8,
            permissionsVersion: 'rv_8',
            installationMetadata: $this->installationMeta(),
            pairBindings: [$this->singleBinding()],
            seatPoolMetadata: ['status' => 'ready', 'assignedSeatPresent' => true, 'poolConsistent' => true],
            ownerDecision: ['status' => 'confirmed', 'ownerContact' => self::OWNER_CONTACT, 'decidedAtUtc' => '2026-12-27T09:00:00Z'],
            nowUtc: $this->now,
        );
        $this->assertMatchesSchemaAndJcs($diagAfterSeat, 'z310_admin_after_seat');
        self::assertSame('ready_for_seat_assignment', $diagAfterSeat['overallStatus']);
        self::assertTrue($diagAfterSeat['seatPool']['assignedSeatPresent']);
        self::assertSame('none', $diagAfterSeat['recoveryAction']);

        $withSeatCtx = $this->makeWorkspaceContext(assignedSlots: ['app:accounting'], roleEpoch: 8);
        $allowedWorkspace = $this->adapter->checkWorkspacePanelEntry(
            app: $app,
            ctx: $withSeatCtx,
            pairBindings: [$this->singleBinding()],
            permissionsVersion: 'rv_8',
            ownerContact: self::OWNER_CONTACT,
        );
        self::assertTrue($allowedWorkspace['authorized']);
        self::assertSame('aifina_settings_panel', $allowedWorkspace['placement_code']);
        self::assertFalse($allowedWorkspace['allows_rebind']);
        self::assertFalse($allowedWorkspace['grants_transfer_rights']);
        self::assertSame(0, $allowedWorkspace['effects_created']);
    }

    #[Test]
    public function z310TwoBindingsAndMissingBindingReturnOwnerContactWithoutRebind(): void
    {
        $twoBindings = $this->adapter->diagnoseOrProblem(
            activeCompanyId: self::COMPANY_A,
            actorRoles: ['crm.installation_admin'],
            actorCapabilities: ['crm.installations.diagnose'],
            policyEpoch: 7,
            permissionsVersion: 'rv_7',
            installationMetadata: $this->installationMeta(),
            pairBindings: [
                $this->singleBinding(),
                $this->singleBinding(['org_id' => 'org_01J00000000000000000000002', 'assignment_epoch' => 9]),
            ],
            ownerDecision: ['status' => 'pending', 'ownerContact' => self::OWNER_CONTACT, 'decidedAtUtc' => null],
            nowUtc: $this->now,
        );

        $this->assertMatchesSchemaAndJcs($twoBindings, 'z310_two_bindings');
        self::assertSame('binding_ambiguous', $twoBindings['overallStatus']);
        self::assertSame('contact_owner', $twoBindings['recoveryAction']);
        self::assertSame(2, $twoBindings['installation']['bindingCount']);
        self::assertFalse($twoBindings['installation']['mappingConfirmed']);
        self::assertSame(self::OWNER_CONTACT, $twoBindings['ownerDecision']['ownerContact']);
        self::assertSame(0, $twoBindings['effectsCount']);

        // Workspace entry with 2 bindings fails closed with pair_ambiguous (409) even WITH seat.
        $blockedTwo = $this->adapter->checkWorkspacePanelEntry(
            app: $this->makeInstalledApp(),
            ctx: $this->makeWorkspaceContext(assignedSlots: ['app:accounting'], roleEpoch: 7),
            pairBindings: [
                $this->singleBinding(),
                $this->singleBinding(['org_id' => 'org_01J00000000000000000000002', 'assignment_epoch' => 9]),
            ],
            permissionsVersion: 'rv_7',
            ownerContact: self::OWNER_CONTACT,
        );
        $this->assertMatchesSchemaAndJcs($blockedTwo, 'z310_workspace_two_bindings');
        self::assertSame(409, $blockedTwo['status']);
        self::assertSame('installation.diagnostics.pair_ambiguous', $blockedTwo['code']);

        $zeroBindings = $this->adapter->diagnoseOrProblem(
            activeCompanyId: self::COMPANY_A,
            actorRoles: ['crm.installation_admin'],
            actorCapabilities: ['crm.installations.diagnose'],
            policyEpoch: 7,
            permissionsVersion: 'rv_7',
            installationMetadata: $this->installationMeta(),
            pairBindings: [],
            nowUtc: $this->now,
        );
        $this->assertMatchesSchemaAndJcs($zeroBindings, 'z310_zero_bindings');
        self::assertSame('binding_missing', $zeroBindings['overallStatus']);
        self::assertSame('contact_owner', $zeroBindings['recoveryAction']);
        self::assertSame(0, $zeroBindings['installation']['bindingCount']);
    }

    #[Test]
    public function z310DeniesRegularEmployeeRevokedAdminRightForeignCompanyRebindAndPaymentStatus(): void
    {
        // Regular employee without crm.installations.diagnose -> 403 returning /home.
        $employee = $this->adapter->diagnoseOrProblem(
            activeCompanyId: self::COMPANY_A,
            actorRoles: ['crm.employee'],
            actorCapabilities: ['sales.deal.read'],
            policyEpoch: 7,
            permissionsVersion: 'rv_7',
            installationMetadata: $this->installationMeta(),
            pairBindings: [$this->singleBinding()],
            nowUtc: $this->now,
        );
        $this->assertMatchesSchemaAndJcs($employee, 'z310_employee_403');
        self::assertSame(403, $employee['status']);
        self::assertSame('installation.diagnostics.access_denied', $employee['code']);
        self::assertSame('/home', $employee['returnParent']);
        self::assertSame(0, $employee['effectsCount']);

        // Admin role with revoked diagnose capability (even owner) -> 403.
        $revokedCap = $this->adapter->diagnoseOrProblem(
            activeCompanyId: self::COMPANY_A,
            actorRoles: ['crm.installation_admin'],
            actorCapabilities: ['aifina.settings.manage'],
            policyEpoch: 8,
            permissionsVersion: 'rv_8',
            installationMetadata: $this->installationMeta(),
            pairBindings: [$this->singleBinding()],
            nowUtc: $this->now,
            isAccountOwner: true,
        );
        $this->assertMatchesSchemaAndJcs($revokedCap, 'z310_revoked_cap_403');
        self::assertSame(403, $revokedCap['status']);
        self::assertSame('rv_8', $revokedCap['permissionsVersion']);

        // Foreign company requested -> 403.
        $foreignReq = $this->adapter->diagnoseOrProblem(
            activeCompanyId: self::COMPANY_A,
            actorRoles: ['crm.installation_admin'],
            actorCapabilities: ['crm.installations.diagnose'],
            policyEpoch: 7,
            permissionsVersion: 'rv_7',
            installationMetadata: $this->installationMeta(),
            pairBindings: [$this->singleBinding()],
            requestedCompanyId: self::COMPANY_B,
            nowUtc: $this->now,
        );
        $this->assertMatchesSchemaAndJcs($foreignReq, 'z310_foreign_company_403');
        self::assertSame(403, $foreignReq['status']);
        self::assertSame('installation.diagnostics.access_denied', $foreignReq['code']);

        // Foreign company binding row -> 403 (zero cross-company disclosure).
        $foreignBinding = $this->adapter->diagnoseOrProblem(
            activeCompanyId: self::COMPANY_A,
            actorRoles: ['crm.installation_admin'],
            actorCapabilities: ['crm.installations.diagnose'],
            policyEpoch: 7,
            permissionsVersion: 'rv_7',
            installationMetadata: $this->installationMeta(),
            pairBindings: [$this->singleBinding(['company_id' => self::COMPANY_B])],
            nowUtc: $this->now,
        );
        $this->assertMatchesSchemaAndJcs($foreignBinding, 'z310_foreign_binding_403');
        self::assertSame(403, $foreignBinding['status']);

        // Payment status / invoice query -> 403 payment_status_forbidden.
        $paymentQuery = $this->adapter->diagnoseOrProblem(
            activeCompanyId: self::COMPANY_A,
            actorRoles: ['crm.installation_admin'],
            actorCapabilities: ['crm.installations.diagnose'],
            policyEpoch: 7,
            permissionsVersion: 'rv_7',
            installationMetadata: $this->installationMeta(),
            pairBindings: [$this->singleBinding()],
            requestedOperation: 'payment_status',
            nowUtc: $this->now,
        );
        $this->assertMatchesSchemaAndJcs($paymentQuery, 'z310_payment_status_403');
        self::assertSame(403, $paymentQuery['status']);
        self::assertSame('installation.diagnostics.payment_status_forbidden', $paymentQuery['code']);

        // Rebind / change binding attempt -> 403.
        $rebindAttempt = $this->adapter->diagnoseOrProblem(
            activeCompanyId: self::COMPANY_A,
            actorRoles: ['crm.installation_admin'],
            actorCapabilities: ['crm.installations.diagnose'],
            policyEpoch: 7,
            permissionsVersion: 'rv_7',
            installationMetadata: $this->installationMeta(),
            pairBindings: [$this->singleBinding()],
            requestedOperation: 'rebind',
            nowUtc: $this->now,
        );
        $this->assertMatchesSchemaAndJcs($rebindAttempt, 'z310_rebind_403');
        self::assertSame(403, $rebindAttempt['status']);
        self::assertSame('installation.diagnostics.access_denied', $rebindAttempt['code']);
    }

    #[Test]
    public function z310RejectsLeakedFinancialDataAndLegacyProfileWithoutOperation(): void
    {
        // Upstream financial field leak -> 403 financial_data_forbidden.
        $leaky = $this->adapter->diagnoseOrProblem(
            activeCompanyId: self::COMPANY_A,
            actorRoles: ['crm.installation_admin'],
            actorCapabilities: ['crm.installations.diagnose'],
            policyEpoch: 7,
            permissionsVersion: 'rv_7',
            installationMetadata: [...$this->installationMeta(), 'balanceMinor' => '500000'],
            pairBindings: [$this->singleBinding()],
            nowUtc: $this->now,
        );
        $this->assertMatchesSchemaAndJcs($leaky, 'z310_leaky_financial_403');
        self::assertSame(403, $leaky['status']);
        self::assertSame('installation.diagnostics.financial_data_forbidden', $leaky['code']);
        self::assertFalse($leaky['containsFinancialData']);

        // Legacy v1 profile without diagnostics operation -> 404 operation_unsupported with owner contact.
        $legacy = $this->adapter->diagnoseOrProblem(
            activeCompanyId: self::COMPANY_A,
            actorRoles: ['crm.installation_admin'],
            actorCapabilities: ['crm.installations.diagnose'],
            policyEpoch: 7,
            permissionsVersion: 'rv_7',
            installationMetadata: $this->installationMeta(['manifestSchemaVersion' => '1.0']),
            pairBindings: [$this->singleBinding()],
            diagnosticsOperationPresent: false,
            ownerContact: self::OWNER_CONTACT,
            nowUtc: $this->now,
        );
        $this->assertMatchesSchemaAndJcs($legacy, 'z310_legacy_404');
        self::assertSame(404, $legacy['status']);
        self::assertSame('installation.diagnostics.operation_unsupported', $legacy['code']);
        self::assertSame(self::OWNER_CONTACT, $legacy['ownerContact']);

        // Missing owner decision timestamp cannot be treated as confirmed.
        $pendingOwner = $this->adapter->diagnoseOrProblem(
            activeCompanyId: self::COMPANY_A,
            actorRoles: ['crm.installation_admin'],
            actorCapabilities: ['crm.installations.diagnose'],
            policyEpoch: 7,
            permissionsVersion: 'rv_7',
            installationMetadata: $this->installationMeta(),
            pairBindings: [$this->singleBinding()],
            ownerDecision: ['status' => 'confirmed', 'ownerContact' => self::OWNER_CONTACT, 'decidedAtUtc' => null],
            nowUtc: $this->now,
        );
        $this->assertMatchesSchemaAndJcs($pendingOwner, 'z310_pending_owner');
        self::assertSame('owner_decision_pending', $pendingOwner['overallStatus']);
        self::assertSame('pending', $pendingOwner['ownerDecision']['status']);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function assertMatchesSchemaAndJcs(array $payload, string $label): void
    {
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        self::assertNotSame('', $this->canonicalizer->canonicalize($json, true), $label);
        $dataObj = json_decode($json, false, 64, JSON_THROW_ON_ERROR);
        $result = $this->validator->validate($dataObj, $this->schemaObj);
        self::assertTrue($result->isValid(), sprintf('Payload "%s" failed installation-diagnostics.v1 schema validation.', $label));
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function installationMeta(array $overrides = []): array
    {
        return [
            'installationId' => self::INSTALL_ID,
            'environment' => 'cloud',
            'lifecycleState' => 'active',
            'manifestSchemaVersion' => '2.0',
            'adapterVersion' => 'v1',
            ...$overrides,
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function singleBinding(array $overrides = []): array
    {
        return [
            'company_id' => self::COMPANY_A,
            'installation_id' => self::INSTALL_ID,
            'org_id' => self::ORG_A,
            'environment' => 'cloud',
            'mapping_version' => 'm3',
            'mapping_confirmed' => true,
            'assignment_epoch' => 8,
            'owner_decision_confirmed' => true,
            'owner_contact' => self::OWNER_CONTACT,
            ...$overrides,
        ];
    }

    private function makeInstalledApp(): InstalledApp
    {
        $manifest = (new AiFinaFederatedModule())->readManifestJson();

        return new InstalledApp(
            id: '01960000-0000-7000-8000-00000000c70b',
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
            installedAt: $this->now,
            updatedAt: $this->now,
        );
    }

    /**
     * @param list<string> $assignedSlots
     */
    private function makeWorkspaceContext(array $assignedSlots, int $roleEpoch): PlacementMatchContext
    {
        return new PlacementMatchContext(
            accountId: self::ACCOUNT_ID,
            actorUserId: self::USER_ID,
            activeCompanyId: self::COMPANY_A,
            slot: 'settings.module.panel',
            entityRef: null,
            roleEpoch: $roleEpoch,
            appSeatEpoch: 3,
            activeCapabilities: ['aifina.settings.manage', 'crm.installations.diagnose'],
            assignedAppSlots: $assignedSlots,
            entitledTariffSlots: ['app:accounting'],
            entitledFeatures: ['accounting.aifina_federation.enabled'],
            isAccountOwner: true,
        );
    }
}

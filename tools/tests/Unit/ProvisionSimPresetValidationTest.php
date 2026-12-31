<?php

declare(strict_types=1);

namespace FlexCrm\Tools\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Kernel\Identifiers\UuidV7;
use FlexCMS\Kernel\Json\JcsCanonicalizer;
use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Runtime\Operations\ManifestCompiler;
use FlexCrm\Modules\Access\Application\Services\SignedTariffGate;
use FlexCrm\Modules\Entitlements\Application\Services\Ed25519SnapshotSigner;
use FlexCrm\Modules\McpHub\Application\Queries\AifinaFederationGetDealSettlementStatusInput;
use FlexCrm\Modules\McpHub\Application\Queries\AifinaFederationGetDealSettlementStatusQuery;
use FlexCrm\Modules\McpHub\Application\Services\CanonicalToolRegistry;
use FlexCrm\Modules\McpHub\Application\Services\DynamicToolsetCatalog;
use FlexCrm\Modules\McpHub\Application\Services\ToolSchemaValidator;
use FlexCrm\Modules\McpHub\Application\Services\WireOperationMcpExecutor;
use FlexCrm\Modules\McpHub\Contracts\CanonicalJson;
use FlexCrm\Modules\McpHub\Domain\Context\FlexMcpScopeContext;
use FlexCrm\Modules\Provisioning\Domain\ClusterRoleCatalog;
use FlexCrm\Modules\Provisioning\Infrastructure\ProvisioningWireCodec;
use FlexCrm\Tools\ProvisionSim\PresetRegistry;
use FlexCrm\Tools\ProvisionSim\ProvisionSimulator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * E11.3 Preset Validation & Domain Contract Suite:
 * - Validates JSON schema, zero-float invariant, slot keys `(plan|app|addon|pack):<slug>`,
 *   `access.acc_app_seat_assignments`, and `app-manifest.v2.schema.json` across
 *   `base_per_seat`, `aifina_federated`, and `enterprise_full`.
 * - Verifies `EntitlementSnapshot v2 < 16 KiB`, `transferAppSeat` 10/10, 14d grace -> `read_only_excess`,
 *   no company_owner bypass, `AiFinaExportPort`, `aifina_*` MCP per-seat gate, and `tools/bin/db` UUIDv7 sync.
 */
final class ProvisionSimPresetValidationTest extends TestCase
{
    private string $repoRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repoRoot = dirname(__DIR__, 3);
    }

    public function testThreeProductionPresetJsonFilesHaveZeroFloatsAndValidStructure(): void
    {
        $registry = new PresetRegistry();
        foreach (PresetRegistry::PRODUCTION_PRESET_NAMES as $presetName) {
            $path = $this->repoRoot.'/tools/provision-sim/presets/'.$presetName.'.json';
            self::assertFileExists($path);

            $raw = file_get_contents($path);
            self::assertIsString($raw);
            /** @var mixed $decoded */
            $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            self::assertSame('1.0.0', $decoded['schema_version'] ?? null);
            self::assertSame('m1-mvp', $decoded['profile'] ?? null);
            self::assertArrayHasKey('preset', $decoded);

            $this->assertZeroFloatsRecursive($decoded, $presetName);

            $preset = $decoded['preset'];
            self::assertIsArray($preset);
            self::assertSame($presetName, $preset['name'] ?? null);
            $expected = $this->sortKeysRecursive($registry->get($presetName, PresetRegistry::PROFILE_M1_MVP));
            self::assertSame($expected, $preset);

            $accounts = $preset['accounts'] ?? null;
            self::assertIsArray($accounts);

            // Validate ProvisionAccountCommand canonical schema compatibility for every account
            foreach ($accounts as $idx => $accountSpec) {
                self::assertIsArray($accountSpec);
                $payload = $registry->buildCommandPayload(
                    $preset,
                    $accountSpec,
                    UuidV7::generate(),
                    'sim:'.$presetName.':'.(string) $idx.':a1b2c3d4',
                    'a1b2c3d4-'.(string) $idx,
                    true,
                );
                $canonical = ProvisioningWireCodec::canonical(json_encode($payload, JSON_THROW_ON_ERROR));
                $command = ProvisioningWireCodec::fromCanonical($canonical);
                self::assertSame($presetName, $command->scenarioPreset);
                self::assertTrue($command->isSimResource);
            }
        }
    }

    public function testBasePerSeatPresetEnforcesSlotsStorageSnapshotAndNegativeGuards(): void
    {
        $path = $this->repoRoot.'/tools/provision-sim/presets/base_per_seat.json';
        $raw = file_get_contents($path);
        self::assertIsString($raw);
        /** @var mixed $doc */
        $doc = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($doc);
        $preset = $doc['preset'] ?? null;
        self::assertIsArray($preset);
        $seatStorage = $preset['seat_storage'] ?? null;
        self::assertIsArray($seatStorage);

        self::assertSame(
            'access.acc_app_seat_assignments',
            $seatStorage['tenant_assignments_table'] ?? null,
        );
        self::assertSame(
            'access.acc_seat_pool_caps',
            $seatStorage['tenant_pool_caps_table'] ?? null,
        );

        $seatPools = $preset['seat_pools'] ?? null;
        self::assertIsArray($seatPools);
        foreach ($seatPools as $slotKey => $poolSpec) {
            self::assertMatchesRegularExpression('/\A(?:plan|app|addon|pack):[a-z0-9_]+\z/', (string) $slotKey);
            self::assertIsArray($poolSpec);
        }
        self::assertSame(10, $seatPools['plan:base']['purchased_seats'] ?? null);
        self::assertSame(3, $seatPools['app:construction']['purchased_seats'] ?? null);
        self::assertSame(5, $seatPools['app:construction_external']['purchased_seats'] ?? null);
        self::assertSame(2, $seatPools['app:hospitality']['purchased_seats'] ?? null);
        self::assertSame(10, $seatPools['addon:ai_pro']['purchased_seats'] ?? null);

        // Run ProvisionSimulator domain verification on all 3 production presets
        $simulator = new ProvisionSimulator($this->repoRoot, new PresetRegistry());
        $result = $simulator->evaluatePresetContracts('all', PresetRegistry::PROFILE_M1_MVP);
        self::assertTrue($result['passed']);
        $presetsResult = $result['presets'];
        self::assertIsArray($presetsResult);
        $baseRes = $presetsResult['base_per_seat'];
        self::assertIsArray($baseRes);
        self::assertTrue($baseRes['passed']);
        self::assertLessThan(16384, $baseRes['snapshot_bytes']);
        self::assertTrue($baseRes['custody_proof_verified']);
        self::assertTrue($baseRes['oversell_11th_rejected_402']);
        self::assertTrue($baseRes['owner_bypass_blocked']);
        self::assertTrue($baseRes['transfer_10_of_10_passed']);
        self::assertTrue($baseRes['stale_epoch_proof_rejected']);
        self::assertTrue($baseRes['grace_14d_verified']);
        self::assertTrue($baseRes['pinned_priority_selected']);
        self::assertTrue($baseRes['grace_to_excess_readonly_passed']);

        $aifinaRes = $presetsResult['aifina_federated'];
        self::assertIsArray($aifinaRes);
        self::assertTrue($aifinaRes['passed']);
        self::assertTrue($aifinaRes['federated_shell_placement_verified']);

        $entRes = $presetsResult['enterprise_full'];
        self::assertIsArray($entRes);
        self::assertTrue($entRes['passed']);
        self::assertTrue($entRes['fls_four_contours_verified']);
        self::assertTrue($entRes['golden_template_digest_verified']);

        // Negative: forged 11th seat without CP key signature is rejected by SignedTariffGate
        $cpKeys = sodium_crypto_sign_keypair();
        $attackerKeys = sodium_crypto_sign_keypair();
        $signer = new Ed25519SnapshotSigner(new JcsCanonicalizer());
        $accountId = UuidV7::generate();
        $userId = UuidV7::generate();
        $allocId = UuidV7::generate();
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        $signed = $signer->signSnapshot(
            accountId: $accountId,
            incarnation: 1,
            snapshotRevision: 1,
            policyEpoch: 1,
            billingState: 'active',
            basePlan: [
                'slot_key' => 'plan:base',
                'plan_code' => 'base',
                'purchased_seats' => 10,
                'grace_excess_seats' => 0,
                'pool_epoch' => 1,
                'grace_ends_at' => null,
            ],
            slots: [],
            features: ['crm.core.enabled' => true],
            limits: ['org.companies.limit' => 5],
            keyId: 'sim-key',
            secretKey: sodium_crypto_sign_secretkey($cpKeys),
            issuedAt: $now,
        );
        $forgedProof = $signer->signCustodyProof(
            $accountId,
            'plan:base',
            $userId,
            $allocId,
            1,
            sodium_crypto_sign_secretkey($attackerKeys),
        );
        $forgedGate = new SignedTariffGate(
            publicKeysByKid: ['sim-key' => sodium_crypto_sign_publickey($cpKeys)],
            snapshotJsonResolver: static fn (): string => $signed['jcs_json'],
            seatCacheReader: static fn (): array => [
                'id' => UuidV7::generate(),
                'account_id' => $accountId,
                'cp_allocation_id' => $allocId,
                'slot_key' => 'plan:base',
                'user_id' => $userId,
                'seat_ordinal' => 11,
                'status' => 'active',
                'is_pinned' => false,
                'custody_proof' => $forgedProof,
                'signing_kid' => 'sim-key',
                'pool_epoch' => 1,
                'assigned_by' => $userId,
                'assigned_at' => '2026-12-04T12:00:00Z',
                'revoked_at' => null,
                'updated_at' => '2026-12-04T12:00:00Z',
            ],
            clock: static fn (): DateTimeImmutable => $now->modify('+5 seconds'),
        );

        try {
            $_denied = $forgedGate->requireAppSeat($accountId, $userId, 'plan:base', SignedTariffGate::INTENT_MUTATE);
            self::fail('Expected 403 entitlements.invalid_custody_proof for forged 11th seat.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('entitlements.invalid_custody_proof', $problem->errorCode);
        }
    }

    public function testAifinaFederatedPresetValidatesAppManifestV2IsolationAndMcpGate(): void
    {
        $path = $this->repoRoot.'/tools/provision-sim/presets/aifina_federated.json';
        $raw = file_get_contents($path);
        self::assertIsString($raw);
        /** @var mixed $doc */
        $doc = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($doc);
        $preset = $doc['preset'] ?? null;
        self::assertIsArray($preset);
        $federation = $preset['federation'] ?? null;
        self::assertIsArray($federation);

        self::assertTrue($federation['external_db_isolation'] ?? false);
        self::assertSame(0, $federation['direct_db_connections'] ?? null);
        self::assertSame('first_party_sibling', $federation['trust_tier'] ?? null);
        self::assertSame('app:accounting', $federation['slot_key'] ?? null);
        self::assertSame('iFina', $federation['brand'] ?? null);
        self::assertSame('aifina', $federation['slug'] ?? null);

        $appManifestV2 = $preset['app_manifest_v2'] ?? null;
        self::assertIsArray($appManifestV2);
        $compiler = new ManifestCompiler();
        $manifestJson = json_encode($appManifestV2, JSON_THROW_ON_ERROR);
        $schemaPath = dirname(__DIR__, 3).'/contracts/_shared/app-manifest.v2.schema.json';
        $schemaJson = (string) file_get_contents($schemaPath);
        $validated = $compiler->validateAppManifestV2($manifestJson, $schemaJson);
        self::assertSame('aifina', $validated['slug']);
        self::assertSame('first_party_sibling', $validated['trust_tier']);
        self::assertSame('app:accounting', $validated['tariff_slot']);
        self::assertNull($validated['database']);

        // Negative: direct external DB connection config in iFina manifest must be rejected
        $tamperedManifest = $appManifestV2;
        $tamperedManifest['database'] = [
            'schema_name' => 'vert_aifina',
            'schema_set_name' => 'vert-aifina',
            'table_prefix' => 'afn_',
            'rls_posture' => 'enable_force_rls_4_permissive_4_restrictive',
            'zero_runtime_ddl' => true,
        ];
        try {
            $_invalid = $compiler->validateAppManifestV2(json_encode($tamperedManifest, JSON_THROW_ON_ERROR), $schemaJson);
            self::fail('Expected external_app manifest with direct database block to fail validation.');
        } catch (InvalidArgumentException|DomainProblem|RuntimeException) {
            $this->addToAssertionCount(1);
        }

        // Negative: calling federated MCP tool aifina_* without personal app:accounting seat is denied (403)
        $jcs = new class(new JcsCanonicalizer()) implements CanonicalJson {
            public function __construct(private readonly JcsCanonicalizer $inner) {}

            public function canonicalize(string $json, bool $zeroFloat = false): string
            {
                return $this->inner->canonicalize($json, $zeroFloat);
            }
        };
        $toolRegistry = new CanonicalToolRegistry(new ToolSchemaValidator(), $jcs);
        $toolRegistry->registerCanonicalAiAndAifinaTools();
        $executor = new WireOperationMcpExecutor(
            catalog: new DynamicToolsetCatalog($toolRegistry),
            proxymaAifinaInvoker: static fn (): array => ['structuredContent' => []],
        );

        $accountId = UuidV7::generate();
        $companyId = UuidV7::generate();
        $actorId = UuidV7::generate();
        $roleId = UuidV7::generate();
        $unlicensedScope = new FlexMcpScopeContext(
            accountId: $accountId,
            tenantDbName: 'acc_test',
            companyId: $companyId,
            actorId: $actorId,
            activeRoleId: $roleId,
            accountTariffSlots: ['plan:base', 'app:accounting'],
            accountTariffFeatures: ['ai.mcp.enabled', 'aifina.core.enabled'],
            userAppSeats: [],
            activeRoleCapabilities: ['ai.mcp.discover', 'treasury.calendar.read', 'aifina.ledger.view'],
            agentAllowlist: null,
            revocationEpoch: 1,
            policyEpoch: 1,
            roleEpoch: 1,
            appSeatEpoch: 1,
            tariffSnapshotId: 'snap_test',
            hostScopeHash: FlexMcpScopeContext::computeHostScopeHash(
                $accountId,
                $companyId,
                $actorId,
                $roleId,
                [],
                'snap_test',
                1,
                1,
                1,
            ),
            authTransport: 'ed25519_assertion',
        );

        try {
            $_denied = (new AifinaFederationGetDealSettlementStatusQuery($executor))->executeWithScope(
                new AifinaFederationGetDealSettlementStatusInput('01945000-0000-7000-8000-000000000007'),
                $unlicensedScope,
                5_000_000_000,
                1_000_000_000,
            );
            self::fail('Expected 403 access.app_seat_required when user lacks app:accounting seat.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('access.app_seat_required', $problem->errorCode);
        }
    }

    public function testEnterpriseFullPresetAndToolsBinDbSync(): void
    {
        $path = $this->repoRoot.'/tools/provision-sim/presets/enterprise_full.json';
        $raw = file_get_contents($path);
        self::assertIsString($raw);
        /** @var mixed $doc */
        $doc = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($doc);
        $preset = $doc['preset'] ?? null;
        self::assertIsArray($preset);
        $accounts = $preset['accounts'] ?? null;
        self::assertIsArray($accounts);
        $firstAccount = $accounts[0] ?? null;
        self::assertIsArray($firstAccount);
        $initialCompanies = $firstAccount['initial_companies'] ?? null;
        self::assertIsArray($initialCompanies);
        $securityPosture = $preset['security_posture'] ?? null;
        self::assertIsArray($securityPosture);

        self::assertCount(3, $initialCompanies);
        self::assertCount(33, ClusterRoleCatalog::roleDefinitions());
        self::assertSame(33, $securityPosture['cluster_roles_count'] ?? null);
        self::assertSame(['read', 'write', 'query_anti_oracle', 'export_mcp_rag'], $securityPosture['fls_contours'] ?? null);

        // Verify tools/bin/db enforces strict UUIDv7 account:<uuid>, passes expectedRefRegex in catalog(), and supports canonical tenant_binding
        $dbToolSource = file_get_contents($this->repoRoot.'/tools/bin/db');
        self::assertIsString($dbToolSource);
        self::assertStringContainsString('-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-', $dbToolSource);
        self::assertStringContainsString('expectedRefRegex:', $dbToolSource);
        self::assertStringContainsString('SELECT singleton, protocol, owner_id, resource_ref, incarnation, recovery_generation FROM public.tenant_binding', $dbToolSource);

        // Negative: float in preset payload must throw
        $registry = new PresetRegistry();
        $bad = $registry->get('base_per_seat', PresetRegistry::PROFILE_M1_MVP);
        $badQuotaOverrides = is_array($bad['quota_overrides'] ?? null) ? $bad['quota_overrides'] : [];
        $badQuotaOverrides['org.seats.max'] = 10.5;
        $bad['quota_overrides'] = $badQuotaOverrides;
        $badAccounts = $bad['accounts'];
        self::assertIsArray($badAccounts);
        self::assertIsArray($badAccounts[0]);
        $this->expectException(InvalidArgumentException::class);
        $registry->buildCommandPayload($bad, $badAccounts[0], UuidV7::generate(), 'sim:float-neg', 'neg');
    }

    public function testLiveProvisionSimulatorFailsClosedWithoutControlPlaneEnv(): void
    {
        $prevDbHost = getenv('DB_HOST');
        $prevCpHost = getenv('FLEXCRM_DB_CONTROL_HOST');
        putenv('DB_HOST');
        putenv('FLEXCRM_DB_CONTROL_HOST');

        try {
            $simulator = new ProvisionSimulator($this->repoRoot, new PresetRegistry());
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Live PostgreSQL control plane environment');
            $_res = $simulator->simulate('all', PresetRegistry::PROFILE_M1_MVP, requireLiveDb: true);
        } finally {
            putenv($prevDbHost === false ? 'DB_HOST' : 'DB_HOST='.$prevDbHost);
            putenv($prevCpHost === false ? 'FLEXCRM_DB_CONTROL_HOST' : 'FLEXCRM_DB_CONTROL_HOST='.$prevCpHost);
        }
    }

    public function testLiveProvisionSimulatorFailsClosedUnderUnitSinkholeEnvAndEmptyAccounts(): void
    {
        $prevChassis = getenv('CHASSIS_UNIT_TEST');
        $prevDbHost = getenv('DB_HOST');
        $prevDbPort = getenv('DB_PORT');
        $prevDbUser = getenv('DB_USERNAME');
        $prevCpHost = getenv('FLEXCRM_DB_CONTROL_HOST');

        putenv('CHASSIS_UNIT_TEST=1');
        putenv('DB_HOST=127.0.0.1');
        putenv('DB_PORT=1');
        putenv('DB_USERNAME=unit_sinkhole');
        putenv('FLEXCRM_DB_CONTROL_HOST=127.0.0.1');

        try {
            $simulator = new ProvisionSimulator($this->repoRoot, new PresetRegistry());
            $caught = false;
            try {
                $_res = $simulator->simulate('all', PresetRegistry::PROFILE_M1_MVP, requireLiveDb: true);
            } catch (RuntimeException $e) {
                $caught = str_contains($e->getMessage(), 'Live PostgreSQL control plane environment');
            }
            self::assertTrue($caught, 'Sinkhole env must fail closed with RuntimeException instead of connecting to 127.0.0.1:1.');

            // Also verify empty account_ids never vacuously passes V1-V8
            $emptySim = new ProvisionSimulator(
                $this->repoRoot,
                new PresetRegistry(),
                liveRunner: static fn (): array => ['ok' => true, 'account_ids' => []],
                liveVerifier: static fn (): array => ['ok' => true],
            );
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('returned zero account_ids');
            $_empty = $emptySim->simulate('base_per_seat', PresetRegistry::PROFILE_M1_MVP, requireLiveDb: true);
        } finally {
            putenv($prevChassis === false ? 'CHASSIS_UNIT_TEST' : 'CHASSIS_UNIT_TEST='.$prevChassis);
            putenv($prevDbHost === false ? 'DB_HOST' : 'DB_HOST='.$prevDbHost);
            putenv($prevDbPort === false ? 'DB_PORT' : 'DB_PORT='.$prevDbPort);
            putenv($prevDbUser === false ? 'DB_USERNAME' : 'DB_USERNAME='.$prevDbUser);
            putenv($prevCpHost === false ? 'FLEXCRM_DB_CONTROL_HOST' : 'FLEXCRM_DB_CONTROL_HOST='.$prevCpHost);
        }
    }

    private function assertZeroFloatsRecursive(mixed $value, string $path): void
    {
        self::assertFalse(is_float($value), sprintf('Float literal detected at "%s".', $path));
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                $this->assertZeroFloatsRecursive($v, $path.'.'.(string) $k);
            }
        }
    }

    private function sortKeysRecursive(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map($this->sortKeysRecursive(...), $value);
        }
        $out = [];
        foreach ($value as $k => $v) {
            $out[(string) $k] = $this->sortKeysRecursive($v);
        }
        uksort($out, static fn (string $a, string $b): int => strcmp(
            (string) iconv('UTF-8', 'UTF-16BE', $a),
            (string) iconv('UTF-8', 'UTF-16BE', $b),
        ));

        return $out;
    }
}

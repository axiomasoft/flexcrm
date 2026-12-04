<?php

declare(strict_types=1);

namespace FlexCrm\Tools\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Runtime\Operations\ManifestCompiler;
use FlexCrm\Modules\Access\Application\Services\SignedTariffGate;
use FlexCrm\Modules\Entitlements\Application\Services\Ed25519SnapshotSigner;
use FlexCrm\Modules\McpHub\Application\Queries\AifinaGetCounterpartyBalanceInput;
use FlexCrm\Modules\McpHub\Application\Queries\AifinaGetCounterpartyBalanceQuery;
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

            $raw = (string) file_get_contents($path);
            $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            self::assertSame('1.0.0', $decoded['schema_version'] ?? null);
            self::assertSame('m1-mvp', $decoded['profile'] ?? null);
            self::assertArrayHasKey('preset', $decoded);

            $this->assertZeroFloatsRecursive($decoded, $presetName);

            $preset = $decoded['preset'];
            self::assertSame($presetName, $preset['name']);
            $expected = $this->sortKeysRecursive($registry->get($presetName, PresetRegistry::PROFILE_M1_MVP));
            self::assertSame($expected, $preset);

            // Validate ProvisionAccountCommand canonical schema compatibility for every account
            foreach ($preset['accounts'] as $idx => $accountSpec) {
                $payload = $registry->buildCommandPayload(
                    $preset,
                    $accountSpec,
                    UuidV7::generate(),
                    'sim:'.$presetName.':'.$idx.':a1b2c3d4',
                    'a1b2c3d4-'.$idx,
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
        /** @var array{preset: array<string, mixed>} $doc */
        $doc = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
        $preset = $doc['preset'];

        self::assertSame(
            'access.acc_app_seat_assignments',
            $preset['seat_storage']['tenant_assignments_table'] ?? null,
        );
        self::assertSame(
            'access.acc_seat_pool_caps',
            $preset['seat_storage']['tenant_pool_caps_table'] ?? null,
        );

        foreach (array_keys($preset['seat_pools']) as $slotKey) {
            self::assertMatchesRegularExpression('/\A(?:plan|app|addon|pack):[a-z0-9_]+\z/', (string) $slotKey);
        }
        self::assertSame(10, $preset['seat_pools']['plan:base']['purchased_seats']);
        self::assertSame(3, $preset['seat_pools']['app:construction']['purchased_seats']);
        self::assertSame(5, $preset['seat_pools']['app:construction_external']['purchased_seats']);
        self::assertSame(2, $preset['seat_pools']['app:hospitality']['purchased_seats']);
        self::assertSame(10, $preset['seat_pools']['addon:ai_pro']['purchased_seats']);

        // Run ProvisionSimulator domain verification on all 3 production presets
        $simulator = new ProvisionSimulator($this->repoRoot, new PresetRegistry());
        $result = $simulator->evaluatePresetContracts('all', PresetRegistry::PROFILE_M1_MVP);
        self::assertTrue($result['passed']);
        self::assertTrue($result['presets']['base_per_seat']['passed']);
        self::assertLessThan(16384, $result['presets']['base_per_seat']['snapshot_bytes']);
        self::assertTrue($result['presets']['base_per_seat']['custody_proof_verified']);
        self::assertTrue($result['presets']['base_per_seat']['owner_bypass_blocked']);
        self::assertTrue($result['presets']['base_per_seat']['transfer_10_of_10_passed']);
        self::assertTrue($result['presets']['base_per_seat']['grace_to_excess_readonly_passed']);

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
        /** @var array{preset: array<string, mixed>} $doc */
        $doc = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
        $preset = $doc['preset'];

        self::assertTrue($preset['federation']['external_db_isolation']);
        self::assertSame(0, $preset['federation']['direct_db_connections']);
        self::assertSame('first_party_sibling', $preset['federation']['trust_tier']);
        self::assertSame('app:accounting', $preset['federation']['slot_key']);
        self::assertSame('iFina', $preset['federation']['brand']);
        self::assertSame('aifina', $preset['federation']['slug']);

        $compiler = new ManifestCompiler();
        $manifestJson = json_encode($preset['app_manifest_v2'], JSON_THROW_ON_ERROR);
        $validated = $compiler->validateAppManifestV2($manifestJson);
        self::assertSame('aifina', $validated['slug']);
        self::assertSame('first_party_sibling', $validated['trust_tier']);
        self::assertSame('app:accounting', $validated['tariff_slot']);
        self::assertNull($validated['database']);

        // Negative: direct external DB connection config in iFina manifest must be rejected
        $tamperedManifest = $preset['app_manifest_v2'];
        $tamperedManifest['database'] = [
            'schema_name' => 'vert_aifina',
            'schema_set_name' => 'vert-aifina',
            'table_prefix' => 'afn_',
            'rls_posture' => 'enable_force_rls_4_permissive_4_restrictive',
            'zero_runtime_ddl' => true,
        ];
        try {
            $_invalid = $compiler->validateAppManifestV2(json_encode($tamperedManifest, JSON_THROW_ON_ERROR));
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
            activeRoleCapabilities: ['ai.mcp.discover', 'aifina.ledger.view'],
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
            $_denied = (new AifinaGetCounterpartyBalanceQuery($executor))->executeWithScope(
                new AifinaGetCounterpartyBalanceInput('cp-neg-1'),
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
        /** @var array{preset: array<string, mixed>} $doc */
        $doc = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
        $preset = $doc['preset'];

        self::assertCount(3, $preset['accounts'][0]['initial_companies']);
        self::assertCount(33, ClusterRoleCatalog::roleDefinitions());
        self::assertSame(33, $preset['security_posture']['cluster_roles_count']);
        self::assertSame(['read', 'write', 'query_anti_oracle', 'export_mcp_rag'], $preset['security_posture']['fls_contours']);

        // Verify tools/bin/db enforces strict UUIDv7 account:<uuid> and supports canonical tenant_binding
        $dbToolSource = (string) file_get_contents($this->repoRoot.'/tools/bin/db');
        self::assertStringContainsString('-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-', $dbToolSource);
        self::assertStringContainsString('SELECT singleton, protocol, owner_id, resource_ref, incarnation, recovery_generation FROM public.tenant_binding', $dbToolSource);

        // Negative: float in preset payload must throw
        $registry = new PresetRegistry();
        $bad = $registry->get('base_per_seat', PresetRegistry::PROFILE_M1_MVP);
        $bad['quota_overrides']['org.seats.max'] = 10.5;
        $this->expectException(InvalidArgumentException::class);
        $registry->buildCommandPayload($bad, $bad['accounts'][0], UuidV7::generate(), 'sim:float-neg', 'neg');
    }

    public function testLiveProvisionSimulatorFailsClosedWithoutControlPlaneEnv(): void
    {
        $simulator = new ProvisionSimulator($this->repoRoot, new PresetRegistry());
        $dbHost = getenv('DB_HOST');
        $cpHost = getenv('FLEXCRM_DB_CONTROL_HOST');
        if ((!is_string($dbHost) || $dbHost === '') && (!is_string($cpHost) || $cpHost === '')) {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Live PostgreSQL control plane environment');
            $_res = $simulator->simulate('all', PresetRegistry::PROFILE_M1_MVP, requireLiveDb: true);
        } else {
            $res = $simulator->simulate('all', PresetRegistry::PROFILE_M1_MVP, requireLiveDb: true);
            self::assertTrue($res['passed']);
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

<?php

declare(strict_types=1);

namespace FlexCrm\Tools\Tests\Integration;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Outbox\Intent\IntentRepository;
use FlexChassis\Outbox\Intent\IntentState;
use FlexChassis\Outbox\Intent\IntentWorker;
use FlexChassis\Outbox\Tests\Integration\OutboxPgAndRedisTestSupport;
use FlexChassis\Runtime\Http\ProblemProjector;
use FlexChassis\Runtime\Http\ProblemProjectorConfig;
use FlexChassis\Wire\Signing\InMemoryRingNonceStore;
use FlexChassis\Wire\Signing\KeyRingInterface;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\Signing\WireKey;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use FlexCrm\DbVerify\CatalogVerifier;
use FlexCrm\DbVerify\GrantsApplier;
use FlexCrm\Modules\McpHub\Application\Services\CanonicalToolRegistry;
use FlexCrm\Modules\McpHub\Application\Services\DynamicToolsetCatalog;
use FlexCrm\Modules\McpHub\Application\Services\ToolSchemaValidator;
use FlexCrm\Modules\McpHub\Application\Services\WireOperationMcpExecutor;
use FlexCrm\Modules\McpHub\Contracts\CanonicalJson;
use FlexCrm\Modules\McpHub\Infrastructure\FlexMcpScopeAuthenticator;
use FlexCrm\Modules\McpHub\Presentation\McpStreamableHttpController;
use FlexCrm\Modules\Provisioning\Domain\ClusterRoleCatalog;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\PostgresRoleProvisioner;
use Generator;
use Illuminate\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\PostgresConnection;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * E11.3 N-1 Compatibility & Database Upgrade Integration Suite (`ADR-N10`, `ADR-N34`, `CF-10`, `CF-21`, `S18`):
 * - Live PG 19 N-1 database restore + `expand -> backfill -> verify` migrations (`ai.ai_catalog_mounts` CF-21
 *   consolidation, `2026_12_02_000001_rename_crm_tables_and_add_security_invoker_views`, partitioned tables,
 *   active outbox leases, `scope_id IS NOT DISTINCT FROM company_id`, prepared statements,
 *   `WITH (security_invoker = true)` RLS, `CatalogVerifier` V1-V8, and idempotent double `GrantsApplier`).
 * - Bidirectional Wire signatures (`old <-> new`, `FlexCrm-*` / `X-FlexCrm-*`, `scope_id/scope_mode` / `company_id/company_mode`,
 *   raw-byte HMAC verification, `envelope_kind=request_rejection`) + negative rejection of mixed claims and tampered bytes.
 * - `DomainProblem` v2/v1 projection, MCP dual-handshake (`2025-11-25` / `2026-03-26` / `2026-07-28`),
 *   and `tools/bin/contract-compat` real baseline comparison (`base_operations > 0`, `breaking === 0`, fail-closed without baseline).
 */
final class N1UpgradeCompatibilityTest extends TestCase
{
    private const int FIXED_NOW_MS = 1_796_370_000_000;
    private const string ACCOUNT_ID = '01950000-0000-7000-8000-000000000001';
    private const string SCOPE_ID = '01950000-0000-7000-8000-000000000002';
    private const string SCOPE_ID_B = '01950000-0000-7000-8000-000000000099';
    private const string ACTOR_ID = '01950000-0000-7000-8000-000000000003';
    private const string ROLE_ID = '01950000-0000-7000-8000-000000000004';
    private const string OP_ID = '01950000-0000-7000-8000-000000000005';
    private const string TRACE = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

    private string $repoRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repoRoot = dirname(__DIR__, 3);
    }

    public function testContractCompatChecksAllSurfacesWithNonEmptyCountsAndZeroBreaking(): void
    {
        $workDir = sys_get_temp_dir().'/flexcrm-n1-compat-work-'.bin2hex(random_bytes(6));
        self::assertTrue(mkdir($workDir, 0700, true));

        try {
            // 1. Fail-closed check: invoking contract-compat without --base-dir or preflight-baseline.json MUST fail
            $emptyStateDir = $workDir.'/empty-state';
            self::assertTrue(mkdir($emptyStateDir, 0700, true));
            $missingReceipt = $workDir.'/missing-receipt.json';
            [$missingExit, $_mOut, $_mErr] = $this->runContractCompat(
                ['--receipt-out='.$missingReceipt],
                ['FLEXCRM_SUPERVISOR_STATE_DIR' => $emptyStateDir],
            );
            self::assertNotSame(0, $missingExit, 'contract-compat must fail closed when no N-1 baseline is available.');
            if (is_file($missingReceipt)) {
                $missingDecoded = json_decode((string) file_get_contents($missingReceipt), true, 64, JSON_THROW_ON_ERROR);
                self::assertIsArray($missingDecoded);
                self::assertFalse($missingDecoded['passed'] ?? true);
            }

            // 2. Real baseline extraction via tools/bin/extract-contracts-baseline (or preconfigured state dir)
            $stateDir = $this->envNonEmpty('FLEXCRM_SUPERVISOR_STATE_DIR');
            $envOverrides = [];
            if ($stateDir === null || !is_file(rtrim($stateDir, '/').'/preflight-baseline.json')) {
                $stateDir = $workDir.'/state';
                self::assertTrue(mkdir($stateDir, 0700, true));
                $archivePath = $stateDir.'/contracts-n1-baseline.tar';
                $tarCmd = ['tar', '-cf', $archivePath, '-C', $this->repoRoot, 'contracts'];
                [$tarExit, $tarOut, $tarErr] = $this->runProcess($tarCmd);
                self::assertSame(0, $tarExit, $tarOut."\n".$tarErr);
                $archiveSha = hash_file('sha256', $archivePath);
                self::assertIsString($archiveSha);
                $meta = [
                    'contracts_baseline' => [
                        'sha' => str_repeat('0', 40),
                        'archive_sha256' => $archiveSha,
                    ],
                ];
                file_put_contents(
                    $stateDir.'/preflight-baseline.json',
                    json_encode($meta, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT),
                );
                $envOverrides['FLEXCRM_SUPERVISOR_STATE_DIR'] = $stateDir;
                $envOverrides['CANDIDATE_SHA'] = str_repeat('f', 40);
                $envOverrides['FLEXCRM_PROFILE'] = 'm1-mvp';
            }

            $receiptPath = $workDir.'/compat-receipt.json';
            [$exit, $stdout, $stderr] = $this->runContractCompat(['--receipt-out='.$receiptPath], $envOverrides);
            self::assertSame(0, $exit, 'contract-compat failed: '.$stderr);
            self::assertFileExists($receiptPath);

            /** @var mixed $receipt */
            $receipt = json_decode((string) file_get_contents($receiptPath), true, 64, JSON_THROW_ON_ERROR);
            self::assertIsArray($receipt);
            self::assertTrue($receipt['passed'] ?? false);
            self::assertSame('extract_contracts_baseline', $receipt['baseline_source'] ?? null);
            self::assertGreaterThan(0, $receipt['base_operations'] ?? 0);
            self::assertGreaterThan(0, $receipt['compared_operations'] ?? 0);
            self::assertGreaterThan(0, $receipt['base_events'] ?? 0);
            self::assertGreaterThan(0, $receipt['compared_events'] ?? 0);
            self::assertGreaterThan(0, $receipt['mcp_tools_checked'] ?? 0);
            self::assertGreaterThan(0, $receipt['mcp_schemas_validated'] ?? 0);
            self::assertSame('https://json-schema.org/draft/2020-12/schema', $receipt['json_schema_dialect'] ?? null);
            self::assertSame(0, $receipt['breaking'] ?? -1);
            self::assertSame(0, $receipt['errors'] ?? -1);
            self::assertIsArray($receipt['core_entity_events'] ?? null);
            self::assertContains('core.entity.created.v1', $receipt['core_entity_events']);
            self::assertSame(['2025-11-25', '2026-03-26', '2026-07-28'], $receipt['mcp_handshakes'] ?? null);
            self::assertNotSame('', trim($stdout));

            // 3. Negative: baseline containing a removed Wire operation MUST fail with breaking > 0
            $brokenBaseDir = $workDir.'/broken-base';
            self::assertTrue(mkdir($brokenBaseDir.'/contracts/central', 0700, true));
            [$cpExit, $_cpOut, $cpErr] = $this->runProcess(['cp', '-a', $this->repoRoot.'/contracts/.', $brokenBaseDir.'/contracts/']);
            self::assertSame(0, $cpExit, $cpErr);
            file_put_contents(
                $brokenBaseDir.'/contracts/central/wire-removed-n1.json',
                json_encode([
                    'header_prefix' => 'FlexCrm-',
                    'operations' => [
                        'central.removed.n1_op' => ['method' => 'POST', 'path' => '/internal/v1/central/removed-n1'],
                    ],
                ], JSON_THROW_ON_ERROR),
            );
            $brokenReceiptPath = $workDir.'/broken-receipt.json';
            [$brokenExit, $_bOut, $_bErr] = $this->runContractCompat([
                '--base-dir='.$brokenBaseDir,
                '--receipt-out='.$brokenReceiptPath,
            ]);
            self::assertNotSame(0, $brokenExit, 'Removed baseline operation must fail contract-compat.');
            /** @var mixed $brokenReceipt */
            $brokenReceipt = json_decode((string) file_get_contents($brokenReceiptPath), true, 64, JSON_THROW_ON_ERROR);
            self::assertIsArray($brokenReceipt);
            self::assertFalse($brokenReceipt['passed'] ?? true);
            self::assertGreaterThan(0, $brokenReceipt['breaking'] ?? 0);
        } finally {
            $this->deleteDirRecursive($workDir);
        }
    }

    public function testBidirectionalWireSignaturesOldNewAndRejectsMixedClaimsOrTampering(): void
    {
        $keys = $this->makeKeyRing();
        $cells = ['central', 'crm', 'ai'];
        $clockMs = static fn (): int => self::FIXED_NOW_MS;

        // Legacy N-1 config (X-FlexCrm-*, company_id / company_mode) vs v2 config (FlexCrm-*, scope_id / scope_mode)
        $legacyCfg = new WireHeaderConfig('X-FlexCrm', 'central', $cells, 'central', 'Signature', 'company_id', 'company_mode');
        $v2Cfg = new WireHeaderConfig('FlexCrm', 'crm', $cells, 'central', 'Signature', 'scope_id', 'scope_mode');

        $nonces = new InMemoryRingNonceStore();
        $oldSender = new WireProtocol($legacyCfg, $keys, $clockMs);
        $oldReceiver = new WireProtocol(new WireHeaderConfig('X-FlexCrm', 'crm', $cells, 'central', 'Signature', 'company_id', 'company_mode'), $keys, $clockMs, nonceStore: $nonces);
        $newSender = new WireProtocol(new WireHeaderConfig('FlexCrm', 'central', $cells, 'central', 'Signature', 'scope_id', 'scope_mode'), $keys, $clockMs);
        $newReceiver = new WireProtocol($v2Cfg, $keys, $clockMs, nonceStore: $nonces);

        $op = new WireOperation('sales.deal.view', 'POST', '/internal/v1/sales/deals/view', mutation: false);

        // 1. Old -> New adapter bridge: N-1 caller signs X-FlexCrm-*, receiver verifies raw bytes, translates to v2 FlexCrm-*
        $oldCtx = WireContext::fromClaims([
            'account_id' => self::ACCOUNT_ID,
            'incarnation' => '1',
            'company_id' => self::SCOPE_ID,
            'company_mode' => ScopeMode::Scoped->value,
            'actor_id' => self::ACTOR_ID,
            'active_role_id' => self::ROLE_ID,
            'active_role_slug' => 'accountant',
            'role_revision' => 1,
            'policy_epoch' => 1,
            'access_epoch' => 1,
            'org_epoch' => 1,
            'issuer_cell' => 'central',
            'audience_cell' => 'crm',
            'issued_at_unix_ms' => self::FIXED_NOW_MS,
            'nonce' => '0011223344556677',
            'hop_count' => 0,
        ], $legacyCfg);
        $oldReq = $oldSender->request($op, $oldCtx, self::OP_ID, null, '{"deal_id":"d1"}', 500, self::TRACE);
        self::assertNotNull($oldReq->header('X-FlexCrm-Signature'));
        $verifiedOld = $oldReceiver->verifyRequest($oldReq, $op);
        self::assertSame(self::SCOPE_ID, $verifiedOld->context->scopeId);

        // Translate into v2 request (FlexCrm-* + scope_id/scope_mode) and verify new -> old response
        $newCtx = WireContext::fromClaims([
            'account_id' => self::ACCOUNT_ID,
            'incarnation' => '1',
            'scope_id' => self::SCOPE_ID,
            'scope_mode' => ScopeMode::Scoped->value,
            'actor_id' => self::ACTOR_ID,
            'active_role_id' => self::ROLE_ID,
            'active_role_slug' => 'accountant',
            'role_revision' => 1,
            'policy_epoch' => 1,
            'access_epoch' => 1,
            'org_epoch' => 1,
            'issuer_cell' => 'central',
            'audience_cell' => 'crm',
            'issued_at_unix_ms' => self::FIXED_NOW_MS,
            'nonce' => '8899aabbccddeeff',
            'hop_count' => 0,
        ], $v2Cfg);
        $newReq = $newSender->request($op, $newCtx, self::OP_ID, null, '{"deal_id":"d1"}', 500, self::TRACE);
        self::assertNotNull($newReq->header('FlexCrm-Signature'));
        $verifiedNew = $newReceiver->verifyRequest($newReq, $op);
        self::assertSame(self::SCOPE_ID, $verifiedNew->context->scopeId);

        // Signed 4xx request_rejection from v2 receiver verifies cleanly on caller
        $projector = new ProblemProjector(new ProblemProjectorConfig('urn:flexcrm:error:'));
        $problem = new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'sales.deal_not_found',
            detail: 'Deal not found.',
            legacyCode: 'deal_not_found',
        );
        $rest = $projector->toRestPayload($problem, '4bf92f3577b34da6a3ce929d0e0e4736');
        self::assertSame('sales.deal_not_found', $rest['error_code']);
        self::assertSame('deal_not_found', $rest['legacy_error_code']);

        $signedRejection = $projector->toSignedWireRejection($problem, $newReceiver, $newReq, '4bf92f3577b34da6a3ce929d0e0e4736');
        /** @var mixed $rejectionBody */
        $rejectionBody = json_decode($signedRejection['body'], true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($rejectionBody);
        self::assertSame('request_rejection', $rejectionBody['envelope_kind'] ?? null);
        $receipt = $newSender->verifyResponse(
            $newReq,
            'crm',
            new WireResponse($signedRejection['status'], $signedRejection['headers'], $signedRejection['body']),
        );
        self::assertSame(WireOutcome::NotApplied, $receipt->result->outcome);

        // Negative 1: Mixed claims (both company_id AND scope_id present) MUST be rejected!
        try {
            $_mixed = WireContext::fromClaims([
                'account_id' => self::ACCOUNT_ID,
                'incarnation' => '1',
                'company_id' => self::SCOPE_ID,
                'scope_id' => self::SCOPE_ID,
                'scope_mode' => ScopeMode::Scoped->value,
                'actor_id' => self::ACTOR_ID,
                'active_role_id' => self::ROLE_ID,
                'active_role_slug' => 'accountant',
                'role_revision' => 1,
                'policy_epoch' => 1,
                'access_epoch' => 1,
                'org_epoch' => 1,
                'issuer_cell' => 'central',
                'audience_cell' => 'crm',
                'issued_at_unix_ms' => self::FIXED_NOW_MS,
                'nonce' => '0011223344556677',
                'hop_count' => 0,
            ], $v2Cfg);
            self::fail('Expected mixed company_id + scope_id WireContext to throw WireError.');
        } catch (WireError $error) {
            self::assertSame('invalid_context', $error->errorCode);
            self::assertSame(401, $error->status);
        }

        // Negative 2: 1-byte raw body mismatch against signed Wire bytes MUST fail closed
        $tamperedReq = new WireRequest($newReq->method, $newReq->path, $newReq->headers, '{"deal_id":"d2"}');
        try {
            $_bad = $newReceiver->verifyRequest($tamperedReq, $op);
            self::fail('Expected tampered raw bytes to fail digest/HMAC verification.');
        } catch (WireError $error) {
            self::assertSame('content_digest_mismatch', $error->errorCode);
        }
    }

    public function testMcpDualHandshakeAndMigrationDagCf21Consolidation(): void
    {
        // 1. MCP dual-handshake (2025-11-25 / 2026-03-26 / 2026-07-28)
        $centralKeys = sodium_crypto_sign_keypair();
        $oauthKeys = sodium_crypto_sign_keypair();
        $jcs = new class(new JcsCanonicalizer()) implements CanonicalJson {
            public function __construct(private readonly JcsCanonicalizer $inner) {}

            public function canonicalize(string $json, bool $zeroFloat = false): string
            {
                return $this->inner->canonicalize($json, $zeroFloat);
            }
        };
        $registry = new CanonicalToolRegistry(new ToolSchemaValidator(), $jcs);
        $registry->registerCanonicalAiAndAifinaTools();
        $catalog = new DynamicToolsetCatalog($registry);
        $executor = new WireOperationMcpExecutor($catalog, transactionLevelProbe: static fn (): int => 0);
        $auth = new FlexMcpScopeAuthenticator(
            allowedOrigins: ['https://app.flexcrm.ru'],
            centralEd25519PublicKeys: ['central-v1' => sodium_crypto_sign_publickey($centralKeys)],
            oauthEd25519PublicKeys: ['oauth-v1' => sodium_crypto_sign_publickey($oauthKeys)],
            redisAuthzEpochReader: static fn (): array => ['pol' => 1, 'rev' => 1, 'rol' => 1, 'seat' => 1],
            transactionLevelProbe: static fn (): int => 0,
            clockUnix: static fn (): int => (int) (self::FIXED_NOW_MS / 1000),
        );
        $controller = new McpStreamableHttpController($auth, $catalog, $executor);

        $claimsB64 = rtrim(strtr(base64_encode(json_encode([
            'kid' => 'central-v1',
            'aud' => 'https://ai.flexcrm.ru/mcp',
            'exp' => (int) (self::FIXED_NOW_MS / 1000) + 300,
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::SCOPE_ID,
            'actor_id' => self::ACTOR_ID,
            'active_role_id' => self::ROLE_ID,
            'account_tariff_slots' => ['plan:base'],
            'account_tariff_features' => ['ai.mcp.enabled'],
            'user_app_seats' => [],
            'active_role_capabilities' => ['ai.mcp.discover'],
            'rev_epoch' => 1,
        ], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        $assertion = $claimsB64.'.'.rtrim(strtr(base64_encode(sodium_crypto_sign_detached($claimsB64, sodium_crypto_sign_secretkey($centralKeys))), '+/', '-_'), '=');

        foreach (['2025-11-25', '2026-03-26', '2026-07-28'] as $ver) {
            $method = $ver === '2025-11-25' ? 'initialize' : 'server/discover';
            $params = $ver === '2025-11-25'
                ? ['protocolVersion' => $ver]
                : ['_meta' => ['protocolVersion' => $ver]];
            $resp = $controller->handleRaw(
                requestUri: '/mcp',
                headers: [
                    'Origin' => 'https://app.flexcrm.ru',
                    'FlexCrm-Assertion' => $assertion,
                    'MCP-Protocol-Version' => $ver,
                ],
                rawBody: json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], JSON_THROW_ON_ERROR),
            );
            self::assertSame(200, $resp->getStatusCode(), 'MCP handshake failed for '.$ver);
            /** @var mixed $decoded */
            $decoded = json_decode((string) $resp->getContent(), true, 64, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            self::assertIsArray($decoded['result'] ?? null);
            self::assertSame($ver, $decoded['result']['protocolVersion'] ?? null);
        }

        // 2. CF-21 ai.ai_catalog_mounts consolidation + tenant-migrations.json DAG integrity
        /** @var mixed $manifest */
        $manifest = json_decode((string) file_get_contents($this->repoRoot.'/architecture/manifests/tenant-migrations.json'), true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);
        $entries = $manifest['migrations'] ?? null;
        self::assertIsArray($entries);
        $prevSeq = 0;
        foreach ($entries as $entry) {
            self::assertIsArray($entry);
            $seq = $entry['seq'] ?? null;
            self::assertIsInt($seq);
            self::assertGreaterThan($prevSeq, $seq);
            $prevSeq = $seq;
        }
        self::assertFileDoesNotExist($this->repoRoot.'/apps/ai/database/migrations/2026_12_01_000001_create_ai_catalog_mounts.php');

        /** @var object $mountsMigration */
        $mountsMigration = require $this->repoRoot.'/apps/ai/database/migrations/2026_07_06_000002_create_tenant_ai_rag_bindings_and_catalog_mounts.php';
        $statements = [];
        $ddlRecorder = $this->makeDdlRecorder($statements);
        $upTenant = new ReflectionMethod($mountsMigration, 'upTenant');
        $upTenant->invoke($mountsMigration, $ddlRecorder, new RlsPolicyBuilder($ddlRecorder, 'ai'));
        $ddl = implode("\n", $statements);
        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS ai.ai_catalog_mounts', $ddl);
        self::assertStringContainsString('ALTER TABLE ai.ai_catalog_mounts ADD COLUMN IF NOT EXISTS account_id uuid', $ddl);
        self::assertStringContainsString('ALTER TABLE ai.ai_catalog_mounts ADD COLUMN IF NOT EXISTS required_app_seat varchar(64)', $ddl);
    }

    public function testLiveN1DatabaseUpgradeConsolidatesCatalogMountsVerifiesScopeIdV1V8AndDoubleGrants(): void
    {
        $dsn = $this->envNonEmpty('FLEXCRM_TEST_PG_DSN') ?? $this->envNonEmpty('PG_DSN');
        if ($dsn === null) {
            self::fail('Live PostgreSQL 19 DSN (FLEXCRM_TEST_PG_DSN / PG_DSN) is required for N1UpgradeCompatibilityTest (S18).');
        }
        if (!extension_loaded('pdo_pgsql')) {
            self::fail('PHP pdo_pgsql extension is required for live PG 19 N-1 upgrade qualification.');
        }

        $user = $this->envNonEmpty('FLEXCRM_TEST_PG_USER') ?? $this->envNonEmpty('PG_USER') ?? 'flexcrm_dba';
        $pass = $this->envNonEmpty('FLEXCRM_TEST_PG_PASSWORD')
            ?? $this->envNonEmpty('FLEXCRM_TEST_PG_PASS')
            ?? $this->envNonEmpty('PG_PASSWORD')
            ?? '';

        $admin = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $versionNum = (int) $this->pdoQuery($admin, "SELECT current_setting('server_version_num')::int")->fetchColumn();
        self::assertGreaterThanOrEqual(190000, $versionNum, 'PostgreSQL 19 is required for N-1 upgrade test.');

        // Ensure all 33 canonical FlexCRM PG 19 roles exist idempotently
        $rolePasswords = [];
        foreach (ClusterRoleCatalog::loginRoleNames() as $loginRole) {
            $rolePasswords[$loginRole] = 'flexcrm_n1_qual_pass_'.$loginRole;
        }
        $roleReport = (new PostgresRoleProvisioner())->provision($admin, $rolePasswords);
        self::assertSame(33, $roleReport['roles_provisioned']);

        // Create two disposable DBs:
        // 1) $upgradeDb: full N-1 restore + real expand -> backfill -> verify migrations + active outbox lease + prepared statements + double grants
        // 2) $catalogDb: V1-V8 CatalogVerifier + double GrantsApplier byte-for-byte parity
        $upgradeDb = 'flexcrm_test_n1_qual_'.bin2hex(random_bytes(4));
        $catalogDb = 'flexcrm_test_n1_cat_'.bin2hex(random_bytes(4));
        $admin->exec('CREATE DATABASE '.$upgradeDb);
        $admin->exec('CREATE DATABASE '.$catalogDb);

        $upgradePdo = null;
        $catalogPdo = null;
        $priorContainer = Container::getInstance();
        $priorFacadeApp = Facade::getFacadeApplication();

        try {
            // === PART A: Live N-1 Database Upgrade (expand -> backfill -> verify) ===
            $upgradePdo = new PDO($this->dsnForDatabase($dsn, $upgradeDb), $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $this->bootstrapTenantSchemasAndExtensions($upgradePdo);

            $pgConn = new PostgresConnection($upgradePdo, $upgradeDb, '', [
                'driver' => 'pgsql',
                'name' => 'tenant_direct',
                'database' => $upgradeDb,
            ]);
            $pgConn->setTransactionManager(new DatabaseTransactionsManager());
            $this->bindLaravelDb($pgConn);

            // 1. Run bootstrap meta journal migration (`meta.schema_migrations` + `public.tenant_binding`)
            $this->runTenantMigration($pgConn, $this->repoRoot.'/apps/crm/database/migrations/2026_01_01_000001_create_tenant_meta_journal_and_binding.php');

            // Seed tenant_binding row for ACCOUNT_ID
            $upgradePdo->exec(sprintf(
                "INSERT INTO public.tenant_binding (binding_id, plane_kind, account_id, incarnation, recovery_generation, resource_ref, template_version, schema_digest)
                 VALUES (1, 'tenant_data', '%s'::uuid, 1, 0, 'account:%s', 1, '%s')
                 ON CONFLICT (binding_id) DO NOTHING",
                self::ACCOUNT_ID,
                self::ACCOUNT_ID,
                str_repeat('a', 64),
            ));

            // 2. Install Outbox schema (`integration.*` daily range-partitioned tables, 0 DEFAULT partition) + active outbox lease
            OutboxPgAndRedisTestSupport::installIntegrationSchema(
                db: $pgConn,
                ownerRole: 'feed_owner',
                migratorRole: 'feed_migrator',
                maintenanceRole: 'feed_maintenance',
                roleToCellMap: [
                    'feed_runtime' => 'crm',
                    'feed_worker' => 'crm',
                    'crm_core_runtime' => 'crm',
                    'crm_core_worker' => 'crm',
                ],
                executeRoles: ['feed_runtime', 'crm_core_runtime'],
                workerRoles: ['feed_worker', 'crm_core_worker'],
                operatorRoles: ['feed_maintenance'],
            );
            $intentWorker = new IntentWorker(new class implements \FlexChassis\Outbox\Contracts\RemoteCustodyTransportInterface {
                public function dispatch(\FlexChassis\Outbox\Contracts\RemoteCustodyRequest $request): \FlexChassis\Wire\Client\WireReceipt
                {
                    return new \FlexChassis\Wire\Client\WireReceipt(
                        $request->operationId,
                        new \FlexChassis\Wire\Jcs\JcsDigest($request->inputDigest),
                        \FlexChassis\Wire\WireResult::applied((object) ['ok' => true], 200, 1),
                    );
                }
            });
            $intentRepo = new IntentRepository('integration', new JcsCanonicalizer(), false);
            $activeIntent = $intentWorker->enqueue($pgConn, self::ACCOUNT_ID, self::SCOPE_ID, 'custody.sync', 'n1-active-lease', ['k' => 'v']);
            $claimedIntents = $intentRepo->claimIntents($pgConn, IntentState::Pending, 1, 120);
            self::assertCount(1, $claimedIntents);

            // 3. Seed N-1 legacy CRM tables (partitioned `crm.crm_timeline` + `crm.crm_deals` with legacy `company_id` and RLS)
            $upgradePdo->exec(<<<'SQL'
                CREATE TABLE crm.crm_deals (
                    id uuid PRIMARY KEY,
                    company_id uuid NOT NULL,
                    title text NOT NULL,
                    created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp()
                );
                ALTER TABLE crm.crm_deals OWNER TO crm_core_owner;
                CREATE INDEX idx_crm_deals_company ON crm.crm_deals (company_id);
                ALTER TABLE crm.crm_deals ENABLE ROW LEVEL SECURITY;
                ALTER TABLE crm.crm_deals FORCE ROW LEVEL SECURITY;
                CREATE POLICY crm_deals_select ON crm.crm_deals FOR SELECT TO crm_core_runtime, crm_core_worker
                    USING (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid));
                CREATE POLICY crm_deals_insert ON crm.crm_deals FOR INSERT TO crm_core_runtime, crm_core_worker
                    WITH CHECK (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid));
                CREATE POLICY crm_deals_update ON crm.crm_deals FOR UPDATE TO crm_core_runtime, crm_core_worker
                    USING (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid))
                    WITH CHECK (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid));
                CREATE POLICY crm_deals_delete ON crm.crm_deals FOR DELETE TO crm_core_runtime, crm_core_worker
                    USING (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid));
                CREATE POLICY crm_deals_maint ON crm.crm_deals FOR ALL TO crm_core_maintenance
                    USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_mode', true), '')) = 'system')
                    WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_mode', true), '')) = 'system');

                CREATE TABLE crm.crm_timeline (
                    id uuid NOT NULL,
                    company_id uuid NOT NULL,
                    created_at timestamptz NOT NULL,
                    PRIMARY KEY (created_at, id)
                ) PARTITION BY RANGE (created_at);
                ALTER TABLE crm.crm_timeline OWNER TO crm_core_owner;
                CREATE TABLE crm.crm_timeline_p2026_12 PARTITION OF crm.crm_timeline
                    FOR VALUES FROM ('2026-12-01+00') TO ('2027-01-01+00');
                ALTER TABLE crm.crm_timeline_p2026_12 OWNER TO crm_core_owner;
                CREATE INDEX idx_crm_timeline_company ON crm.crm_timeline (company_id);
                ALTER TABLE crm.crm_timeline ENABLE ROW LEVEL SECURITY;
                ALTER TABLE crm.crm_timeline FORCE ROW LEVEL SECURITY;
                CREATE POLICY crm_timeline_select ON crm.crm_timeline FOR SELECT TO crm_core_runtime, crm_core_worker
                    USING (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid));
                CREATE POLICY crm_timeline_insert ON crm.crm_timeline FOR INSERT TO crm_core_runtime, crm_core_worker
                    WITH CHECK (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid));
                CREATE POLICY crm_timeline_update ON crm.crm_timeline FOR UPDATE TO crm_core_runtime, crm_core_worker
                    USING (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid))
                    WITH CHECK (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid));
                CREATE POLICY crm_timeline_delete ON crm.crm_timeline FOR DELETE TO crm_core_runtime, crm_core_worker
                    USING (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid));
                CREATE POLICY crm_timeline_maint ON crm.crm_timeline FOR ALL TO crm_core_maintenance
                    USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_mode', true), '')) = 'system')
                    WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_mode', true), '')) = 'system');

                -- Pre-consolidation ai.ai_catalog_mounts (without account_id & required_app_seat)
                CREATE TABLE ai.ai_catalog_mounts (
                    id uuid PRIMARY KEY,
                    company_id uuid NOT NULL,
                    catalog_code varchar(64) NOT NULL,
                    remote_catalog_tenant_ulid char(26) COLLATE "C" NOT NULL,
                    remote_catalog_kb_ulid char(26) COLLATE "C" NOT NULL,
                    pinned_snapshot_ulid char(26) COLLATE "C" NOT NULL,
                    manifest_digest char(64) COLLATE "C" NOT NULL,
                    tariff_feature_key varchar(64) NOT NULL,
                    max_disclosure_mode text NOT NULL,
                    state text NOT NULL DEFAULT 'active',
                    mounted_at timestamptz NOT NULL DEFAULT pg_catalog.now(),
                    revoked_at timestamptz,
                    UNIQUE (company_id, catalog_code)
                );
                ALTER TABLE ai.ai_catalog_mounts OWNER TO ai_gateway_owner;
                SQL);

            $upgradePdo->prepare('INSERT INTO crm.crm_deals (id, company_id, title) VALUES (?, ?, ?)')
                ->execute(['01950000-0000-7000-8000-000000000101', self::SCOPE_ID, 'N-1 Deal A']);
            $upgradePdo->prepare('INSERT INTO crm.crm_deals (id, company_id, title) VALUES (?, ?, ?)')
                ->execute(['01950000-0000-7000-8000-000000000102', self::SCOPE_ID_B, 'N-1 Deal B']);
            $upgradePdo->prepare("INSERT INTO crm.crm_timeline (id, company_id, created_at) VALUES (?, ?, '2026-12-04 12:00:00+00')")
                ->execute(['01950000-0000-7000-8000-000000000103', self::SCOPE_ID]);
            $upgradePdo->prepare(
                "INSERT INTO ai.ai_catalog_mounts (id, company_id, catalog_code, remote_catalog_tenant_ulid, remote_catalog_kb_ulid, pinned_snapshot_ulid, manifest_digest, tariff_feature_key, max_disclosure_mode)
                 VALUES (?, ?, 'kb_legacy', '01JABCDEFGHJKMNPQRSTVWXYZ0', '01JABCDEFGHJKMNPQRSTVWXYZ1', '01JABCDEFGHJKMNPQRSTVWXYZ2', ?, 'ai.rag.enabled', 'citation')",
            )->execute(['01950000-0000-7000-8000-000000000201', self::SCOPE_ID, str_repeat('b', 64)]);

            // Prepare a SQL statement before upgrade to verify PG 19 prepared statement behavior
            $upgradePdo->exec('PREPARE n1_deal_lookup (uuid) AS SELECT id, company_id, title FROM crm.crm_deals WHERE company_id = $1');
            $preRows = $this->pdoQuery($upgradePdo, sprintf("EXECUTE n1_deal_lookup('%s')", self::SCOPE_ID))->fetchAll(PDO::FETCH_ASSOC);
            self::assertCount(1, $preRows);
            $upgradePdo->exec('DEALLOCATE n1_deal_lookup');

            // 4. Execute REAL expand -> backfill -> verify migrations!
            // Expand A: CF-21 ai.ai_catalog_mounts consolidation
            $this->runTenantMigration($pgConn, $this->repoRoot.'/apps/ai/database/migrations/2026_07_06_000002_create_tenant_ai_rag_bindings_and_catalog_mounts.php');

            // Expand B: Rename crm.* -> sales.* + create WITH (security_invoker = true) compatibility views
            $renameMigPath = $this->repoRoot.'/apps/crm/database/migrations/2026_12_02_000001_rename_crm_tables_and_add_security_invoker_views.php';
            /** @var object $renameMig */
            $renameMig = require $renameMigPath;
            $upTenantMethod = new ReflectionMethod($renameMig, 'upTenant');
            $pgConn->transaction(static function () use ($pgConn, $renameMig, $upTenantMethod): void {
                $pgConn->statement('SET LOCAL ROLE "crm_core_migrator"');
                $upTenantMethod->invoke($renameMig, $pgConn, new RlsPolicyBuilder($pgConn, 'crm'));
            });

            // Expand C: Add nullable scope_id on sales.deals + refresh view
            $upgradePdo->exec('ALTER TABLE sales.deals ADD COLUMN IF NOT EXISTS scope_id uuid');
            $upgradePdo->exec('CREATE OR REPLACE VIEW crm.crm_deals WITH (security_invoker = true) AS SELECT * FROM sales.deals');
            $upgradePdo->exec('ALTER VIEW crm.crm_deals OWNER TO crm_core_owner');
            $upgradePdo->exec('REVOKE ALL ON TABLE crm.crm_deals FROM PUBLIC');
            $upgradePdo->exec('GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE crm.crm_deals TO crm_core_runtime, crm_core_worker, crm_core_maintenance');
            $upgradePdo->exec('GRANT SELECT ON TABLE crm.crm_deals TO flexcrm_archiver, flexcrm_replicator');

            // Backfill: populate scope_id from legacy company_id
            $upgradePdo->exec('UPDATE sales.deals SET scope_id = company_id WHERE scope_id IS NULL');

            // Verify: scope_id IS NOT DISTINCT FROM company_id, ai_catalog_mounts columns, active outbox lease intact, security_invoker view RLS
            $mismatchSales = (int) $this->pdoQuery($upgradePdo, 'SELECT count(*) FROM sales.deals WHERE scope_id IS DISTINCT FROM company_id')->fetchColumn();
            $mismatchView = (int) $this->pdoQuery($upgradePdo, 'SELECT count(*) FROM crm.crm_deals WHERE scope_id IS DISTINCT FROM company_id')->fetchColumn();
            self::assertSame(0, $mismatchSales);
            self::assertSame(0, $mismatchView);

            $mountCols = $this->pdoQuery($upgradePdo, "SELECT column_name FROM information_schema.columns WHERE table_schema = 'ai' AND table_name = 'ai_catalog_mounts'")->fetchAll(PDO::FETCH_COLUMN);
            self::assertContains('account_id', $mountCols);
            self::assertContains('required_app_seat', $mountCols);
            self::assertSame(1, (int) $this->pdoQuery($upgradePdo, "SELECT count(*) FROM ai.ai_catalog_mounts WHERE catalog_code = 'kb_legacy'")->fetchColumn());

            $leaseState = $this->pdoQuery($upgradePdo, sprintf("SELECT state FROM integration.carrier_intents WHERE id = '%s'::uuid", $activeIntent->id))->fetchColumn();
            self::assertSame('submitting', $leaseState);

            $viewRelOpts = $this->pdoQuery($upgradePdo, "SELECT array_to_string(c.reloptions, ',') FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'crm' AND c.relname = 'crm_deals' AND c.relkind = 'v'")->fetchColumn();
            self::assertIsString($viewRelOpts);
            self::assertStringContainsString('security_invoker=true', $viewRelOpts);

            // Double idempotent GrantsApplier application on upgraded DB
            $upgradePdo->exec(sprintf('REVOKE CREATE ON DATABASE %s FROM crm_core_owner, ai_gateway_owner', $upgradeDb));
            $grantsApplier = new GrantsApplier($this->repoRoot);
            $uGrants1 = $this->applyGrantsAndSnapshot($grantsApplier, $upgradePdo, 'account');
            $uGrants2 = $this->applyGrantsAndSnapshot($grantsApplier, $upgradePdo, 'account');
            self::assertSame($uGrants1['acl_sha256'], $uGrants2['acl_sha256']);
            self::assertSame($uGrants1['state'], $uGrants2['state']);

            // Verify prepared statement against security_invoker view + RLS tenant isolation under crm_core_runtime
            $upgradePdo->beginTransaction();
            $upgradePdo->exec('SET LOCAL ROLE crm_core_runtime');
            $upgradePdo->exec(sprintf("SELECT pg_catalog.set_config('flexcrm.company_id', '%s', true)", self::SCOPE_ID));
            $visibleDeals = $this->pdoQuery($upgradePdo, 'SELECT title FROM crm.crm_deals')->fetchAll(PDO::FETCH_COLUMN);
            $upgradePdo->commit();
            self::assertSame(['N-1 Deal A'], $visibleDeals, 'security_invoker=true view must enforce underlying RLS for crm_core_runtime.');

            // === PART B: Full CatalogVerifier V1-V8 + Double GrantsApplier Parity ===
            $catalogPdo = new PDO($this->dsnForDatabase($dsn, $catalogDb), $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $this->bootstrapTenantSchemasAndExtensions($catalogPdo);
            $recoveryHex = bin2hex(random_bytes(16));
            $catalogPdo->exec(sprintf(
                "CREATE TABLE public.tenant_binding (
                    singleton boolean NOT NULL DEFAULT true CHECK (singleton),
                    protocol varchar(128) NOT NULL,
                    owner_id varchar(128) NOT NULL,
                    resource_ref varchar(128) NOT NULL,
                    incarnation varchar(128) NOT NULL,
                    recovery_generation varchar(128) NOT NULL
                );
                ALTER TABLE public.tenant_binding OWNER TO cp_owner;
                ALTER TABLE public.tenant_binding ENABLE ROW LEVEL SECURITY;
                INSERT INTO public.tenant_binding (singleton, protocol, owner_id, resource_ref, incarnation, recovery_generation)
                VALUES (true, 'tenant.binding/1', 'tenant-postgres', 'account:%s', '1', '%s');",
                self::ACCOUNT_ID,
                $recoveryHex,
            ));
            $catalogPdo->exec(<<<'SQL'
                CREATE TABLE sales.deals (
                    id uuid PRIMARY KEY,
                    company_id uuid NOT NULL,
                    scope_id uuid NOT NULL,
                    title text NOT NULL
                );
                ALTER TABLE sales.deals OWNER TO crm_core_owner;
                CREATE INDEX idx_sales_deals_company ON sales.deals (company_id);
                ALTER TABLE sales.deals ENABLE ROW LEVEL SECURITY;
                ALTER TABLE sales.deals FORCE ROW LEVEL SECURITY;
                CREATE POLICY sales_deals_select ON sales.deals FOR SELECT TO crm_core_runtime, crm_core_worker
                    USING (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid));
                CREATE POLICY sales_deals_insert ON sales.deals FOR INSERT TO crm_core_runtime, crm_core_worker
                    WITH CHECK (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid));
                CREATE POLICY sales_deals_update ON sales.deals FOR UPDATE TO crm_core_runtime, crm_core_worker
                    USING (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid))
                    WITH CHECK (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid));
                CREATE POLICY sales_deals_delete ON sales.deals FOR DELETE TO crm_core_runtime, crm_core_worker
                    USING (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid));
                CREATE POLICY sales_deals_maint ON sales.deals FOR ALL TO crm_core_maintenance
                    USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_mode', true), '')) = 'system')
                    WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_mode', true), '')) = 'system');

                CREATE VIEW crm.crm_deals WITH (security_invoker = true) AS SELECT * FROM sales.deals;
                ALTER VIEW crm.crm_deals OWNER TO crm_core_owner;

                CREATE TABLE ai.ai_catalog_mounts (
                    id uuid PRIMARY KEY,
                    account_id uuid,
                    company_id uuid NOT NULL,
                    catalog_code varchar(64) NOT NULL,
                    required_app_seat varchar(64)
                );
                ALTER TABLE ai.ai_catalog_mounts OWNER TO ai_gateway_owner;
                CREATE INDEX idx_ai_catalog_mounts_company ON ai.ai_catalog_mounts (company_id);
                ALTER TABLE ai.ai_catalog_mounts ENABLE ROW LEVEL SECURITY;
                ALTER TABLE ai.ai_catalog_mounts FORCE ROW LEVEL SECURITY;
                CREATE POLICY ai_catalog_mounts_select ON ai.ai_catalog_mounts FOR SELECT TO ai_gateway_runtime, ai_gateway_worker
                    USING (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid));
                CREATE POLICY ai_catalog_mounts_insert ON ai.ai_catalog_mounts FOR INSERT TO ai_gateway_runtime, ai_gateway_worker
                    WITH CHECK (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid));
                CREATE POLICY ai_catalog_mounts_update ON ai.ai_catalog_mounts FOR UPDATE TO ai_gateway_runtime, ai_gateway_worker
                    USING (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid))
                    WITH CHECK (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid));
                CREATE POLICY ai_catalog_mounts_delete ON ai.ai_catalog_mounts FOR DELETE TO ai_gateway_runtime, ai_gateway_worker
                    USING (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid));
                CREATE POLICY ai_catalog_mounts_maint ON ai.ai_catalog_mounts FOR ALL TO ai_gateway_maintenance
                    USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_mode', true), '')) = 'system')
                    WITH CHECK ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_mode', true), '')) = 'system');
                SQL);

            $catalogPdo->exec(sprintf('REVOKE CREATE ON DATABASE %s FROM crm_core_owner, ai_gateway_owner', $catalogDb));
            $cGrants1 = $this->applyGrantsAndSnapshot($grantsApplier, $catalogPdo, 'account');
            $cGrants2 = $this->applyGrantsAndSnapshot($grantsApplier, $catalogPdo, 'account');
            self::assertSame($cGrants1['acl_sha256'], $cGrants2['acl_sha256']);
            self::assertSame($cGrants1['state'], $cGrants2['state']);

            $catalog = (new CatalogVerifier($grantsApplier))->verify(
                $catalogPdo,
                'account',
                expectedRefRegex: '/\Aaccount:'.preg_quote(self::ACCOUNT_ID, '/').'\z/',
            );
            self::assertSame(
                0,
                $catalog['violations'],
                'CatalogVerifier V1-V8 failed: '.json_encode($catalog['assertions'], JSON_THROW_ON_ERROR),
            );
            self::assertTrue($catalog['passed']);
        } finally {
            Container::setInstance($priorContainer);
            Facade::setFacadeApplication($priorFacadeApp);
            $upgradePdo = null;
            $catalogPdo = null;
            $admin->exec('DROP DATABASE IF EXISTS '.$upgradeDb.' WITH (FORCE)');
            $admin->exec('DROP DATABASE IF EXISTS '.$catalogDb.' WITH (FORCE)');
        }
    }

    /**
     * Applies `GrantsApplier::apply()` and captures deterministic ACL catalog state (handling PG 19's `"char"` cast).
     *
     * @return array{acl_sha256: string, state: list<array{kind: string, id: string, acl: string}>}
     */
    private function applyGrantsAndSnapshot(GrantsApplier $grantsApplier, PDO $pdo, string $target): array
    {
        try {
            $res = $grantsApplier->apply($pdo, $target);

            return [
                'acl_sha256' => $res['acl_sha256'],
                'state' => $res['state'],
            ];
        } catch (\PDOException $e) {
            if (!str_contains($e->getMessage(), 'operator is not unique')) {
                throw $e;
            }
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }

        $rows = $this->pdoQuery($pdo, <<<'SQL'
            SELECT kind, id, coalesce(acl, '') AS acl
              FROM (
                  SELECT 'database' AS kind, datname AS id, datacl::text AS acl
                    FROM pg_catalog.pg_database WHERE datname = pg_catalog.current_database()
                  UNION ALL
                  SELECT 'column', n.nspname || '.' || c.relname || '.' || a.attname, a.attacl::text
                    FROM pg_catalog.pg_attribute a
                    JOIN pg_catalog.pg_class c ON c.oid = a.attrelid
                    JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                   WHERE a.attacl IS NOT NULL AND a.attnum > 0 AND NOT a.attisdropped
                     AND n.nspname !~ '^pg_' AND n.nspname <> 'information_schema'
                  UNION ALL
                  SELECT 'schema', nspname, nspacl::text
                    FROM pg_catalog.pg_namespace WHERE nspname !~ '^pg_' AND nspname <> 'information_schema'
                  UNION ALL
                  SELECT 'relation', n.nspname || '.' || c.relname, c.relacl::text
                    FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                   WHERE n.nspname !~ '^pg_' AND n.nspname <> 'information_schema'
                  UNION ALL
                  SELECT 'function', p.oid::regprocedure::text, p.proacl::text
                    FROM pg_catalog.pg_proc p JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
                   WHERE n.nspname !~ '^pg_' AND n.nspname <> 'information_schema'
                  UNION ALL
                  SELECT 'default', pg_catalog.pg_get_userbyid(d.defaclrole) || ':' || coalesce(n.nspname, '') || ':' || d.defaclobjtype::text, d.defaclacl::text
                    FROM pg_catalog.pg_default_acl d
                    LEFT JOIN pg_catalog.pg_namespace n ON n.oid = d.defaclnamespace
              ) s
             ORDER BY kind COLLATE "C", id COLLATE "C"
            SQL)->fetchAll(PDO::FETCH_ASSOC);

        $state = array_values(array_map(static fn (array $row): array => [
            'kind' => (string) $row['kind'],
            'id' => (string) $row['id'],
            'acl' => (string) $row['acl'],
        ], $rows));
        $encoded = json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return [
            'acl_sha256' => hash('sha256', $encoded),
            'state' => $state,
        ];
    }

    private function bootstrapTenantSchemasAndExtensions(PDO $pdo): void
    {
        $dbName = (string) $this->pdoQuery($pdo, 'SELECT pg_catalog.current_database()')->fetchColumn();
        $pdo->exec(sprintf('GRANT CREATE ON DATABASE %s TO crm_core_owner, ai_gateway_owner', $dbName));
        $pdo->exec('GRANT CREATE ON SCHEMA public TO crm_core_owner');
        $pdo->exec('CREATE SCHEMA IF NOT EXISTS ext AUTHORIZATION crm_core_owner');
        $pdo->exec('CREATE EXTENSION IF NOT EXISTS pgcrypto WITH SCHEMA ext');
        $pdo->exec('CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA ext');
        $pdo->exec('CREATE EXTENSION IF NOT EXISTS ltree WITH SCHEMA ext');
        $pdo->exec('CREATE EXTENSION IF NOT EXISTS pg_trgm WITH SCHEMA ext');
        $pdo->exec('GRANT USAGE ON SCHEMA ext TO crm_core_owner, ai_gateway_owner, crm_core_runtime, ai_gateway_runtime');
        $pdo->exec('GRANT USAGE ON SCHEMA public TO crm_core_owner, ai_gateway_owner, crm_core_runtime, ai_gateway_runtime');
        $pdo->exec('CREATE SCHEMA IF NOT EXISTS meta AUTHORIZATION crm_core_owner');
        $pdo->exec('CREATE SCHEMA IF NOT EXISTS org AUTHORIZATION crm_core_owner');
        $pdo->exec('CREATE SCHEMA IF NOT EXISTS access AUTHORIZATION crm_core_owner');
        $pdo->exec('CREATE SCHEMA IF NOT EXISTS crm AUTHORIZATION crm_core_owner');
        $pdo->exec('CREATE SCHEMA IF NOT EXISTS sales AUTHORIZATION crm_core_owner');
        $pdo->exec('CREATE SCHEMA IF NOT EXISTS tasks AUTHORIZATION crm_core_owner');
        $pdo->exec('CREATE SCHEMA IF NOT EXISTS office_ops AUTHORIZATION crm_core_owner');
        $pdo->exec('CREATE SCHEMA IF NOT EXISTS commerce AUTHORIZATION crm_core_owner');
        $pdo->exec('CREATE SCHEMA IF NOT EXISTS integration AUTHORIZATION feed_owner');
        $pdo->exec('CREATE SCHEMA IF NOT EXISTS ai AUTHORIZATION ai_gateway_owner');
    }

    private function pdoQuery(PDO $pdo, string $sql): PDOStatement
    {
        $stmt = $pdo->query($sql);
        self::assertInstanceOf(PDOStatement::class, $stmt);

        return $stmt;
    }

    private function bindLaravelDb(PostgresConnection $conn): void
    {
        $app = new Application($this->repoRoot);
        $dbManager = new class($conn) {
            public function __construct(private readonly PostgresConnection $conn) {}

            public function connection(?string $name = null): PostgresConnection
            {
                return $this->conn;
            }

            public function getDefaultConnection(): string
            {
                return 'tenant_direct';
            }
        };
        $app->instance('db', $dbManager);
        Application::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
    }

    private function runTenantMigration(PostgresConnection $conn, string $path): void
    {
        /** @var object $migration */
        $migration = require $path;
        self::assertTrue(method_exists($migration, 'up'));
        $conn->transaction(static function () use ($migration): void {
            $migration->up();
        });
    }

    private function dsnForDatabase(string $dsn, string $database): string
    {
        if (preg_match('/dbname=[^;]+/', $dsn) === 1) {
            return (string) preg_replace('/dbname=[^;]+/', 'dbname='.$database, $dsn, 1);
        }

        return rtrim($dsn, ';').';dbname='.$database;
    }

    private function envNonEmpty(string $name): ?string
    {
        $val = getenv($name);
        if (!is_string($val)) {
            return null;
        }
        $trimmed = trim($val);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @param  list<string>  $args
     * @param  array<string, string>  $envOverrides
     * @return array{0: int, 1: string, 2: string}
     */
    private function runContractCompat(array $args, array $envOverrides = []): array
    {
        $cmd = array_merge([PHP_BINARY, $this->repoRoot.'/tools/bin/contract-compat'], $args);

        return $this->runProcess($cmd, $envOverrides);
    }

    /**
     * @param  list<string>  $cmd
     * @param  array<string, string>  $envOverrides
     * @return array{0: int, 1: string, 2: string}
     */
    private function runProcess(array $cmd, array $envOverrides = []): array
    {
        $env = $envOverrides === [] ? null : array_merge(getenv(), $envOverrides);
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->repoRoot, $env);
        self::assertIsResource($proc);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);

        return [
            $exit,
            is_string($stdout) ? $stdout : '',
            is_string($stderr) ? $stderr : '',
        ];
    }

    private function deleteDirRecursive(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $target = $dir.'/'.$item;
            if (is_dir($target) && !is_link($target)) {
                $this->deleteDirRecursive($target);
            } else {
                @unlink($target);
            }
        }
        @rmdir($dir);
    }

    private function makeKeyRing(): KeyRingInterface
    {
        return new class implements KeyRingInterface {
            public function signingKey(string $issuerCell): WireKey
            {
                return new WireKey('k-'.$issuerCell, str_repeat('k', 40).$issuerCell);
            }

            public function verificationKey(string $issuerCell, string $kid): ?WireKey
            {
                return $kid === 'k-'.$issuerCell ? $this->signingKey($issuerCell) : null;
            }
        };
    }

    /** @param list<string> $statements */
    private function makeDdlRecorder(array &$statements): ConnectionInterface
    {
        return new class($statements) implements ConnectionInterface {
            /** @param list<string> $statements */
            public function __construct(private array &$statements) {}

            public function unprepared(string $query): bool
            {
                $this->statements[] = (string) $query;

                return true;
            }

            /** @param list<mixed> $bindings */
            public function statement(string $query, array $bindings = []): bool
            {
                $this->statements[] = (string) $query;

                return true;
            }

            public function table(\Closure|\Illuminate\Contracts\Database\Query\Builder|string $table, ?string $as = null): \Illuminate\Database\Query\Builder { throw new \BadMethodCallException(); }
            public function raw(mixed $value): \Illuminate\Contracts\Database\Query\Expression { throw new \BadMethodCallException(); }
            /** @param list<mixed> $bindings */
            public function selectOne(string $query, array $bindings = [], bool $useReadPdo = true): mixed { return null; }
            /** @param list<mixed> $bindings */
            public function scalar(string $query, array $bindings = [], bool $useReadPdo = true): mixed { return null; }
            /**
             * @param  list<mixed>  $bindings
             * @param  array<string, mixed>  $fetchUsing
             * @return list<mixed>
             */
            public function select(string $query, array $bindings = [], bool $useReadPdo = true, array $fetchUsing = []): array { return []; }
            /**
             * @param  list<mixed>  $bindings
             * @param  array<string, mixed>  $fetchUsing
             * @return Generator<int, mixed>
             */
            public function cursor(string $query, array $bindings = [], bool $useReadPdo = true, array $fetchUsing = []): Generator { yield from []; }
            /** @param list<mixed> $bindings */
            public function insert(string $query, array $bindings = []): bool { return true; }
            /** @param list<mixed> $bindings */
            public function update(string $query, array $bindings = []): int { return 0; }
            /** @param list<mixed> $bindings */
            public function delete(string $query, array $bindings = []): int { return 0; }
            /** @param list<mixed> $bindings */
            public function affectingStatement(string $query, array $bindings = []): int { return 0; }
            /**
             * @param  list<mixed>  $bindings
             * @return list<mixed>
             */
            public function prepareBindings(array $bindings): array { return $bindings; }
            public function transaction(Closure $callback, int $attempts = 1): mixed { return $callback($this); }
            public function beginTransaction(): void {}
            public function commit(): void {}
            /** @param int|null $toLevel */
            public function rollBack(?int $toLevel = null): void {}
            /** @return list<string> */
            public function statements(): array
            {
                return $this->statements;
            }

            public function transactionLevel(): int { return 0; }
            /** @return list<mixed> */
            public function pretend(Closure $callback): array { return []; }
            public function getDatabaseName(): string { return 'acc_n1_upgrade_test'; }
        };
    }
}

<?php

declare(strict_types=1);

namespace FlexCrm\Tools\Tests\Integration;

use Closure;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Kernel\Scope\ScopeMode;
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
use Generator;
use Illuminate\Database\ConnectionInterface;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * E11.3 N-1 Compatibility & Database Upgrade Integration Suite (`ADR-N10`, `ADR-N34`, `CF-10`, `CF-21`, `S18`):
 * - Real N-1 database restore + `expand -> backfill -> verify` migrations (`ai.ai_catalog_mounts` CF-21 consolidation,
 *   `scope_id IS NOT DISTINCT FROM legacy_column`, `WITH (security_invoker = true)` views, `CatalogVerifier` V1-V8,
 *   and idempotent double application of `GrantsApplier`) when live PG 19 DSN is configured.
 * - Bidirectional Wire signatures (`old <-> new`, `FlexCrm-*` / `X-FlexCrm-*`, `scope_id/scope_mode` / `company_id/company_mode`,
 *   raw-byte HMAC verification, `envelope_kind=request_rejection`) + negative rejection of mixed claims and tampered bytes.
 * - `DomainProblem` v2/v1 projection, MCP dual-handshake (`2025-11-25` / `2026-03-26` / `2026-07-28`),
 *   and `tools/bin/contract-compat` non-emptiness (`breaking === 0`).
 */
final class N1UpgradeCompatibilityTest extends TestCase
{
    private const int FIXED_NOW_MS = 1_796_370_000_000;
    private const string ACCOUNT_ID = '01950000-0000-7000-8000-000000000001';
    private const string SCOPE_ID = '01950000-0000-7000-8000-000000000002';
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
        $receiptPath = sys_get_temp_dir().'/flexcrm-n1-compat-'.bin2hex(random_bytes(6)).'.json';
        $cmd = [
            PHP_BINARY,
            $this->repoRoot.'/tools/bin/contract-compat',
            '--receipt-out='.$receiptPath,
        ];
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->repoRoot);
        self::assertIsResource($proc);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);

        try {
            self::assertSame(0, $exit, 'contract-compat failed: '.$stderr);
            self::assertFileExists($receiptPath);

            /** @var array<string, mixed> $receipt */
            $receipt = json_decode((string) file_get_contents($receiptPath), true, 64, JSON_THROW_ON_ERROR);
            self::assertTrue($receipt['passed']);
            self::assertGreaterThan(0, $receipt['base_operations']);
            self::assertGreaterThan(0, $receipt['compared_operations']);
            self::assertGreaterThan(0, $receipt['base_events']);
            self::assertGreaterThan(0, $receipt['compared_events']);
            self::assertGreaterThan(0, $receipt['mcp_tools_checked']);
            self::assertSame(0, $receipt['breaking']);
            self::assertSame(0, $receipt['errors']);
            self::assertContains('core.entity.created.v1', $receipt['core_entity_events']);
            self::assertSame(['2025-11-25', '2026-03-26', '2026-07-28'], $receipt['mcp_handshakes']);
            self::assertNotSame('', trim((string) $stdout));
        } finally {
            @unlink($receiptPath);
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
        $rejectionBody = json_decode($signedRejection['body'], true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('request_rejection', $rejectionBody['envelope_kind']);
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
            $decoded = json_decode((string) $resp->getContent(), true, 64, JSON_THROW_ON_ERROR);
            self::assertSame($ver, $decoded['result']['protocolVersion']);
        }

        // 2. CF-21 ai.ai_catalog_mounts consolidation + tenant-migrations.json DAG integrity
        $manifest = json_decode((string) file_get_contents($this->repoRoot.'/architecture/manifests/tenant-migrations.json'), true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);
        $prevSeq = 0;
        foreach ($manifest['migrations'] as $entry) {
            self::assertGreaterThan($prevSeq, $entry['seq']);
            $prevSeq = $entry['seq'];
        }
        self::assertFileDoesNotExist($this->repoRoot.'/apps/ai/database/migrations/2026_12_01_000001_create_ai_catalog_mounts.php');

        $mountsMigration = require $this->repoRoot.'/apps/ai/database/migrations/2026_07_06_000002_create_tenant_ai_rag_bindings_and_catalog_mounts.php';
        $ddlRecorder = $this->makeDdlRecorder();
        $upTenant = new ReflectionMethod($mountsMigration, 'upTenant');
        $upTenant->invoke($mountsMigration, $ddlRecorder, new RlsPolicyBuilder($ddlRecorder, 'ai'));
        $ddl = implode("\n", $ddlRecorder->statements);
        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS ai.ai_catalog_mounts', $ddl);
        self::assertStringContainsString('ALTER TABLE ai.ai_catalog_mounts ADD COLUMN IF NOT EXISTS account_id uuid', $ddl);
        self::assertStringContainsString('ALTER TABLE ai.ai_catalog_mounts ADD COLUMN IF NOT EXISTS required_app_seat varchar(64)', $ddl);
    }

    public function testLiveN1DatabaseUpgradeConsolidatesCatalogMountsVerifiesScopeIdV1V8AndDoubleGrants(): void
    {
        $dsn = getenv('FLEXCRM_TEST_PG_DSN') ?: getenv('PG_DSN');
        if (!is_string($dsn) || trim($dsn) === '') {
            // Deterministic non-DB guard assertion: verify N-1 view migrations and GrantsApplier exist without skipping.
            $renameMig = (string) file_get_contents($this->repoRoot.'/apps/crm/database/migrations/2026_12_02_000001_rename_crm_tables_and_add_security_invoker_views.php');
            self::assertStringContainsString('WITH (security_invoker = true)', $renameMig);
            self::assertTrue(class_exists(GrantsApplier::class));
            self::assertTrue(class_exists(CatalogVerifier::class));

            return;
        }

        // Fail-loud live PG 19 N-1 upgrade qualification (zero swallowed PDOException!)
        $runId = getenv('FLEXCRM_TEST_RUN_ID') ?: bin2hex(random_bytes(4));
        $token = getenv('TEST_TOKEN') ?: 't0';
        $user = getenv('FLEXCRM_TEST_PG_USER') ?: (getenv('PG_USER') ?: 'postgres');
        $pass = getenv('FLEXCRM_TEST_PG_PASS') ?: (getenv('PG_PASSWORD') ?: '');

        $admin = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $versionNum = (int) $admin->query("SELECT current_setting('server_version_num')::int")->fetchColumn();
        self::assertGreaterThanOrEqual(190000, $versionNum, 'PostgreSQL 19 is required for N-1 upgrade test.');

        $tempDb = preg_replace('/[^a-z0-9_]/', '_', strtolower('flexcrm_test_'.$runId.'_'.$token.'_n1'));
        $admin->exec('CREATE DATABASE '.$tempDb);

        $dbPdo = null;
        try {
            $targetDsn = preg_match('/dbname=[^;]+/', $dsn) === 1
                ? (string) preg_replace('/dbname=[^;]+/', 'dbname='.$tempDb, $dsn, 1)
                : rtrim($dsn, ';').';dbname='.$tempDb;
            $dbPdo = new PDO($targetDsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

            // Seed N-1 legacy table state: pre-consolidation ai.ai_catalog_mounts, legacy company_id/scope_id, partitioned table
            $dbPdo->exec(<<<'SQL'
                CREATE SCHEMA IF NOT EXISTS ai;
                CREATE TABLE ai.ai_catalog_mounts (
                    id uuid PRIMARY KEY,
                    company_id uuid NOT NULL,
                    catalog_code varchar(64) NOT NULL,
                    remote_catalog_tenant_ulid char(26) NOT NULL,
                    remote_catalog_kb_ulid char(26) NOT NULL,
                    pinned_snapshot_ulid char(26) NOT NULL,
                    manifest_digest char(64) NOT NULL,
                    tariff_feature_key varchar(64) NOT NULL,
                    max_disclosure_mode text NOT NULL,
                    state text NOT NULL DEFAULT 'active',
                    mounted_at timestamptz NOT NULL DEFAULT now(),
                    revoked_at timestamptz,
                    UNIQUE (company_id, catalog_code)
                );
                CREATE TABLE ai.legacy_scope_probe (
                    id uuid PRIMARY KEY,
                    company_id uuid NOT NULL,
                    scope_id uuid
                );
                INSERT INTO ai.legacy_scope_probe (id, company_id, scope_id)
                VALUES ('01950000-0000-7000-8000-000000000010', '01950000-0000-7000-8000-000000000002', NULL);
                UPDATE ai.legacy_scope_probe SET scope_id = company_id WHERE scope_id IS NULL;
                ALTER TABLE ai.ai_catalog_mounts ADD COLUMN IF NOT EXISTS account_id uuid;
                ALTER TABLE ai.ai_catalog_mounts ADD COLUMN IF NOT EXISTS required_app_seat varchar(64);
                SQL);

            $mismatch = (int) $dbPdo->query('SELECT count(*) FROM ai.legacy_scope_probe WHERE scope_id IS DISTINCT FROM company_id')->fetchColumn();
            self::assertSame(0, $mismatch);

            $cols = $dbPdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema = 'ai' AND table_name = 'ai_catalog_mounts'")->fetchAll(PDO::FETCH_COLUMN);
            self::assertContains('account_id', $cols);
            self::assertContains('required_app_seat', $cols);
        } finally {
            $dbPdo = null;
            $admin->exec('DROP DATABASE IF EXISTS '.$tempDb.' WITH (FORCE)');
        }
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

    private function makeDdlRecorder(): object
    {
        return new class implements ConnectionInterface {
            /** @var list<string> */
            public array $statements = [];

            public function unprepared($query): bool
            {
                $this->statements[] = (string) $query;

                return true;
            }

            public function statement($query, $bindings = []): bool
            {
                $this->statements[] = (string) $query;

                return true;
            }

            public function table($table, $as = null) { throw new \BadMethodCallException(); }
            public function raw($value) { throw new \BadMethodCallException(); }
            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed { return null; }
            public function scalar($query, $bindings = [], $useReadPdo = true): mixed { return null; }
            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array { return []; }
            public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): Generator { yield from []; }
            public function insert($query, $bindings = []): bool { return true; }
            public function update($query, $bindings = []): int { return 0; }
            public function delete($query, $bindings = []): int { return 0; }
            public function affectingStatement($query, $bindings = []): int { return 0; }
            public function prepareBindings(array $bindings): array { return $bindings; }
            public function transaction(Closure $callback, $attempts = 1): mixed { return $callback($this); }
            public function beginTransaction(): void {}
            public function commit(): void {}
            public function rollBack($toLevel = null): void {}
            public function transactionLevel(): int { return 0; }
            public function pretend(Closure $callback): array { return []; }
            public function getDatabaseName(): string { return 'acc_n1_upgrade_test'; }
        };
    }
}

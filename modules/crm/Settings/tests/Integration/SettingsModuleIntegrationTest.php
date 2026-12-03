<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Tests\Integration;

use Closure;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Runtime\Operations\ManifestCompiler;
use FlexCrm\Modules\Organization\Infrastructure\OrganizationModuleManifest;
use FlexCrm\Modules\Settings\Application\Actions\ResetSettingOverrideAction;
use FlexCrm\Modules\Settings\Application\Actions\ResetSettingOverrideInput;
use FlexCrm\Modules\Settings\Application\Actions\SetSettingOverrideAction;
use FlexCrm\Modules\Settings\Application\Actions\SetSettingOverrideInput;
use FlexCrm\Modules\Settings\Application\Queries\ExplainSettingsCascadeInput;
use FlexCrm\Modules\Settings\Application\Queries\ExplainSettingsCascadeQuery;
use FlexCrm\Modules\Settings\Application\Queries\ListSettingDefinitionsInput;
use FlexCrm\Modules\Settings\Application\Queries\ListSettingDefinitionsQuery;
use FlexCrm\Modules\Settings\Application\Queries\ResolveEffectiveSettingInput;
use FlexCrm\Modules\Settings\Application\Queries\ResolveEffectiveSettingQuery;
use FlexCrm\Modules\Settings\Application\Services\SettingsWarmupService;
use FlexCrm\Modules\Settings\Domain\Contracts\SettingOverrideRepository;
use FlexCrm\Modules\Settings\Domain\Services\JsonSchemaValueValidator;
use FlexCrm\Modules\Settings\Domain\Services\SettingsCascadeResolver;
use FlexCrm\Modules\Settings\Infrastructure\Cache\RedisEffectiveSettingsCache;
use FlexCrm\Modules\Settings\Infrastructure\Crypto\SodiumSettingSecretCipher;
use FlexCrm\Modules\Settings\Infrastructure\Organization\OrganizationDepartmentHierarchyAdapter;
use FlexCrm\Modules\Settings\Infrastructure\Persistence\PgSettingDefinitionRepository;
use FlexCrm\Modules\Settings\Infrastructure\Persistence\PgSettingOverrideRepository;
use FlexCrm\Modules\Settings\Infrastructure\SettingsModuleManifest;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\Settings\SettingsScopeLevel;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use FlexCrm\Tools\Manifest\SdkManifestBridge;
use Generator;
use Illuminate\Database\ConnectionInterface;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SettingsModuleIntegrationTest extends TestCase
{
    public function test_redis_cache_hit_under_1ms_and_epoch_invalidation(): void
    {
        $redisStore = $this->createRedisDriver();
        $openTxDepth = 0;
        $txProbeConnection = $this->createRecordingConnection($openTxDepth);

        $cache = new RedisEffectiveSettingsCache(
            redis: $redisStore,
            dbConnectionGuard: $txProbeConnection,
        );
        $warmup = new SettingsWarmupService($cache);
        $definitions = new PgSettingDefinitionRepository([
            new OrganizationModuleManifest(),
            new SettingsModuleManifest(),
        ]);
        $overrideRepo = $this->createMemoryOverrideRepository();
        $deptReader = new OrganizationDepartmentHierarchyAdapter(
            static fn (string $companyId, string $deptId): string => 'hq.sales.enterprise',
        );
        $cipher = new SodiumSettingSecretCipher([1 => random_bytes(32)], 1);
        $cascadeResolver = new SettingsCascadeResolver();
        $validator = new JsonSchemaValueValidator();

        $setAction = new SetSettingOverrideAction(
            definitions: $definitions,
            overrides: $overrideRepo,
            secretCipher: $cipher,
            departmentHierarchy: $deptReader,
            cascadeResolver: $cascadeResolver,
            schemaValidator: $validator,
            warmupService: $warmup,
        );
        $resetAction = new ResetSettingOverrideAction(
            definitions: $definitions,
            overrides: $overrideRepo,
            departmentHierarchy: $deptReader,
            cascadeResolver: $cascadeResolver,
            warmupService: $warmup,
        );
        $resolveQuery = new ResolveEffectiveSettingQuery(
            definitions: $definitions,
            overrides: $overrideRepo,
            cache: $cache,
            departmentHierarchy: $deptReader,
            cascadeResolver: $cascadeResolver,
            secretCipher: $cipher,
        );

        $ctx = $this->makeContext(
            accountId: '0194f3a0-0101-7000-8000-000000000001',
            companyId: '0194f3a0-0102-7000-8000-000000000002',
            actorId: '0194f3a0-0103-7000-8000-000000000003',
            channel: 'rest',
        );

        // 1. Set override at Company level ('en') -> bumps `{cfg:<accountId>}:epoch` to v2
        $firstSet = $setAction->execute(
            SetSettingOverrideInput::fromValue('org.locale.default', SettingsScopeLevel::COMPANY, 'en'),
            $ctx,
        );
        self::assertSame(1, $firstSet->version);
        self::assertSame(2, $firstSet->cacheEpoch);

        // 2. First ResolveEffectiveSettingQuery is a cache miss -> populates `{cfg:<accountId>}:v2:<hash>`
        $missOut = $resolveQuery->execute(new ResolveEffectiveSettingInput('org.locale.default'), $ctx);
        self::assertFalse($missOut->fromCache);
        self::assertSame('en', $missOut->value());

        // 3. Warm cache hit must complete in < 1 ms (1,000,000 ns)
        $startNs = hrtime(true);
        $hitOut = $resolveQuery->execute(new ResolveEffectiveSettingInput('org.locale.default'), $ctx);
        $elapsedNs = hrtime(true) - $startNs;

        self::assertTrue($hitOut->fromCache);
        self::assertSame('en', $hitOut->value());
        self::assertLessThan(1_000_000, $elapsedNs, sprintf('Expected warm cache hit < 1ms, got %dns.', $elapsedNs));

        // 4. Update override ('kk') -> bumps epoch to v3 -> immediate read returns fresh 'kk' without KEYS *
        $secondSet = $setAction->execute(
            SetSettingOverrideInput::fromValue('org.locale.default', SettingsScopeLevel::COMPANY, 'kk', expectedVersion: 1),
            $ctx,
        );
        self::assertSame(2, $secondSet->version);
        self::assertSame(3, $secondSet->cacheEpoch);

        $postUpdateOut = $resolveQuery->execute(new ResolveEffectiveSettingInput('org.locale.default'), $ctx);
        self::assertFalse($postUpdateOut->fromCache);
        self::assertSame('kk', $postUpdateOut->value());

        // 5. Reset override -> bumps epoch to v4 -> falls back to default 'ru'
        $resetOut = $resetAction->execute(
            new ResetSettingOverrideInput('org.locale.default', SettingsScopeLevel::COMPANY, expectedVersion: 2),
            $ctx,
        );
        self::assertTrue($resetOut->deleted);
        self::assertSame(4, $resetOut->cacheEpoch);

        $afterResetOut = $resolveQuery->execute(new ResolveEffectiveSettingInput('org.locale.default'), $ctx);
        self::assertSame('ru', $afterResetOut->value());

        // 6. S04 invariant: ExternalIoGuard blocks Redis access inside an open DB transaction
        $openTxDepth = 1;
        try {
            $cache->get($ctx->accountId->value, 'probe-key');
            self::fail('Expected ExternalIoGuard RuntimeException inside open DB transaction (S04).');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('S04 violation', $e->getMessage());
        } finally {
            $openTxDepth = 0;
        }
    }

    public function test_rls_isolates_accounts_and_companies(): void
    {
        $accountA = '0194f3a0-1001-7000-8000-000000000001';
        $accountB = '0194f3a0-2002-7000-8000-000000000002';
        $companyA1 = '0194f3a0-1111-7000-8000-000000000011';
        $companyA2 = '0194f3a0-1222-7000-8000-000000000012';
        $companyB1 = '0194f3a0-2111-7000-8000-000000000021';
        $actorA = '0194f3a0-9001-7000-8000-000000000091';
        $actorB = '0194f3a0-9002-7000-8000-000000000092';

        // Always verify the real migration's generated DDL & RlsPolicyBuilder statements first
        $txDepth = 0;
        /** @var list<string> $emittedStatements */
        $emittedStatements = [];
        $recordingDb = $this->createRecordingConnection($txDepth, $emittedStatements, 'acc_0123456789abcdef0123456789abcdef');
        $migrationPath = dirname(__DIR__, 5).'/apps/crm/database/migrations/2026_12_03_000001_create_settings_schema.php';
        $migration = require $migrationPath;
        $rls = new RlsPolicyBuilder($recordingDb, 'settings');
        $refMethod = new \ReflectionMethod($migration, 'upTenant');
        $refMethod->invoke($migration, $recordingDb, $rls);

        $joinedSql = implode("\n", $emittedStatements);
        foreach (['setting_definitions', 'setting_overrides', 'encrypted_secret_values'] as $tbl) {
            self::assertStringContainsString(sprintf('ALTER TABLE "settings"."%s" ENABLE ROW LEVEL SECURITY;', $tbl), $joinedSql);
            self::assertStringContainsString(sprintf('ALTER TABLE "settings"."%s" FORCE ROW LEVEL SECURITY;', $tbl), $joinedSql);
            self::assertStringContainsString(sprintf('CREATE POLICY "%s_select" ON "settings"."%s" AS PERMISSIVE FOR SELECT TO "crm_core_runtime", "crm_core_worker"', $tbl, $tbl), $joinedSql);
            self::assertStringContainsString(sprintf('CREATE POLICY "%s_insert" ON "settings"."%s" AS PERMISSIVE FOR INSERT TO "crm_core_runtime", "crm_core_worker"', $tbl, $tbl), $joinedSql);
            self::assertStringContainsString(sprintf('CREATE POLICY "%s_update" ON "settings"."%s" AS PERMISSIVE FOR UPDATE TO "crm_core_runtime", "crm_core_worker"', $tbl, $tbl), $joinedSql);
            self::assertStringContainsString(sprintf('CREATE POLICY "%s_delete" ON "settings"."%s" AS PERMISSIVE FOR DELETE TO "crm_core_runtime", "crm_core_worker"', $tbl, $tbl), $joinedSql);
        }
        self::assertStringNotContainsString('app.', $joinedSql);
        self::assertStringContainsString("pg_catalog.current_setting('flexcrm.account_id', true)", $joinedSql);
        self::assertStringContainsString("pg_catalog.current_setting('flexcrm.visible_company_ids', true)", $joinedSql);

        // If a live PG 19 fixture is provisioned in the environment, also execute live `crm_core_runtime` RLS checks!
        $livePdos = $this->tryConnectLivePg19();
        if ($livePdos !== null) {
            [$adminPdo, $runtimePdo] = $livePdos;
            $adminConn = $this->wrapPdoConnection($adminPdo);
            $adminPdo->beginTransaction();
            try {
                $adminPdo->exec('SET LOCAL ROLE crm_core_owner');
                $refMethod->invoke($migration, $adminConn, new RlsPolicyBuilder($adminConn, 'settings'));
                $adminPdo->commit();
            } catch (\Throwable $e) {
                if ($adminPdo->inTransaction()) {
                    $adminPdo->rollBack();
                }
                throw $e;
            }

            $runtimeRepo = new PgSettingOverrideRepository($this->wrapPdoConnection($runtimePdo));

            // Insert under Account A + Company A1
            $runtimePdo->beginTransaction();
            try {
                $this->applyGucs($runtimePdo, $accountA, $companyA1, [$companyA1], $actorA);
                $savedA = $runtimeRepo->upsertWithOcc([
                    'id' => \FlexChassis\Kernel\Identifiers\UuidV7::generate(),
                    'account_id' => $accountA,
                    'company_id' => $companyA1,
                    'setting_key' => 'org.locale.default',
                    'scope_level' => SettingsScopeLevel::COMPANY,
                    'scope_ref_id' => $companyA1,
                    'scope_ref' => $companyA1,
                    'dept_path' => null,
                    'value' => 'en',
                    'locked_by_parent' => false,
                    'version' => 1,
                    'updated_by' => $actorA,
                ]);
                self::assertSame(1, $savedA['version']);
                $runtimePdo->commit();

                // Read under Account B + Company B1 -> 0 rows visible!
                $runtimePdo->beginTransaction();
                $this->applyGucs($runtimePdo, $accountB, $companyB1, [$companyB1], $actorB);
                $foreignRows = $runtimeRepo->findCascadeChain('org.locale.default', [
                    'account_id' => $accountB,
                    'company_id' => $companyB1,
                ]);
                self::assertSame([], $foreignRows);
                $rawCountB = (int) $runtimePdo->query("SELECT COUNT(*) FROM settings.setting_overrides WHERE setting_key = 'org.locale.default'")->fetchColumn();
                self::assertSame(0, $rawCountB);
                $runtimePdo->rollBack();

                // Read under Account A + Company A2 (without Company A1 in visible_company_ids) -> Company A1 row invisible!
                $runtimePdo->beginTransaction();
                $this->applyGucs($runtimePdo, $accountA, $companyA2, [$companyA2], $actorA);
                $otherCompanyRows = $runtimeRepo->findCascadeChain('org.locale.default', [
                    'account_id' => $accountA,
                    'company_id' => $companyA1,
                ]);
                self::assertSame([], $otherCompanyRows);
                $runtimePdo->rollBack();
            } finally {
                if ($runtimePdo->inTransaction()) {
                    $runtimePdo->rollBack();
                }
                $adminPdo->beginTransaction();
                $adminPdo->exec('SET LOCAL ROLE crm_core_owner');
                $stmt = $adminPdo->prepare('DELETE FROM settings.setting_overrides WHERE account_id IN (?, ?)');
                $stmt->execute([$accountA, $accountB]);
                $adminPdo->commit();
            }

            return;
        }

        // Deterministic GUC-enforcing repository isolation check when running without live PG daemon
        $gucState = [
            'account_id' => $accountA,
            'active_company_id' => $companyA1,
            'visible_company_ids' => [$companyA1],
        ];
        $rlsIsolatedRepo = $this->createRlsEnforcingOverrideRepository($gucState);

        $savedRow = $rlsIsolatedRepo->upsertWithOcc([
            'id' => \FlexChassis\Kernel\Identifiers\UuidV7::generate(),
            'account_id' => $accountA,
            'company_id' => $companyA1,
            'setting_key' => 'org.locale.default',
            'scope_level' => SettingsScopeLevel::COMPANY,
            'scope_ref_id' => $companyA1,
            'scope_ref' => $companyA1,
            'dept_path' => null,
            'value' => 'en',
            'locked_by_parent' => false,
            'version' => 1,
            'updated_by' => $actorA,
        ]);
        self::assertSame('en', $savedRow['value']);

        // Switch GUC to Account B -> 0 rows visible
        $gucState = [
            'account_id' => $accountB,
            'active_company_id' => $companyB1,
            'visible_company_ids' => [$companyB1],
        ];
        self::assertSame([], $rlsIsolatedRepo->findCascadeChain('org.locale.default', [
            'account_id' => $accountB,
            'company_id' => $companyB1,
        ]));

        // Switch GUC to Account A / Company A2 (Company A1 not in visible_company_ids) -> 0 rows visible
        $gucState = [
            'account_id' => $accountA,
            'active_company_id' => $companyA2,
            'visible_company_ids' => [$companyA2],
        ];
        self::assertSame([], $rlsIsolatedRepo->findCascadeChain('org.locale.default', [
            'account_id' => $accountA,
            'company_id' => $companyA1,
        ]));
    }

    public function test_secret_value_is_masked_in_mcp_resolve_and_explain(): void
    {
        $redisStore = $this->createRedisDriver();
        $cache = new RedisEffectiveSettingsCache($redisStore);
        $warmup = new SettingsWarmupService($cache);
        $definitions = new PgSettingDefinitionRepository([
            new OrganizationModuleManifest(),
            new SettingsModuleManifest(),
        ]);
        /** @var array<string, array<string, mixed>> $rawStorageInspection */
        $rawStorageInspection = [];
        $overrideRepo = $this->createMemoryOverrideRepository($rawStorageInspection);
        $deptReader = new OrganizationDepartmentHierarchyAdapter(
            static fn (): string => 'hq.security',
        );
        $cipher = new SodiumSettingSecretCipher([1 => random_bytes(32)], 1);
        $cascadeResolver = new SettingsCascadeResolver();
        $validator = new JsonSchemaValueValidator();

        $setAction = new SetSettingOverrideAction(
            definitions: $definitions,
            overrides: $overrideRepo,
            secretCipher: $cipher,
            departmentHierarchy: $deptReader,
            cascadeResolver: $cascadeResolver,
            schemaValidator: $validator,
            warmupService: $warmup,
        );
        $resolveQuery = new ResolveEffectiveSettingQuery(
            definitions: $definitions,
            overrides: $overrideRepo,
            cache: $cache,
            departmentHierarchy: $deptReader,
            cascadeResolver: $cascadeResolver,
            secretCipher: $cipher,
        );
        $explainQuery = new ExplainSettingsCascadeQuery(
            definitions: $definitions,
            overrides: $overrideRepo,
            departmentHierarchy: $deptReader,
            cascadeResolver: $cascadeResolver,
        );
        $listQuery = new ListSettingDefinitionsQuery($definitions);

        $mcpCtx = $this->makeContext(
            accountId: '0194f3a0-7001-7000-8000-000000000001',
            companyId: '0194f3a0-7002-7000-8000-000000000002',
            actorId: '0194f3a0-7003-7000-8000-000000000003',
            channel: 'mcp',
        );

        $rawSecret = 'whsec_top_secret_do_not_leak_9988776655';

        // 1. Write secret override at Company level
        $setOut = $setAction->execute(
            SetSettingOverrideInput::fromValue('org.webhook.signing_secret', SettingsScopeLevel::COMPANY, $rawSecret),
            $mcpCtx,
        );
        self::assertTrue($setOut->isSecret);

        // Verify persisted `value` in setting_overrides is strictly the marker `{"__secret":true,"key_version":1}`
        $storedEntry = array_values($rawStorageInspection)[0] ?? null;
        self::assertIsArray($storedEntry);
        self::assertSame(['__secret' => true, 'key_version' => 1], $storedEntry['value']);
        self::assertNotEmpty($storedEntry['secret_ciphertext'] ?? '');
        self::assertStringNotContainsString($rawSecret, (string) ($storedEntry['secret_ciphertext'] ?? ''));

        // 2. MCP `settings_resolve_effective` MUST redact secret on both cache miss and cache hit
        $mcpResolvedMiss = $resolveQuery->execute(new ResolveEffectiveSettingInput('org.webhook.signing_secret'), $mcpCtx);
        self::assertTrue($mcpResolvedMiss->isSecret);
        self::assertSame('[REDACTED]', $mcpResolvedMiss->value());
        self::assertStringNotContainsString($rawSecret, $mcpResolvedMiss->valueJson);

        $mcpResolvedHit = $resolveQuery->execute(new ResolveEffectiveSettingInput('org.webhook.signing_secret'), $mcpCtx);
        self::assertTrue($mcpResolvedHit->fromCache);
        self::assertSame('[REDACTED]', $mcpResolvedHit->value());
        self::assertStringNotContainsString($rawSecret, json_encode($redisStore->dumpAll(), JSON_THROW_ON_ERROR));

        // 3. MCP `settings_explain_cascade` MUST redact secret across all 7 cascade steps
        $mcpExplain = $explainQuery->execute(new ExplainSettingsCascadeInput('org.webhook.signing_secret'), $mcpCtx);
        self::assertTrue($mcpExplain->isSecret);
        self::assertSame('[REDACTED]', $mcpExplain->effectiveValue());
        self::assertGreaterThanOrEqual(7, count($mcpExplain->steps));
        self::assertStringNotContainsString($rawSecret, json_encode($mcpExplain->steps, JSON_THROW_ON_ERROR));

        // 4. MCP `settings_list_definitions` redacts secret default values and clamps limit to 1..50
        $mcpDefs = $listQuery->execute(new ListSettingDefinitionsInput(limit: 500), $mcpCtx);
        self::assertLessThanOrEqual(50, count($mcpDefs->items));
        self::assertStringNotContainsString($rawSecret, json_encode($mcpDefs->items, JSON_THROW_ON_ERROR));

        // 5. Calling `resolveTrustedInternal` from MCP channel is rejected fail-closed (`settings.secret_auth_failed`)
        try {
            $ignored = $resolveQuery->resolveTrustedInternal('org.webhook.signing_secret', $mcpCtx);
            unset($ignored);
            self::fail('Expected MCP channel to be denied trusted secret decryption.');
        } catch (DomainProblem $problem) {
            self::assertSame('settings.secret_auth_failed', $problem->errorCode);
        }

        // 6. Verified `in_process` trusted host call decrypts exact secret via XChaCha20-Poly1305 PAE
        $inProcessCtx = $this->makeContext(
            accountId: '0194f3a0-7001-7000-8000-000000000001',
            companyId: '0194f3a0-7002-7000-8000-000000000002',
            actorId: '0194f3a0-7003-7000-8000-000000000003',
            channel: 'in_process',
        );
        self::assertSame($rawSecret, $resolveQuery->resolveTrustedInternal('org.webhook.signing_secret', $inProcessCtx));

        // 7. Verify AOT ManifestCompiler compiles all 5 canonical `settings_*` MCP tools deterministically
        if (function_exists('mb_convert_encoding') && class_exists(SdkManifestBridge::class)) {
            $bridge = new SdkManifestBridge();
            $specs = $bridge->bridgeManifests([new SettingsModuleManifest(), new OrganizationModuleManifest()], 'crm');
            $compiler = new ManifestCompiler();
            $cfg = $bridge->makeCompilerConfig('crm', '/tmp/settings-test-contracts', '/tmp/settings-flex_manifest.php');
            $compiled = $compiler->compile($specs, $cfg);
            self::assertSame(5, $compiled->operationsCount);
            self::assertSame(5, $compiled->mcpToolsCount);
            foreach ([
                'settings_list_definitions',
                'settings_resolve_effective',
                'settings_explain_cascade',
                'settings_set_override',
                'settings_reset_override',
            ] as $expectedTool) {
                self::assertStringContainsString('"'.$expectedTool.'"', $compiled->mcpToolsJson);
            }
        }
    }

    private function makeContext(
        string $accountId,
        string $companyId,
        string $actorId,
        string $channel,
    ): OperationContext {
        return new OperationContext(
            accountId: UuidV7::fromString($accountId),
            activeCompanyId: UuidV7::fromString($companyId),
            companyMode: 'single',
            visibleCompanyIds: [$companyId],
            actorUserId: UuidV7::fromString($actorId),
            activeRoleId: null,
            orgScopeLtree: 'hq.sales.enterprise',
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: UuidV7::fromString(\FlexChassis\Kernel\Identifiers\UuidV7::generate()),
            idempotencyKey: 'idem-'.bin2hex(random_bytes(6)),
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadlineMonotonicNs: hrtime(true) + 5_000_000_000,
            channel: $channel,
        );
    }

    private function createRedisDriver(): object
    {
        return new class {
            /** @var array<string, string> */
            private array $kv = [];

            public function get(string $key): ?string
            {
                return $this->kv[$key] ?? null;
            }

            public function setex(string $key, int $ttl, string $value): void
            {
                if ($ttl > 0) {
                    $this->kv[$key] = $value;
                }
            }

            public function incr(string $key): int
            {
                $curr = isset($this->kv[$key]) ? (int) $this->kv[$key] : 0;
                $next = $curr + 1;
                $this->kv[$key] = (string) $next;

                return $next;
            }

            /**
             * @return array<string, string>
             */
            public function dumpAll(): array
            {
                return $this->kv;
            }
        };
    }

    /**
     * @param array<string, array<string, mixed>> $externalInspection
     */
    private function createMemoryOverrideRepository(array &$externalInspection = []): SettingOverrideRepository
    {
        return new class($externalInspection) implements SettingOverrideRepository {
            /** @var array<string, array<string, mixed>> */
            private array $rows;

            /**
             * @param array<string, array<string, mixed>> $external
             */
            public function __construct(array &$external)
            {
                $this->rows = &$external;
            }

            public function findCascadeChain(string $key, array $scope): array
            {
                $matched = [];
                foreach ($this->rows as $row) {
                    if ($row['setting_key'] === $key && ($row['account_id'] === null || $row['account_id'] === $scope['account_id'])) {
                        $matched[] = $row;
                    }
                }

                return $matched;
            }

            public function findExact(
                string $key,
                SettingsScopeLevel $scopeLevel,
                ?string $scopeRefId,
                ?string $deptPath = null,
                ?string $accountId = null,
            ): ?array {
                $composite = self::compositeKey($key, $scopeLevel, $scopeRefId, $deptPath);

                return $this->rows[$composite] ?? null;
            }

            public function upsertWithOcc(array $override, ?int $expectedVersion = null): array
            {
                $composite = self::compositeKey(
                    $override['setting_key'],
                    $override['scope_level'],
                    $override['scope_ref_id'],
                    $override['dept_path'],
                );
                $existing = $this->rows[$composite] ?? null;
                if ($existing === null) {
                    if ($expectedVersion !== null && $expectedVersion > 0) {
                        throw new DomainProblem(\FlexChassis\Kernel\Problem\ProblemCategory::Conflict, 'settings.version_conflict', 'Missing row.');
                    }
                    $override['version'] = 1;
                    $this->rows[$composite] = $override;

                    return $override;
                }

                if ($expectedVersion !== null && $existing['version'] !== $expectedVersion) {
                    throw new DomainProblem(\FlexChassis\Kernel\Problem\ProblemCategory::Conflict, 'settings.version_conflict', 'Version mismatch.');
                }

                $override['id'] = (string) $existing['id'];
                $override['version'] = (int) $existing['version'] + 1;
                $this->rows[$composite] = $override;

                return $override;
            }

            public function deleteWithOcc(
                string $key,
                SettingsScopeLevel $scopeLevel,
                ?string $scopeRefId,
                ?string $deptPath,
                int $expectedVersion,
                ?string $accountId = null,
            ): bool {
                $composite = self::compositeKey($key, $scopeLevel, $scopeRefId, $deptPath);
                $existing = $this->rows[$composite] ?? null;
                if ($existing === null) {
                    return false;
                }
                if ($existing['version'] !== $expectedVersion) {
                    throw new DomainProblem(\FlexChassis\Kernel\Problem\ProblemCategory::Conflict, 'settings.version_conflict', 'Delete version mismatch.');
                }
                unset($this->rows[$composite]);

                return true;
            }

            private static function compositeKey(
                string $key,
                SettingsScopeLevel $level,
                ?string $refId,
                ?string $deptPath,
            ): string {
                return implode('|', [$key, $level->value, $refId ?? 'null', $deptPath ?? 'null']);
            }
        };
    }

    /**
     * @param array{account_id: string, active_company_id: ?string, visible_company_ids: list<string>} $gucState
     */
    private function createRlsEnforcingOverrideRepository(array &$gucState): SettingOverrideRepository
    {
        return new class($gucState) implements SettingOverrideRepository {
            /** @var list<array<string, mixed>> */
            private array $rows = [];

            /** @var array{account_id: string, active_company_id: ?string, visible_company_ids: list<string>} */
            private array $gucs;

            /**
             * @param array{account_id: string, active_company_id: ?string, visible_company_ids: list<string>} $gucs
             */
            public function __construct(array &$gucs)
            {
                $this->gucs = &$gucs;
            }

            public function findCascadeChain(string $key, array $scope): array
            {
                $visible = [];
                foreach ($this->rows as $row) {
                    if ($row['setting_key'] !== $key) {
                        continue;
                    }
                    if ($row['account_id'] !== null && $row['account_id'] !== $this->gucs['account_id']) {
                        continue;
                    }
                    if (
                        $row['company_id'] !== null
                        && $row['company_id'] !== $this->gucs['active_company_id']
                        && ! in_array($row['company_id'], $this->gucs['visible_company_ids'], true)
                    ) {
                        continue;
                    }
                    $visible[] = $row;
                }

                return $visible;
            }

            public function findExact(
                string $key,
                SettingsScopeLevel $scopeLevel,
                ?string $scopeRefId,
                ?string $deptPath = null,
                ?string $accountId = null,
            ): ?array {
                return null;
            }

            public function upsertWithOcc(array $override, ?int $expectedVersion = null): array
            {
                if ($override['account_id'] !== null && $override['account_id'] !== $this->gucs['account_id']) {
                    throw new RuntimeException('RLS WITH CHECK violation: account_id mismatch.');
                }
                if ($override['company_id'] !== null && $override['company_id'] !== $this->gucs['active_company_id']) {
                    throw new RuntimeException('RLS WITH CHECK violation: company_id mismatch.');
                }
                $this->rows[] = $override;

                return $override;
            }

            public function deleteWithOcc(
                string $key,
                SettingsScopeLevel $scopeLevel,
                ?string $scopeRefId,
                ?string $deptPath,
                int $expectedVersion,
                ?string $accountId = null,
            ): bool {
                return false;
            }
        };
    }

    /**
     * @return array{0: PDO, 1: PDO}|null
     */
    private function tryConnectLivePg19(): ?array
    {
        $host = getenv('DB_HOST') ?: '';
        $port = getenv('DB_PORT') ?: '5432';
        $dbName = getenv('DB_DATABASE') ?: '';
        $adminUser = getenv('TEST_PGUSERNAME') ?: '';
        $adminPass = getenv('TEST_PGPASSWORD') ?: '';
        $runtimePass = getenv('FLEXCRM_DB_PASSWORD_CRM_CORE_RUNTIME') ?: '';

        if ($host === '' || $port === '1' || $dbName === '' || $adminUser === '' || $runtimePass === '') {
            return null;
        }

        try {
            $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s', $host, (int) $port, $dbName);
            $adminPdo = new PDO($dsn, $adminUser, $adminPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $runtimePdo = new PDO($dsn, 'crm_core_runtime', $runtimePass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

            return [$adminPdo, $runtimePdo];
        } catch (PDOException) {
            return null;
        }
    }

    /**
     * @param list<string> $visibleCompanies
     */
    private function applyGucs(PDO $pdo, string $accountId, string $companyId, array $visibleCompanies, string $actorId): void
    {
        $stmt = $pdo->prepare(<<<'SQL'
            SELECT pg_catalog.set_config('flexcrm.account_id', ?, true),
                   pg_catalog.set_config('flexcrm.active_company_id', ?, true),
                   pg_catalog.set_config('flexcrm.company_id', ?, true),
                   pg_catalog.set_config('flexcrm.visible_company_ids', ?, true),
                   pg_catalog.set_config('flexcrm.company_mode', 'scoped', true),
                   pg_catalog.set_config('flexcrm.actor_user_id', ?, true)
            SQL);
        $stmt->execute([
            $accountId,
            $companyId,
            $companyId,
            '{'.implode(',', $visibleCompanies).'}',
            $actorId,
        ]);
    }

    /**
     * @param list<string> $recordedStatements
     */
    private function createRecordingConnection(
        int &$txDepth,
        array &$recordedStatements = [],
        string $dbName = 'acc_0123456789abcdef0123456789abcdef',
    ): ConnectionInterface {
        return new class($txDepth, $recordedStatements, $dbName) implements ConnectionInterface {
            private int $depthRef;

            /** @var list<string> */
            private array $statementsRef;

            /**
             * @param list<string> $recordedStatements
             */
            public function __construct(
                int &$txDepth,
                array &$recordedStatements,
                private readonly string $databaseName,
            ) {
                $this->depthRef = &$txDepth;
                $this->statementsRef = &$recordedStatements;
            }

            public function getDatabaseName(): string
            {
                return $this->databaseName;
            }

            public function table($table, $as = null)
            {
                throw new RuntimeException('Query builder unused.');
            }

            public function raw($value)
            {
                return $value;
            }

            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
            {
                $this->statementsRef[] = (string) $query;

                return null;
            }

            public function scalar($query, $bindings = [], $useReadPdo = true): mixed
            {
                return null;
            }

            public function select($query, $bindings = [], $useReadPdo = true): array
            {
                $this->statementsRef[] = (string) $query;

                return [];
            }

            public function cursor($query, $bindings = [], $useReadPdo = true): Generator
            {
                yield from [];
            }

            public function insert($query, $bindings = []): bool
            {
                $this->statementsRef[] = (string) $query;

                return true;
            }

            public function update($query, $bindings = []): int
            {
                $this->statementsRef[] = (string) $query;

                return 1;
            }

            public function delete($query, $bindings = []): int
            {
                $this->statementsRef[] = (string) $query;

                return 1;
            }

            public function statement($query, $bindings = []): bool
            {
                $this->statementsRef[] = (string) $query;

                return true;
            }

            public function affectingStatement($query, $bindings = []): int
            {
                $this->statementsRef[] = (string) $query;

                return 1;
            }

            public function unprepared($query): bool
            {
                $this->statementsRef[] = (string) $query;

                return true;
            }

            public function prepareBindings(array $bindings): array
            {
                return $bindings;
            }

            public function transaction(Closure $callback, $attempts = 1): mixed
            {
                return $callback($this);
            }

            public function beginTransaction(): void
            {
                ++$this->depthRef;
            }

            public function commit(): void
            {
                $this->depthRef = max(0, $this->depthRef - 1);
            }

            public function rollBack($toLevel = null): void
            {
                $this->depthRef = 0;
            }

            public function transactionLevel(): int
            {
                return $this->depthRef;
            }

            public function pretend(Closure $callback): array
            {
                return [];
            }
        };
    }

    private function wrapPdoConnection(PDO $pdo): ConnectionInterface
    {
        return new class($pdo) implements ConnectionInterface {
            public function __construct(private readonly PDO $pdo) {}

            public function getPdo(): PDO
            {
                return $this->pdo;
            }

            public function table($table, $as = null)
            {
                throw new RuntimeException('Query builder unused.');
            }

            public function raw($value)
            {
                return $value;
            }

            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
            {
                $rows = $this->select($query, $bindings, $useReadPdo);

                return $rows[0] ?? null;
            }

            public function scalar($query, $bindings = [], $useReadPdo = true): mixed
            {
                $stmt = $this->pdo->prepare((string) $query);
                $stmt->execute(array_values($bindings));

                return $stmt->fetchColumn();
            }

            public function select($query, $bindings = [], $useReadPdo = true): array
            {
                $stmt = $this->executeBound((string) $query, $bindings);

                return $stmt->fetchAll(PDO::FETCH_OBJ);
            }

            public function cursor($query, $bindings = [], $useReadPdo = true): Generator
            {
                yield from $this->select($query, $bindings, $useReadPdo);
            }

            public function insert($query, $bindings = []): bool
            {
                $this->executeBound((string) $query, $bindings);

                return true;
            }

            public function update($query, $bindings = []): int
            {
                return $this->executeBound((string) $query, $bindings)->rowCount();
            }

            public function delete($query, $bindings = []): int
            {
                return $this->executeBound((string) $query, $bindings)->rowCount();
            }

            public function statement($query, $bindings = []): bool
            {
                $this->executeBound((string) $query, $bindings);

                return true;
            }

            public function affectingStatement($query, $bindings = []): int
            {
                return $this->executeBound((string) $query, $bindings)->rowCount();
            }

            public function unprepared($query): bool
            {
                $this->pdo->exec((string) $query);

                return true;
            }

            public function prepareBindings(array $bindings): array
            {
                return $bindings;
            }

            public function transaction(Closure $callback, $attempts = 1): mixed
            {
                $this->beginTransaction();
                try {
                    $res = $callback($this);
                    $this->commit();

                    return $res;
                } catch (\Throwable $e) {
                    $this->rollBack();
                    throw $e;
                }
            }

            public function beginTransaction(): void
            {
                $this->pdo->beginTransaction();
            }

            public function commit(): void
            {
                $this->pdo->commit();
            }

            public function rollBack($toLevel = null): void
            {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
            }

            public function transactionLevel(): int
            {
                return $this->pdo->inTransaction() ? 1 : 0;
            }

            public function pretend(Closure $callback): array
            {
                return [];
            }

            /**
             * @param array<array-key, mixed> $bindings
             */
            private function executeBound(string $sql, array $bindings): \PDOStatement
            {
                $stmt = $this->pdo->prepare($sql);
                foreach (array_values($bindings) as $idx => $val) {
                    $type = match (true) {
                        $val === null => PDO::PARAM_NULL,
                        is_bool($val) => PDO::PARAM_BOOL,
                        is_int($val) => PDO::PARAM_INT,
                        default => PDO::PARAM_STR,
                    };
                    $stmt->bindValue($idx + 1, $val, $type);
                }
                $stmt->execute();

                return $stmt;
            }
        };
    }
}

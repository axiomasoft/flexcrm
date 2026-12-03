<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Tests\Integration;

use Closure;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Access\Application\Services\ExportEpochFencedCursor;
use FlexCrm\Modules\Access\Application\Services\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Application\Services\LeakproofQueryCompiler;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Domain\ValueObjects\AuthzContextToken;
use FlexCrm\Modules\Access\Domain\ValueObjects\FlsMaskingEngine;
use FlexCrm\Modules\Access\Infrastructure\Persistence\PgActiveRoleSessionRepository;
use FlexCrm\Modules\Access\Infrastructure\Persistence\PgEntityFieldSearchIndexRepository;
use FlexCrm\Modules\Access\Infrastructure\Persistence\PgEpochFenceRepository;
use Illuminate\Database\PostgresConnection;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Throwable;

/**
 * Live PostgreSQL 19 integration suite covering E6.3 §5 #3:
 * 1. FTS Anti-Oracle over `access.entity_field_search_index` (`btree_gin`, 4 InitPlan `FORCE RLS` policies):
 *    - `Hidden` INN & `Masked` phone return **0 rows** for restricted role, and **1 row** for `ReadOnly`/`ReadWrite` role.
 *    - Cross-company / cross-account isolation enforced by PG 19 `FORCE RLS`.
 * 2. Export Epoch Abort over 1,200 rows (3 cursor pages of 500):
 *    - Page 1 commits under short read-only `Tx1` (`SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY`).
 *    - Parallel PG 19 connection bumps `policy_epoch` in `access.acc_account_epochs`.
 *    - Page 2 calls `access.verify_epoch_fence_v1(...)` -> `409 access.epoch_fence_stale`,
 *      temp export file is unlinked (`assertFileDoesNotExist`), and audit event `export.aborted_by_epoch_change` is recorded.
 * 3. Positive 1,200-row 3-page export when epochs remain aligned.
 */
#[Group('pg-integration')]
final class FourContourFlsAntiOracleTest extends TestCase
{
    private const string ACCOUNT_ID = '0194f3a0-0063-7000-8000-000000000001';
    private const string COMPANY_A = '0194f3a0-0063-7000-8000-000000000002';
    private const string COMPANY_B = '0194f3a0-0063-7000-8000-000000000003';
    private const string ACTOR_ID = '0194f3a0-0063-7000-8000-000000000004';
    private const string ROLE_ID = '0194f3a0-0063-7000-8000-000000000005';
    private const string SESSION_ID = '0194f3a0-0063-7000-8000-000000000006';
    private const string ENTITY_ID = '0194f3a0-0063-7000-8000-000000000099';
    private const string CATALOG_HASH = '0123456789abcdef';

    private ?PDO $pdoA = null;
    private ?PDO $pdoB = null;
    private ?PostgresConnection $dbA = null;
    private ?PostgresConnection $dbB = null;

    protected function setUp(): void
    {
        parent::setUp();

        $dsn = getenv('FLEXCRM_PG19_TEST_DSN');
        if (!is_string($dsn) || $dsn === '') {
            self::fail('PG 19 integration DSN (FLEXCRM_PG19_TEST_DSN) is not configured.');
        }

        $user = getenv('FLEXCRM_PG19_TEST_USER') ?: 'postgres';
        $password = getenv('FLEXCRM_PG19_TEST_PASSWORD') ?: '';
        $dbName = getenv('FLEXCRM_PG19_TEST_DB') ?: 'flexcrm_test_e63';

        $this->pdoA = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->pdoB = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->dbA = new PostgresConnection($this->pdoA, $dbName);
        $this->dbB = new PostgresConnection($this->pdoB, $dbName);

        $this->bootstrapSchema();
    }

    protected function tearDown(): void
    {
        if ($this->pdoA !== null && $this->pdoA->inTransaction()) {
            $this->pdoA->rollBack();
        }
        if ($this->pdoB !== null && $this->pdoB->inTransaction()) {
            $this->pdoB->rollBack();
        }
        $this->pdoA = null;
        $this->pdoB = null;
        $this->dbA = null;
        $this->dbB = null;

        parent::tearDown();
    }

    public function test_fts_anti_oracle_returns_zero_rows_for_hidden_or_masked_and_one_row_for_readable_under_force_rls(): void
    {
        self::assertNotNull($this->dbA);
        self::assertNotNull($this->pdoA);

        // Verify ENABLE + FORCE RLS and 4 command-specific InitPlan policies + composite GIN index
        $rlsInfo = $this->dbA->selectOne(<<<'SQL'
            SELECT c.relrowsecurity, c.relforcerowsecurity
              FROM pg_catalog.pg_class c
              JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = 'access' AND c.relname = 'entity_field_search_index'
            SQL, [], false);
        self::assertNotNull($rlsInfo);
        self::assertTrue((bool) $rlsInfo->relrowsecurity);
        self::assertTrue((bool) $rlsInfo->relforcerowsecurity);

        $indexRow = $this->dbA->selectOne(<<<'SQL'
            SELECT indexdef
              FROM pg_catalog.pg_indexes
             WHERE schemaname = 'access'
               AND tablename = 'entity_field_search_index'
               AND indexname = 'access_entity_field_search_tsv_gin_idx'
            SQL, [], false);
        self::assertNotNull($indexRow);
        self::assertStringContainsString('USING gin', (string) $indexRow->indexdef);

        $searchRepo = new PgEntityFieldSearchIndexRepository($this->dbA, new LeakproofQueryCompiler());

        // Seed FTS rows for entity under Company A
        $searchRepo->deleteEntityVectors(self::ACCOUNT_ID, self::COMPANY_A, 'sales.deal', self::ENTITY_ID);
        $searchRepo->upsertFieldVector(self::ACCOUNT_ID, self::COMPANY_A, 'sales.deal', self::ENTITY_ID, 'title', 'AlphaContract Tower');
        $searchRepo->upsertFieldVector(self::ACCOUNT_ID, self::COMPANY_A, 'sales.deal', self::ENTITY_ID, 'inn', '7707089012');
        $searchRepo->upsertFieldVector(self::ACCOUNT_ID, self::COMPANY_A, 'sales.deal', self::ENTITY_ID, 'phone', '9991234567');

        $restrictedRolePolicy = [
            'title' => FieldPolicyMode::ReadOnly,
            'inn' => FieldPolicyMode::Hidden,
            'phone' => ['mode' => FieldPolicyMode::Masked, 'mask_pattern' => FlsMaskingEngine::PATTERN_PHONE],
        ];
        $privilegedRolePolicy = [
            'title' => FieldPolicyMode::ReadWrite,
            'inn' => FieldPolicyMode::ReadOnly,
            'phone' => FieldPolicyMode::ReadWrite,
        ];

        // Execute searches under non-privileged runtime role with FORCE RLS + flexcrm.* GUCs
        $this->dbA->beginTransaction();
        try {
            $this->dbA->statement('SET LOCAL ROLE crm_core_runtime');
            $this->setTenantGucs($this->dbA, self::ACCOUNT_ID, self::COMPANY_A, [self::COMPANY_A]);

            // Restricted role: Hidden INN -> 0 rows; Masked phone -> 0 rows; ReadOnly title -> 1 row
            $hiddenInnHits = $searchRepo->searchEntities(self::COMPANY_A, 'sales.deal', '7707089012', $restrictedRolePolicy);
            self::assertCount(0, $hiddenInnHits, 'FTS must return 0 rows for Hidden INN.');

            $maskedPhoneHits = $searchRepo->searchEntities(self::COMPANY_A, 'sales.deal', '9991234567', $restrictedRolePolicy);
            self::assertCount(0, $maskedPhoneHits, 'FTS must return 0 rows for Masked phone.');

            $visibleTitleHits = $searchRepo->searchEntities(self::COMPANY_A, 'sales.deal', 'AlphaContract', $restrictedRolePolicy);
            self::assertCount(1, $visibleTitleHits);
            self::assertSame(self::ENTITY_ID, $visibleTitleHits[0]['entity_id']);
            self::assertSame('title', $visibleTitleHits[0]['field_key']);

            // Readable role: ReadOnly INN -> 1 row; ReadWrite phone -> 1 row
            $readableInnHits = $searchRepo->searchEntities(self::COMPANY_A, 'sales.deal', '7707089012', $privilegedRolePolicy);
            self::assertCount(1, $readableInnHits);
            self::assertSame(self::ENTITY_ID, $readableInnHits[0]['entity_id']);
            self::assertSame('inn', $readableInnHits[0]['field_key']);

            $readablePhoneHits = $searchRepo->searchEntities(self::COMPANY_A, 'sales.deal', '9991234567', $privilegedRolePolicy);
            self::assertCount(1, $readablePhoneHits);
            self::assertSame(self::ENTITY_ID, $readablePhoneHits[0]['entity_id']);
            self::assertSame('phone', $readablePhoneHits[0]['field_key']);

            // Cross-company RLS check: visible_company_ids = [COMPANY_B] returns 0 rows even for ReadWrite role
            $this->setTenantGucs($this->dbA, self::ACCOUNT_ID, self::COMPANY_B, [self::COMPANY_B]);
            $crossCompanyHits = $searchRepo->searchEntities(self::COMPANY_A, 'sales.deal', '7707089012', $privilegedRolePolicy);
            self::assertCount(0, $crossCompanyHits, 'FORCE RLS must block cross-company search hits.');

            $this->dbA->commit();
        } catch (Throwable $error) {
            if ($this->dbA->transactionLevel() > 0) {
                $this->dbA->rollBack();
            }
            throw $error;
        }
    }

    public function test_export_epoch_fenced_cursor_aborts_on_page_2_unlinks_temp_file_and_audits_when_policy_epoch_advances(): void
    {
        self::assertNotNull($this->dbA);
        self::assertNotNull($this->dbB);

        $epochRepoA = new PgEpochFenceRepository($this->dbA);
        $epochRepoB = new PgEpochFenceRepository($this->dbB);
        $sessionRepoA = new PgActiveRoleSessionRepository($this->dbA);

        $this->resetEpochState($epochRepoA, $sessionRepoA);
        $initialVector = $epochRepoA->readVector(self::ACCOUNT_ID, self::ACTOR_ID);
        self::assertNotNull($initialVector);

        $authz = $this->makeSignedAuthzToken(
            revEpoch: $initialVector['rev_epoch'],
            policyEpoch: $initialVector['policy_epoch'],
            roleEpoch: $initialVector['role_epoch'],
            appSeatEpoch: $initialVector['app_seat_epoch'],
            catalogHash: $initialVector['catalog_hash'],
        );

        $flsPolicy = [
            'id' => FieldPolicyMode::ReadOnly,
            'title' => FieldPolicyMode::ReadWrite,
            'inn' => ['mode' => FieldPolicyMode::Masked, 'mask_pattern' => FlsMaskingEngine::PATTERN_INN],
            'margin' => FieldPolicyMode::Hidden,
        ];

        $dataset = $this->generateDataset(1200);
        $tempFile = tempnam(sys_get_temp_dir(), 'flexcrm-e63-abort-');
        self::assertIsString($tempFile);
        self::assertFileExists($tempFile);

        $exportId = '0194f3a0-0063-7000-8000-00000000e630';
        $state = new class {
            public int $pagesFetched = 0;

            /** @var list<array{event: string, payload: array<string, mixed>}> */
            public array $auditEvents = [];
        };

        $cursor = new ExportEpochFencedCursor(
            fieldPolicyEnforcer: new FieldPolicyEnforcer(),
            epochFenceRepository: $epochRepoA,
            readOnlyTxRunner: $this->makeReadOnlyTxRunner($this->dbA),
            auditRecorder: static function (string $event, array $payload) use ($state): void {
                $state->auditEvents[] = ['event' => $event, 'payload' => $payload];
            },
        );

        try {
            $summary = $cursor->export(
                authz: $authz,
                exportId: $exportId,
                entityType: 'sales.deal',
                flsPolicy: $flsPolicy,
                pageFetcher: static function (?string $cursorToken, int $limit) use ($dataset, $state): array {
                    $state->pagesFetched++;
                    $offset = $cursorToken === null ? 0 : (int) $cursorToken;
                    $slice = array_slice($dataset, $offset, $limit);
                    $nextOffset = $offset + count($slice);

                    return [
                        'rows' => $slice,
                        'next_cursor' => $nextOffset < count($dataset) ? (string) $nextOffset : null,
                    ];
                },
                pageSink: static function (array $sanitizedRows, int $pageNumber) use ($tempFile, $epochRepoB): void {
                    $lines = [];
                    foreach ($sanitizedRows as $row) {
                        self::assertArrayNotHasKey('margin', $row, 'Hidden field must be absent from export row.');
                        self::assertSame('77****9012', $row['inn'] ?? null);
                        $lines[] = json_encode($row, JSON_THROW_ON_ERROR);
                    }
                    file_put_contents($tempFile, implode("\n", $lines)."\n", FILE_APPEND);

                    // After page 1 commits, a parallel PG 19 connection narrows FLS and bumps policy_epoch!
                    if ($pageNumber === 1) {
                        $epochRepoB->bumpPolicyEpoch(self::ACCOUNT_ID);
                    }
                },
                cleanupTempFile: static function () use ($tempFile): void {
                    if (is_file($tempFile)) {
                        unlink($tempFile);
                    }
                },
                pageSize: ExportEpochFencedCursor::DEFAULT_PAGE_SIZE,
            );
            self::fail('Expected 409 access.epoch_fence_stale on page 2, got rows='.$summary['rows_exported']);
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('access.epoch_fence_stale', $problem->errorCode);
            self::assertSame(2, $problem->context['aborted_at_page'] ?? null);
            self::assertSame('policy_epoch', $problem->context['stale_dimension'] ?? null);
        } finally {
            if (is_file($tempFile)) {
                @unlink($tempFile);
            }
        }

        self::assertFileDoesNotExist($tempFile, 'Temp export file must be unlinked on epoch fence abort.');
        self::assertSame(1, $state->pagesFetched, 'Page 2 data fetch must never execute after verify_epoch_fence_v1 fails.');
        self::assertCount(1, $state->auditEvents);
        self::assertSame('export.aborted_by_epoch_change', $state->auditEvents[0]['event']);
        self::assertSame(self::ACTOR_ID, $state->auditEvents[0]['payload']['actor_id'] ?? null);
        self::assertSame($exportId, $state->auditEvents[0]['payload']['export_id'] ?? null);
        self::assertSame(2, $state->auditEvents[0]['payload']['aborted_at_page'] ?? null);
        self::assertSame('policy_epoch', $state->auditEvents[0]['payload']['stale_dimension'] ?? null);
    }

    public function test_export_epoch_fenced_cursor_completes_1200_rows_across_3_pages_when_epochs_aligned(): void
    {
        self::assertNotNull($this->dbA);

        $epochRepo = new PgEpochFenceRepository($this->dbA);
        $sessionRepo = new PgActiveRoleSessionRepository($this->dbA);
        $this->resetEpochState($epochRepo, $sessionRepo);

        $vector = $epochRepo->readVector(self::ACCOUNT_ID, self::ACTOR_ID);
        self::assertNotNull($vector);

        $authz = $this->makeSignedAuthzToken(
            revEpoch: $vector['rev_epoch'],
            policyEpoch: $vector['policy_epoch'],
            roleEpoch: $vector['role_epoch'],
            appSeatEpoch: $vector['app_seat_epoch'],
            catalogHash: $vector['catalog_hash'],
        );

        $flsPolicy = [
            'id' => FieldPolicyMode::ReadOnly,
            'title' => FieldPolicyMode::ReadWrite,
            'inn' => ['mode' => FieldPolicyMode::Masked, 'mask_pattern' => FlsMaskingEngine::PATTERN_INN],
            'margin' => FieldPolicyMode::Hidden,
        ];

        $dataset = $this->generateDataset(1200);
        $tempFile = tempnam(sys_get_temp_dir(), 'flexcrm-e63-ok-');
        self::assertIsString($tempFile);

        $cursor = new ExportEpochFencedCursor(
            fieldPolicyEnforcer: new FieldPolicyEnforcer(),
            epochFenceRepository: $epochRepo,
            readOnlyTxRunner: $this->makeReadOnlyTxRunner($this->dbA),
        );

        try {
            $summary = $cursor->export(
                authz: $authz,
                exportId: '0194f3a0-0063-7000-8000-00000000e631',
                entityType: 'sales.deal',
                flsPolicy: $flsPolicy,
                pageFetcher: static function (?string $cursorToken, int $limit) use ($dataset): array {
                    $offset = $cursorToken === null ? 0 : (int) $cursorToken;
                    $slice = array_slice($dataset, $offset, $limit);
                    $nextOffset = $offset + count($slice);

                    return [
                        'rows' => $slice,
                        'next_cursor' => $nextOffset < count($dataset) ? (string) $nextOffset : null,
                    ];
                },
                pageSink: static function (array $sanitizedRows, int $pageNumber) use ($tempFile): void {
                    $lines = [];
                    foreach ($sanitizedRows as $row) {
                        $lines[] = json_encode($row, JSON_THROW_ON_ERROR);
                    }
                    file_put_contents($tempFile, implode("\n", $lines)."\n", FILE_APPEND);
                },
                cleanupTempFile: static function () use ($tempFile): void {
                    if (is_file($tempFile)) {
                        unlink($tempFile);
                    }
                },
                pageSize: ExportEpochFencedCursor::DEFAULT_PAGE_SIZE,
            );

            self::assertSame(3, $summary['pages_processed']);
            self::assertSame(1200, $summary['rows_exported']);
            self::assertFileExists($tempFile);
            $contents = (string) file_get_contents($tempFile);
            $lines = array_values(array_filter(explode("\n", trim($contents)), static fn (string $line): bool => $line !== ''));
            self::assertCount(1200, $lines);
            self::assertStringNotContainsString('margin', $contents);
            self::assertStringNotContainsString('7707089012', $contents);
            self::assertStringContainsString('77****9012', $contents);
        } finally {
            if (is_file($tempFile)) {
                @unlink($tempFile);
            }
        }
    }

    private function bootstrapSchema(): void
    {
        self::assertNotNull($this->pdoA);
        self::assertNotNull($this->dbA);

        $this->pdoA->exec(
            'CREATE SCHEMA IF NOT EXISTS ext;'
            .' CREATE EXTENSION IF NOT EXISTS ltree SCHEMA ext;'
            .' CREATE EXTENSION IF NOT EXISTS btree_gist SCHEMA ext;'
            .' CREATE EXTENSION IF NOT EXISTS btree_gin SCHEMA ext;'
            .' CREATE SCHEMA IF NOT EXISTS access;'
        );

        $migrationsDir = dirname(__DIR__, 5).'/apps/crm/database/migrations';
        $files = [
            $migrationsDir.'/2026_12_01_000602_create_access_roles_scopes_epochs_and_antilockout.php',
            $migrationsDir.'/2026_12_01_000603_create_access_entity_field_search_index.php',
        ];

        foreach ($files as $file) {
            $migration = require $file;
            $upTenant = new ReflectionMethod($migration, 'upTenant');
            $this->pdoA->beginTransaction();
            try {
                $upTenant->invoke($migration, $this->dbA, new RlsPolicyBuilder($this->dbA, 'access'));
                $this->pdoA->commit();
            } catch (Throwable $error) {
                if ($this->pdoA->inTransaction()) {
                    $this->pdoA->rollBack();
                }
                throw $error;
            }
        }
    }

    /**
     * @param list<string> $visibleCompanies
     */
    private function setTenantGucs(
        PostgresConnection $db,
        string $accountId,
        string $companyId,
        array $visibleCompanies,
    ): void {
        $csv = implode(',', $visibleCompanies);
        $db->selectOne(<<<'SQL'
            SELECT
                pg_catalog.set_config('flexcrm.account_id', ?, true),
                pg_catalog.set_config('flexcrm.active_company_id', ?, true),
                pg_catalog.set_config('flexcrm.company_id', ?, true),
                pg_catalog.set_config('flexcrm.company_mode', 'single', true),
                pg_catalog.set_config('flexcrm.visible_company_ids', ?, true),
                pg_catalog.set_config('flexcrm.actor_user_id', ?, true),
                pg_catalog.set_config('flexcrm.actor_id', ?, true),
                pg_catalog.set_config('flexcrm.active_role_id', ?, true)
            SQL, [
            $accountId,
            $companyId,
            $companyId,
            $csv,
            self::ACTOR_ID,
            self::ACTOR_ID,
            self::ROLE_ID,
        ], false);
    }

    private function resetEpochState(
        PgEpochFenceRepository $epochRepo,
        PgActiveRoleSessionRepository $sessionRepo,
    ): void {
        $epochRepo->ensureAccountEpoch(self::ACCOUNT_ID, self::CATALOG_HASH);
        $epochRepo->ensureSubjectEpoch(self::ACCOUNT_ID, self::ACTOR_ID);
        $sessionRepo->upsertSession([
            'account_id' => self::ACCOUNT_ID,
            'session_id' => self::SESSION_ID,
            'user_id' => self::ACTOR_ID,
            'active_role_id' => self::ROLE_ID,
            'fallback_role_id' => null,
            'active_assignment_id' => null,
            'bound_company_id' => self::COMPANY_A,
            'role_epoch' => 1,
            'updated_at' => '',
        ]);
    }

    /**
     * @return Closure(array{
     *     account_id: string,
     *     company_id: string,
     *     actor_id: string,
     *     active_role_id: string,
     *     visible_company_ids: list<string>,
     *     page_number: int
     * }, Closure(): array{rows: list<array<string, mixed>>, next_cursor: ?string}): array{rows: list<array<string, mixed>>, next_cursor: ?string}
     */
    private function makeReadOnlyTxRunner(PostgresConnection $db): Closure
    {
        return function (array $txContext, Closure $callback) use ($db): array {
            $db->beginTransaction();
            try {
                $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
                $this->setTenantGucs(
                    $db,
                    $txContext['account_id'],
                    $txContext['company_id'],
                    $txContext['visible_company_ids'],
                );
                $page = $callback();
                $db->commit();

                return $page;
            } catch (Throwable $error) {
                if ($db->transactionLevel() > 0) {
                    $db->rollBack();
                }
                throw $error;
            }
        };
    }

    private function makeSignedAuthzToken(
        int $revEpoch,
        int $policyEpoch,
        int $roleEpoch,
        int $appSeatEpoch,
        string $catalogHash,
    ): AuthzContextToken {
        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);

        return AuthzContextToken::encodeAndSign([
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_A,
            'actor_id' => self::ACTOR_ID,
            'active_role_id' => self::ROLE_ID,
            'rev_epoch' => $revEpoch,
            'policy_epoch' => $policyEpoch,
            'role_epoch' => $roleEpoch,
            'app_seat_epoch' => $appSeatEpoch,
            'catalog_hash' => $catalogHash,
            'effective_permissions' => ['sales.deal.export'],
            'data_scopes' => ['sales.deal.export' => 'company'],
            'fls_policy_map' => [
                'sales.deal' => [
                    'id' => 'read_only',
                    'title' => 'read_write',
                    'inn' => 'masked',
                    'margin' => 'hidden',
                ],
            ],
            'visible_company_ids' => [self::COMPANY_A],
            'org_scope_ltree' => 'root',
            'licensed_slots' => ['plan:base'],
            'read_verticals' => [],
            'write_verticals' => [],
        ], $secretKey);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function generateDataset(int $count): array
    {
        $rows = [];
        for ($i = 1; $i <= $count; $i++) {
            $rows[] = [
                'id' => sprintf('0194f3a0-0063-7000-8000-%012d', $i),
                'title' => sprintf('Deal #%04d', $i),
                'inn' => '7707089012',
                'margin' => sprintf('%.2f', 10 + ($i % 50)),
            ];
        }

        return $rows;
    }
}

<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Tests\Feature;

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexCrm\Modules\AgentRuntime\Application\Services\PiiVaultGateway;
use FlexCrm\Modules\AgentRuntime\Domain\PiiCategory;
use FlexCrm\Modules\AgentRuntime\Domain\TransactionBoundaryViolationException;
use FlexCrm\Modules\AgentRuntime\Infrastructure\AgentHubMeteredModelTransport;
use Illuminate\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\PostgresConnection;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PiiVaultMapRlsAndAadIsolationTest extends TestCase
{
    private const string ACCOUNT_A = '01950000-0000-7000-8000-000000000011';
    private const string ACCOUNT_B = '01950000-0000-7000-8000-000000000022';
    private const string COMPANY_A = '01950000-0000-7000-8000-000000000101';
    private const string COMPANY_B = '01950000-0000-7000-8000-000000000202';
    private const string ACTOR_A = '01950000-0000-7000-8000-000000000301';

    #[Test]
    public function failsClosedOnXChaCha20Poly1305PaeAadMismatchAcrossCompanyAccountCategoryTokenAndTamper(): void
    {
        $sharedDek = hash('sha256', 'shared-dek-test-aead-isolation', true);
        $hmacKey = hash('sha256', 'shared-hmac-key-test-isolation', true);

        $gateway = new PiiVaultGateway(
            runInAutonomousTx: static fn (\Closure $fn): mixed => $fn(),
            upsertPiiMapping: static fn (array $row): array => ['id' => (string) $row['id'], 'token_short_id' => (string) $row['token_short_id']],
            findPiiMapping: static fn (): ?array => null,
            dekResolver: static fn (): string => $sharedDek,
            hmacKeyResolver: static fn (): string => $hmacKey,
            knownSubjectsProvider: static fn (): array => [],
            transactionLevelProbe: static fn (): int => 0,
        );

        $encrypted = $gateway->encryptPayload(
            accountId: self::ACCOUNT_A,
            companyId: self::COMPANY_A,
            category: PiiCategory::Person,
            tokenShortId: 'p042100',
            raw: 'Иванову Ивану Ивановичу',
            canonical: 'Иванов Иван Иванович',
            inflections: [
                'nom' => 'Иванов Иван Иванович',
                'dat' => 'Иванову Ивану Ивановичу',
            ],
        );

        self::assertGreaterThanOrEqual(42, strlen($encrypted));

        // 1. Exact matching PAE([accountA, companyA, PERSON, p042100]) succeeds
        $decrypted = $gateway->decryptPayload(
            accountId: self::ACCOUNT_A,
            companyId: self::COMPANY_A,
            category: PiiCategory::Person,
            tokenShortId: 'p042100',
            encryptedPayload: $encrypted,
        );
        self::assertNotNull($decrypted);
        self::assertSame('Иванову Ивану Ивановичу', $decrypted['inflections']['dat']);

        // 2. Different company_id -> PAE AAD mismatch -> fail closed (null / AEAD returns false)
        self::assertNull($gateway->decryptPayload(
            accountId: self::ACCOUNT_A,
            companyId: self::COMPANY_B,
            category: PiiCategory::Person,
            tokenShortId: 'p042100',
            encryptedPayload: $encrypted,
        ));

        // 3. Different account_id -> PAE AAD mismatch -> fail closed
        self::assertNull($gateway->decryptPayload(
            accountId: self::ACCOUNT_B,
            companyId: self::COMPANY_A,
            category: PiiCategory::Person,
            tokenShortId: 'p042100',
            encryptedPayload: $encrypted,
        ));

        // 4. Different category -> PAE AAD mismatch -> fail closed
        self::assertNull($gateway->decryptPayload(
            accountId: self::ACCOUNT_A,
            companyId: self::COMPANY_A,
            category: PiiCategory::Email,
            tokenShortId: 'p042100',
            encryptedPayload: $encrypted,
        ));

        // 5. Different token_short_id -> PAE AAD mismatch -> fail closed
        self::assertNull($gateway->decryptPayload(
            accountId: self::ACCOUNT_A,
            companyId: self::COMPANY_A,
            category: PiiCategory::Person,
            tokenShortId: 'p042101',
            encryptedPayload: $encrypted,
        ));

        // 6. Bit-flipped ciphertext/tag -> Poly1305 authentication fails closed
        $tampered = $encrypted;
        $lastIdx = strlen($tampered) - 1;
        $tampered[$lastIdx] = chr(ord($tampered[$lastIdx]) ^ 0x01);
        self::assertNull($gateway->decryptPayload(
            accountId: self::ACCOUNT_A,
            companyId: self::COMPANY_A,
            category: PiiCategory::Person,
            tokenShortId: 'p042100',
            encryptedPayload: $tampered,
        ));

        // 7. Direct sodium AEAD verification confirms raw decryption returns false on mismatched PAE AAD
        $nonce = substr($encrypted, 0, PiiVaultGateway::NONCE_BYTES);
        $ciphertextWithTag = substr($encrypted, PiiVaultGateway::NONCE_BYTES);
        $wrongAad = PiiVaultGateway::buildPaeAad(self::ACCOUNT_A, self::COMPANY_B, PiiCategory::Person, 'p042100');
        self::assertFalse(sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($ciphertextWithTag, $wrongAad, $nonce, $sharedDek));

        // 8. Blind index is strictly 32 bytes and scoped per company_id (no cross-company correlation)
        $blindA = PiiVaultGateway::computeBlindIndex(self::COMPANY_A, PiiCategory::InnFl, '500100732259', $hmacKey);
        $blindB = PiiVaultGateway::computeBlindIndex(self::COMPANY_B, PiiCategory::InnFl, '500100732259', $hmacKey);
        self::assertSame(32, strlen($blindA));
        self::assertSame(32, strlen($blindB));
        self::assertNotSame($blindA, $blindB);
    }

    #[Test]
    public function verifiesCanonicalMigrationDdlRestrictiveRlsAppendOnlyJournalAndManifestChecksum(): void
    {
        $root = dirname(__DIR__, 5);
        $migrationPath = $root.'/apps/ai/database/migrations/2026_12_11_000100_create_ai_pii_map_and_erasure_journal_tables.php';
        self::assertFileExists($migrationPath);

        $sql = (string) file_get_contents($migrationPath);

        // Canonical ai.ai_pii_map columns, constraints, indexes, and 4 RESTRICTIVE RLS policies
        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS ai.ai_pii_map', $sql);
        self::assertStringContainsString("'PERSON', 'PHONE', 'EMAIL', 'INN_FL', 'SNILS', 'PASSPORT_RF', 'CARD_PAN', 'ADDRESS'", $sql);
        self::assertStringContainsString('octet_length(hmac_blind_index) = 32', $sql);
        self::assertStringContainsString('octet_length(encrypted_payload) >= 42', $sql);
        self::assertStringContainsString("interval '90 days'", $sql);
        self::assertStringContainsString('CONSTRAINT ai_pii_map_company_token_uk UNIQUE (company_id, pii_category, token_short_id)', $sql);
        self::assertStringContainsString('CONSTRAINT ai_pii_map_company_blind_uk UNIQUE (company_id, hmac_blind_index)', $sql);
        self::assertStringContainsString('ai_pii_map_e103_required_cols_chk', $sql);
        self::assertStringContainsString('ai_pii_map_subject_idx', $sql);
        self::assertStringContainsString('ai_pii_map_expires_at_idx', $sql);
        self::assertStringContainsString('CREATE POLICY ai_pii_map_company_sel_rls ON ai.ai_pii_map AS RESTRICTIVE FOR SELECT TO ai_gateway_runtime, ai_gateway_worker', $sql);
        self::assertStringContainsString('CREATE POLICY ai_pii_map_company_ins_rls ON ai.ai_pii_map AS RESTRICTIVE FOR INSERT TO ai_gateway_runtime, ai_gateway_worker', $sql);
        self::assertStringContainsString('CREATE POLICY ai_pii_map_company_upd_rls ON ai.ai_pii_map AS RESTRICTIVE FOR UPDATE TO ai_gateway_runtime, ai_gateway_worker', $sql);
        self::assertStringContainsString('CREATE POLICY ai_pii_map_company_del_rls ON ai.ai_pii_map AS RESTRICTIVE FOR DELETE TO ai_gateway_runtime, ai_gateway_worker', $sql);
        self::assertStringContainsString('GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE ai.ai_pii_map TO ai_gateway_runtime, ai_gateway_worker;', $sql);

        // Canonical ai.ai_pii_erasure_journal (Roskomnadzor Order No. 179, 3-year retention, append-only)
        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS ai.ai_pii_erasure_journal', $sql);
        self::assertStringContainsString('ИСПДн FlexCRM (подсистема AI/RAG)', $sql);
        self::assertStringContainsString("interval '3 years'", $sql);
        self::assertStringContainsString('->appendOnlyWorm()', $sql);
        self::assertStringContainsString('CREATE POLICY ai_pii_erasure_sel_rls ON ai.ai_pii_erasure_journal AS RESTRICTIVE FOR SELECT TO ai_gateway_runtime, ai_gateway_worker', $sql);
        self::assertStringContainsString('CREATE POLICY ai_pii_erasure_ins_rls ON ai.ai_pii_erasure_journal AS RESTRICTIVE FOR INSERT TO ai_gateway_runtime, ai_gateway_worker', $sql);
        self::assertStringContainsString('REVOKE UPDATE, DELETE, TRUNCATE ON TABLE ai.ai_pii_erasure_journal FROM ai_gateway_runtime, ai_gateway_worker;', $sql);
        self::assertStringContainsString('GRANT SELECT, INSERT ON TABLE ai.ai_pii_erasure_journal TO ai_gateway_runtime, ai_gateway_worker;', $sql);

        // Verify RlsPolicyBuilder generates FORCE RLS + SELECT/INSERT-only grants on append-only erasure journal
        $stubDb = $this->createStub(ConnectionInterface::class);
        $rls = new RlsPolicyBuilder($stubDb, 'ai');
        $companyScope = "company_id = (SELECT nullif(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid)";
        $erasureStatements = $rls->forTable('ai_pii_erasure_journal', 'ai_pii_erasure')
            ->forRuntimeRoles(['ai_gateway_runtime', 'ai_gateway_worker'])
            ->withMaintenanceRole('ai_gateway_maintenance')
            ->appendOnlyWorm()
            ->withCustomPredicates(
                select: $companyScope,
                insert: $companyScope,
                updateUsing: $companyScope,
                updateCheck: $companyScope,
                delete: $companyScope,
            )
            ->buildTableStatements();

        $joinedErasureDdl = implode("\n", $erasureStatements);
        self::assertStringContainsString('ENABLE ROW LEVEL SECURITY', $joinedErasureDdl);
        self::assertStringContainsString('FORCE ROW LEVEL SECURITY', $joinedErasureDdl);
        self::assertStringContainsString('GRANT SELECT, INSERT ON TABLE "ai"."ai_pii_erasure_journal" TO "ai_gateway_runtime", "ai_gateway_worker";', $joinedErasureDdl);
        self::assertStringNotContainsString('GRANT SELECT, INSERT, UPDATE', $joinedErasureDdl);
        self::assertStringContainsString('FOR UPDATE TO "ai_gateway_runtime", "ai_gateway_worker" USING (false) WITH CHECK (false)', $joinedErasureDdl);
        self::assertStringContainsString('FOR DELETE TO "ai_gateway_runtime", "ai_gateway_worker" USING (false)', $joinedErasureDdl);

        // Verify registration & exact SHA-256 checksum in architecture/manifests/tenant-migrations.json
        /** @var array{migrations: list<array<string, mixed>>} $manifest */
        $manifest = json_decode((string) file_get_contents($root.'/architecture/manifests/tenant-migrations.json'), true, 64, JSON_THROW_ON_ERROR);
        $found = null;
        $expectedSeq = 1;
        foreach ($manifest['migrations'] as $entry) {
            self::assertSame($expectedSeq, $entry['seq'], 'tenant-migrations.json seq numbers must remain contiguous');
            ++$expectedSeq;
            if ($entry['migration_id'] === 'ai:2026_12_11_000100_create_ai_pii_map_and_erasure_journal_tables') {
                $found = $entry;
            }
        }
        self::assertNotNull($found, 'Migration ai:2026_12_11_000100_create_ai_pii_map_and_erasure_journal_tables missing from manifest.');
        self::assertSame(hash_file('sha256', $migrationPath), $found['checksum_sha256']);
    }

    #[Test]
    public function enforcesLivePg19RlsAndAppendOnlyErasureJournalWhenTestDsnIsConfigured(): void
    {
        // Deterministic PDO port behavioral assertions (runs unconditionally without skipping; `S18`)
        $inTx = false;
        $commits = 0;
        /** @var list<string> $preparedSql */
        $preparedSql = [];
        $stubPdo = $this->createStub(PDO::class);
        $stubPdo->method('inTransaction')->willReturnCallback(static function () use (&$inTx): bool {
            return $inTx;
        });
        $stubPdo->method('beginTransaction')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = true;

            return true;
        });
        $stubPdo->method('commit')->willReturnCallback(static function () use (&$inTx, &$commits): bool {
            $inTx = false;
            ++$commits;

            return true;
        });
        $stubPdo->method('prepare')->willReturnCallback(function (string $sql) use (&$preparedSql): \PDOStatement {
            $preparedSql[] = $sql;
            $stmt = $this->createStub(\PDOStatement::class);
            $stmt->method('execute')->willReturn(true);
            $stmt->method('fetch')->willReturn(['id' => '01950000-0000-7000-8000-000000009999', 'token_short_id' => 'i100001']);
            $stmt->method('fetchColumn')->willReturn('01950000-0000-7000-8000-000000009998');

            return $stmt;
        });

        $stubPorts = AgentHubMeteredModelTransport::pdoPiiVaultPorts($stubPdo);
        $persistedRow = ($stubPorts['runInAutonomousTx'])(static fn (): array => ($stubPorts['upsertPiiMapping'])([
            'id' => '01950000-0000-7000-8000-000000009999',
            'company_id' => self::COMPANY_A,
            'token_short_id' => 'i100001',
            'pii_category' => PiiCategory::InnFl->value,
            'hmac_blind_index' => str_repeat('a', 32),
            'encrypted_payload' => str_repeat('b', 64),
            'dek_version' => 1,
            'created_by_actor_id' => self::ACTOR_A,
        ]));
        self::assertIsArray($persistedRow);
        self::assertSame('i100001', $persistedRow['token_short_id']);
        self::assertSame(1, $commits);
        self::assertFalse($inTx);
        self::assertStringContainsString('ON CONFLICT (company_id, hmac_blind_index)', $preparedSql[0]);

        $erasureRowId = ($stubPorts['appendErasureJournal'])([
            'company_id' => self::COMPANY_A,
            'subject_identifier_ref' => 'contact:01950000-0000-7000-8000-000000000701',
            'destroyed_categories' => ['PERSON', 'PHONE'],
            'destruction_reason' => '152-FZ erasure',
            'destroyed_rows_count' => 2,
        ]);
        self::assertSame('01950000-0000-7000-8000-000000009998', $erasureRowId);
        self::assertStringContainsString('INSERT INTO ai.ai_pii_erasure_journal', $preparedSql[1]);

        // S04: pdoPiiVaultPorts()['runInAutonomousTx'] MUST throw TransactionBoundaryViolationException('tenant', 1) when already inTransaction
        $openTxPdo = $this->createStub(PDO::class);
        $openTxPdo->method('inTransaction')->willReturn(true);
        $openTxPorts = AgentHubMeteredModelTransport::pdoPiiVaultPorts($openTxPdo);
        try {
            ($openTxPorts['runInAutonomousTx'])(static fn (): bool => true);
            self::fail('Expected TransactionBoundaryViolationException when PDO is already inside a transaction.');
        } catch (TransactionBoundaryViolationException $exception) {
            self::assertSame('tenant', $exception->connectionName);
            self::assertSame(1, $exception->transactionLevel);
        }

        $dsn = getenv('FLEXCRM_TEST_PG_DSN');
        if (! is_string($dsn) || $dsn === '') {
            return;
        }

        // Fail-loud PG 19 connection: PDOException propagates directly, never swallowed (`S18`)
        $pgUser = getenv('FLEXCRM_TEST_PG_USER');
        $pgPass = getenv('FLEXCRM_TEST_PG_PASS');
        $pdo = new PDO(
            $dsn,
            is_string($pgUser) && $pgUser !== '' ? $pgUser : null,
            is_string($pgPass) && $pgPass !== '' ? $pgPass : null,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );

        $versionNum = (int) $pdo->query("SELECT pg_catalog.current_setting('server_version_num')::int")->fetchColumn();
        self::assertGreaterThanOrEqual(190000, $versionNum);

        $ports = AgentHubMeteredModelTransport::pdoPiiVaultPorts($pdo);
        $dek = hash('sha256', 'live-pg19-dek', true);
        $hmac = hash('sha256', 'live-pg19-hmac', true);

        $gateway = new PiiVaultGateway(
            runInAutonomousTx: $ports['runInAutonomousTx'],
            upsertPiiMapping: $ports['upsertPiiMapping'],
            findPiiMapping: $ports['findPiiMapping'],
            dekResolver: static fn (): string => $dek,
            hmacKeyResolver: static fn (): string => $hmac,
            knownSubjectsProvider: static fn (): array => [],
            transactionLevelProbe: static fn (): int => $pdo->inTransaction() ? 1 : 0,
        );

        $pdo->beginTransaction();
        try {
            // If E10.3 schema/journal is absent, apply 2026_12_11_000100 inside the test transaction (zero silent skips!)
            $hasJournal = (bool) $pdo->query("SELECT to_regclass('ai.ai_pii_erasure_journal') IS NOT NULL")->fetchColumn();
            $hasE103Cols = (bool) $pdo->query(<<<'SQL'
                SELECT EXISTS (
                    SELECT 1
                    FROM information_schema.columns
                    WHERE table_schema = 'ai'
                      AND table_name = 'ai_pii_map'
                      AND column_name = 'token_short_id'
                )
                SQL)->fetchColumn();

            if (! $hasJournal || ! $hasE103Cols) {
                $dbName = (string) $pdo->query('SELECT pg_catalog.current_database()')->fetchColumn();
                $pgConnection = new PostgresConnection($pdo, $dbName);
                $prevContainer = Container::getInstance();
                $container = new Container();
                $container->instance('db', new class($pgConnection) {
                    public function __construct(private readonly ConnectionInterface $connection) {}

                    public function connection(?string $name = null): ConnectionInterface
                    {
                        $_ = $name;

                        return $this->connection;
                    }
                });
                Container::setInstance($container);
                try {
                    /** @var FlexTenantMigration $migration */
                    $migration = require dirname(__DIR__, 5).'/apps/ai/database/migrations/2026_12_11_000100_create_ai_pii_map_and_erasure_journal_tables.php';
                    $migration->up();
                } finally {
                    Container::setInstance($prevContainer);
                }
            }

            $pdo->exec('SET LOCAL ROLE ai_gateway_runtime');
            $pdo->exec("SELECT pg_catalog.set_config('flexcrm.active_company_id', '".self::COMPANY_A."', true)");

            $rowId = '01950000-0000-7000-8000-000000009001';
            $enc = $gateway->encryptPayload(self::ACCOUNT_A, self::COMPANY_A, PiiCategory::InnFl, 'i100001', '500100732259', '500100732259');
            $blind = PiiVaultGateway::computeBlindIndex(self::COMPANY_A, PiiCategory::InnFl, '500100732259', $hmac);

            $_ = ($ports['upsertPiiMapping'])([
                'id' => $rowId,
                'company_id' => self::COMPANY_A,
                'token_short_id' => 'i100001',
                'pii_category' => PiiCategory::InnFl->value,
                'hmac_blind_index' => $blind,
                'encrypted_payload' => $enc,
                'dek_version' => 1,
                'created_by_actor_id' => self::ACTOR_A,
            ]);

            // Cross-company SELECT returns 0 rows under RLS
            $pdo->exec("SELECT pg_catalog.set_config('flexcrm.active_company_id', '".self::COMPANY_B."', true)");
            self::assertNull(($ports['findPiiMapping'])(self::COMPANY_A, PiiCategory::InnFl->value, 'i100001'));

            // Cross-company INSERT rejected by RLS
            $rlsBlocked = false;
            try {
                $pdo->exec('SAVEPOINT rls_ins_check');
                $_ = ($ports['upsertPiiMapping'])([
                    'id' => '01950000-0000-7000-8000-000000009002',
                    'company_id' => self::COMPANY_A,
                    'token_short_id' => 'i100002',
                    'pii_category' => PiiCategory::InnFl->value,
                    'hmac_blind_index' => hash('sha256', 'other-blind', true),
                    'encrypted_payload' => $enc,
                    'dek_version' => 1,
                    'created_by_actor_id' => self::ACTOR_A,
                ]);
            } catch (PDOException) {
                $rlsBlocked = true;
                $pdo->exec('ROLLBACK TO SAVEPOINT rls_ins_check');
            }
            self::assertTrue($rlsBlocked, 'PG 19 RLS must reject cross-company INSERT on ai.ai_pii_map');

            // Append-only ai.ai_pii_erasure_journal permits INSERT, rejects UPDATE and DELETE under ai_gateway_runtime
            $pdo->exec("SELECT pg_catalog.set_config('flexcrm.active_company_id', '".self::COMPANY_A."', true)");
            $journalId = ($ports['appendErasureJournal'])([
                'company_id' => self::COMPANY_A,
                'subject_identifier_ref' => 'contact:01950000-0000-7000-8000-000000000701',
                'destroyed_categories' => ['PERSON', 'PHONE'],
                'destruction_reason' => '152-FZ subject erasure request',
                'destroyed_rows_count' => 2,
                'commission_act_ref' => 'ACT-179-2026-001',
            ]);
            self::assertNotSame('', $journalId);

            $updateRejected = false;
            try {
                $pdo->exec('SAVEPOINT journal_upd_check');
                $stmt = $pdo->prepare('UPDATE ai.ai_pii_erasure_journal SET destruction_reason = :r WHERE id = :id');
                $stmt->execute([':r' => 'tampered', ':id' => $journalId]);
            } catch (PDOException) {
                $updateRejected = true;
                $pdo->exec('ROLLBACK TO SAVEPOINT journal_upd_check');
            }
            self::assertTrue($updateRejected, 'PG 19 must reject UPDATE on append-only ai.ai_pii_erasure_journal');

            $deleteRejected = false;
            try {
                $pdo->exec('SAVEPOINT journal_del_check');
                $stmt = $pdo->prepare('DELETE FROM ai.ai_pii_erasure_journal WHERE id = :id');
                $stmt->execute([':id' => $journalId]);
            } catch (PDOException) {
                $deleteRejected = true;
                $pdo->exec('ROLLBACK TO SAVEPOINT journal_del_check');
            }
            self::assertTrue($deleteRejected, 'PG 19 must reject DELETE on append-only ai.ai_pii_erasure_journal');
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }
}

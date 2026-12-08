<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Unit\Provisioning;

use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\StagingTenantCatalogInitializer;
use FlexCrm\Modules\Provisioning\Infrastructure\Templates\SchemaDigestCalculator;
use FlexCrm\Modules\Provisioning\Presentation\Console\BuildTemplateCommand;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class GoldenTemplateBuildAndRollbackTest extends TestCase
{
    public function test_direct_pg19_check_rejects_pgbouncer_and_non_pg19_without_port_hardcode(): void
    {
        $pgBouncerPdo = $this->fakeQueryPdo(['is_direct' => false, 'pg_major' => 19]);
        try {
            BuildTemplateCommand::assertDirectPg19Session($pgBouncerPdo);
            self::fail('Expected PgBouncer session rejection.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('pgbouncer.pool_mode', $e->getMessage());
        }

        $pg18Pdo = $this->fakeQueryPdo(['is_direct' => true, 'pg_major' => 18]);
        try {
            BuildTemplateCommand::assertDirectPg19Session($pg18Pdo);
            self::fail('Expected PG 18 session rejection.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('PostgreSQL 19', $e->getMessage());
        }

        $directPg19Pdo = $this->fakeQueryPdo(['is_direct' => true, 'pg_major' => 19]);
        BuildTemplateCommand::assertDirectPg19Session($directPg19Pdo);
        $this->addToAssertionCount(1);
    }

    public function test_schema_digest_calculator_signs_and_verifies_ed25519_and_detects_tampering(): void
    {
        $kp = sodium_crypto_sign_keypair();
        $pubB64 = rtrim(strtr(base64_encode(sodium_crypto_sign_publickey($kp)), '+/', '-_'), '=');
        $secB64 = rtrim(strtr(base64_encode(sodium_crypto_sign_secretkey($kp)), '+/', '-_'), '=');

        $rows = [
            ['surface' => 'relation', 'entry' => '["meta","schema_migrations","r","crm_core_owner",true,true,null,null,null]'],
            ['surface' => 'relation', 'entry' => '["public","tenant_binding","r","crm_core_owner",false,false,null,null,null]'],
        ];
        $pdo = new class($rows) extends PDO {
            /** @param list<array<string, string>> $rows */
            public function __construct(private readonly array $rows) {}

            public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
            {
                return new class($this->rows) extends PDOStatement {
                    /** @param list<array<string, string>> $rows */
                    public function __construct(private readonly array $rows) {}

                    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
                    {
                        return $this->rows;
                    }
                };
            }
        };

        $dsn = getenv('FLEXCRM_TEST_PG_DSN');
        if (is_string($dsn) && $dsn !== '') {
            $pdo = new PDO($dsn, getenv('FLEXCRM_TEST_PG_USER') ?: null, getenv('FLEXCRM_TEST_PG_PASSWORD') ?: null);
            self::assertSame(19, intdiv((int) $pdo->query('SHOW server_version_num')->fetchColumn(), 10000));
        }

        $calc = new SchemaDigestCalculator();
        $signed = $calc->computeAndSign(
            pdo: $pdo,
            signingKey: ['key_id' => 'k-test', 'secret_key_base64url' => $secB64],
            writeToBinding: false,
        );

        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $signed['schema_digest']);
        self::assertSame($signed['schema_digest'], $calc->computeDigestHex($pdo));
        self::assertSame('k-test', $signed['signing_kid']);
        self::assertTrue($calc->verifySignature($signed['schema_digest'], $signed['signature'], $pubB64));
        self::assertFalse($calc->verifySignature(str_repeat('a', 64), $signed['signature'], $pubB64));
    }

    public function test_postgres_signs_and_binds_the_runtime_marker_without_making_its_projections_writable(): void
    {
        $dsn = getenv('FLEXCRM_TEST_PG_DSN');
        if (!is_string($dsn) || $dsn === '' || getenv('APP_ENV') !== 'testing') {
            self::markTestSkipped('Requires the PostgreSQL 19 test DSN and fixed test cluster roles.');
        }
        $pdo = new PDO($dsn, getenv('FLEXCRM_TEST_PG_USER') ?: null, getenv('FLEXCRM_TEST_PG_PASSWORD') ?: null);
        self::assertSame(19, intdiv((int) $pdo->query('SHOW server_version_num')->fetchColumn(), 10000));
        $pdo->beginTransaction();
        try {
            $original = [
                'protocol' => 'tenant.binding/1', 'owner_id' => 'tenant-postgres', 'resource_ref' => 'template:template_flexcrm_v31',
                'incarnation' => '0195a1b2-c3d4-7e8f-9012-3456789abcde', 'recovery_generation' => str_repeat('1', 32),
            ];
            StagingTenantCatalogInitializer::createBinding($pdo, $original, signed: true);
            $projections = $pdo->query("SELECT attname FROM pg_attribute WHERE attrelid = 'public.tenant_binding'::regclass
                AND attgenerated = 's' ORDER BY attname")->fetchAll(PDO::FETCH_COLUMN);
            self::assertSame(['account_id', 'binding_id', 'plane_kind'], $projections);
            $keypair = sodium_crypto_sign_keypair();
            $encode = static fn (string $key): string => sodium_bin2base64($key, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
            $calc = new SchemaDigestCalculator();
            $signed = $calc->computeAndSign($pdo, [
                'key_id' => 'template-test', 'secret_key_base64url' => $encode(sodium_crypto_sign_secretkey($keypair)),
            ], $original['resource_ref'], 31);
            self::assertSame($signed['schema_digest'], $calc->computeDigestHex($pdo));
            self::assertSame($original['incarnation'], $pdo->query('SELECT incarnation FROM public.tenant_binding')->fetchColumn());
            $account = '0195a1b2-c3d4-7e8f-9012-3456789abcd0';
            $keys = [$signed['signing_kid'] => $encode(sodium_crypto_sign_publickey($keypair))];
            $previous = null;
            for ($attempt = 0; $attempt < 2; $attempt++) {
                $calc->verifyAndBindAccountClone($pdo, $account, $signed['schema_digest'], 31, $signed['signature'], $signed['signing_kid'], $keys);
                $row = $pdo->query('SELECT * FROM public.tenant_binding')->fetch(PDO::FETCH_ASSOC);
                self::assertSame(1, (int) $row['binding_id']);
                self::assertSame($account, $row['account_id']);
                self::assertSame('account:'.$account, $row['resource_ref']);
                self::assertSame('tenant_data', $row['plane_kind']);
                self::assertSame($signed['schema_digest'], $row['schema_digest']);
                self::assertNotSame($original['incarnation'], $row['incarnation']);
                self::assertNotSame($original['recovery_generation'], $row['recovery_generation']);
                if ($previous !== null) {
                    self::assertSame($previous, $row);
                }
                $previous = $row;
            }
            try {
                $calc->verifyAndBindAccountClone($pdo, $original['incarnation'], $signed['schema_digest'], 31, $signed['signature'], $signed['signing_kid'], $keys);
                self::fail('An account-bound clone was rebound to another account.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('does not carry the signed template binding', $exception->getMessage());
            }

            require_once dirname(__DIR__, 5).'/tools/db-verify/src/GrantsApplier.php';
            require_once dirname(__DIR__, 5).'/tools/db-verify/src/CatalogVerifier.php';
            $verify = static function () use ($pdo): array {
                $report = (new \FlexCrm\DbVerify\CatalogVerifier())->verify($pdo, 'account');

                return array_column($report['assertions'], 'violations', 'gate')['V3'];
            };
            self::assertNotContains('wrong_public_binding_shape', $verify());
            self::assertNotContains('invalid_tenant_binding_row_cardinality_or_values', $verify());
            $pdo->exec('ALTER TABLE public.tenant_binding ALTER COLUMN account_id DROP EXPRESSION');
            self::assertContains('wrong_public_binding_shape', $verify());
        } finally {
            $pdo->rollBack();
        }
    }

    public function test_verify_and_bind_account_clone_requires_trusted_key_and_valid_signature(): void
    {
        $kp = sodium_crypto_sign_keypair();
        $pubB64 = rtrim(strtr(base64_encode(sodium_crypto_sign_publickey($kp)), '+/', '-_'), '=');
        $secB64 = rtrim(strtr(base64_encode(sodium_crypto_sign_secretkey($kp)), '+/', '-_'), '=');

        $rows = [
            ['surface' => 'relation', 'entry' => '["meta","schema_migrations","r","crm_core_owner",true,true,null,null,null,["crm_core_maintenance=arwdm/crm_core_owner"]]'],
            ['surface' => 'function', 'entry' => '["meta","record_migration_applied_v1","CREATE FUNCTION ...",["search_path=pg_catalog, meta, pg_temp"],true,"crm_core_owner",null]'],
        ];
        $queries = [];
        $executedParams = [];
        $pdo = new class($rows, $queries, $executedParams) extends PDO {
            /**
             * @param  list<array<string, string>>  $rows
             * @param  list<string>  $queries
             * @param  list<array<int, mixed>>  $executedParams
             */
            public function __construct(
                private readonly array $rows,
                private array &$queries,
                private array &$executedParams,
            ) {}

            public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
            {
                $this->queries[] = $query;
                if (str_contains($query, 'current_setting')) {
                    return new class extends PDOStatement {
                        public function __construct() {}

                        public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
                        {
                            return [['search_path' => '"$user", public', 'timezone' => 'Europe/Moscow']];
                        }
                    };
                }
                if (str_contains($query, 'set_config')) {
                    return new class extends PDOStatement {
                        public function __construct() {}

                        public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
                        {
                            return [];
                        }
                    };
                }

                return new class($this->rows) extends PDOStatement {
                    /** @param list<array<string, string>> $rows */
                    public function __construct(private readonly array $rows) {}

                    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
                    {
                        return $this->rows;
                    }
                };
            }

            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                $this->queries[] = $query;

                return new class($this->executedParams) extends PDOStatement {
                    /** @param list<array<int, mixed>> $executedParams */
                    public function __construct(private array &$executedParams) {}

                    public function execute(?array $params = null): bool
                    {
                        $this->executedParams[] = $params ?? [];

                        return true;
                    }

                    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
                    {
                        return [];
                    }
                };
            }
        };

        $calc = new SchemaDigestCalculator();
        $signed = $calc->computeAndSign(
            pdo: $pdo,
            signingKey: ['key_id' => 'template-k1', 'secret_key_base64url' => $secB64],
            writeToBinding: false,
        );

        // Verify deparsing settings were pinned and restored, and SQL captures relacl + proowner.
        $joinedQueries = implode("\n", $queries);
        self::assertStringContainsString("set_config('search_path', 'pg_catalog', false)", $joinedQueries);
        self::assertStringContainsString("set_config('TimeZone', 'UTC', false)", $joinedQueries);
        self::assertStringContainsString('relacl', $joinedQueries);
        self::assertStringContainsString('pg_catalog.pg_get_userbyid(p.proowner)', $joinedQueries);

        $accountId = '0195a1b2-c3d4-7e8f-9012-3456789abcde';

        // Unknown signing_kid must fail closed before updating tenant_binding.
        try {
            $calc->verifyAndBindAccountClone(
                accountPdo: $pdo,
                accountId: $accountId,
                expectedSchemaDigest: $signed['schema_digest'],
                templateVersion: 1,
                signature: $signed['signature'],
                signingKid: 'unknown-kid',
                trustedPublicKeys: ['template-k1' => $pubB64],
            );
            self::fail('Expected unknown signing_kid rejection.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('No trusted Ed25519 public key', $e->getMessage());
        }

        // Invalid signature must fail closed before updating tenant_binding.
        try {
            $calc->verifyAndBindAccountClone(
                accountPdo: $pdo,
                accountId: $accountId,
                expectedSchemaDigest: $signed['schema_digest'],
                templateVersion: 1,
                signature: str_repeat('A', 86),
                signingKid: 'template-k1',
                trustedPublicKeys: ['template-k1' => $pubB64],
            );
            self::fail('Expected invalid Ed25519 signature rejection.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Invalid Ed25519 schema_digest signature', $e->getMessage());
        }

        // Valid trusted public key + signature + digest binds public.tenant_binding.
        $beforeCount = count($executedParams);
        $calc->verifyAndBindAccountClone(
            accountPdo: $pdo,
            accountId: $accountId,
            expectedSchemaDigest: $signed['schema_digest'],
            templateVersion: 1,
            signature: $signed['signature'],
            signingKid: 'template-k1',
            trustedPublicKeys: ['template-k1' => $pubB64],
        );
        self::assertGreaterThan($beforeCount, count($executedParams));
        $lastInsert = $executedParams[count($executedParams) - 1];
        self::assertSame($accountId, $lastInsert[0]);
        self::assertSame('account:'.$accountId, $lastInsert[1]);
        self::assertSame($signed['schema_digest'], $lastInsert[3]);
        self::assertSame($signed['signature'], $lastInsert[4]);
        self::assertSame('template-k1', $lastInsert[5]);
    }

    public function test_template_build_drops_unfinished_database_on_failure(): void
    {
        $executedSql = [];
        $dbaPdo = new class($executedSql) extends PDO {
            /** @param list<string> $log */
            public function __construct(private array &$log) {}

            public function inTransaction(): bool
            {
                return false;
            }

            public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
            {
                return new class extends PDOStatement {
                    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
                    {
                        return ['is_direct' => true, 'pg_major' => 19];
                    }
                };
            }

            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                $this->log[] = $query;

                return new class extends PDOStatement {
                    public function execute(?array $params = null): bool
                    {
                        return true;
                    }
                };
            }

            public function exec(string $statement): int|false
            {
                $this->log[] = $statement;

                return 0;
            }
        };

        $kp = sodium_crypto_sign_keypair();
        $secB64 = rtrim(strtr(base64_encode(sodium_crypto_sign_secretkey($kp)), '+/', '-_'), '=');

        try {
            BuildTemplateCommand::executeBuildPipeline(
                dbaPdo: $dbaPdo,
                controlPdo: $dbaPdo,
                roleConnector: static function (): PDO {
                    throw new RuntimeException('Simulated migration step failure.');
                },
                version: 99,
                manifest: [],
                workspaceRoot: dirname(__DIR__, 5),
                signingKey: ['key_id' => 'k1', 'secret_key_base64url' => $secB64],
            );
            self::fail('Expected simulated migration step failure.');
        } catch (RuntimeException $e) {
            self::assertSame('Simulated migration step failure.', $e->getMessage());
        }

        self::assertContains('CREATE DATABASE "template_flexcrm_v99" TEMPLATE template0 ENCODING \'UTF8\' STRATEGY WAL_LOG', $executedSql);
        self::assertContains('DROP DATABASE IF EXISTS "template_flexcrm_v99"', $executedSql);
        self::assertStringNotContainsString('INSERT INTO provisioning.golden_templates', implode("\n", $executedSql));
    }

    /** @param array<string, mixed> $row */
    private function fakeQueryPdo(array $row): PDO
    {
        return new class($row) extends PDO {
            /** @param array<string, mixed> $row */
            public function __construct(private readonly array $row) {}

            public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
            {
                return new class($this->row) extends PDOStatement {
                    /** @param array<string, mixed> $row */
                    public function __construct(private readonly array $row) {}

                    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
                    {
                        return $this->row;
                    }
                };
            }
        };
    }
}

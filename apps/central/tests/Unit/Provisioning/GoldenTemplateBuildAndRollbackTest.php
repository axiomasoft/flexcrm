<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Unit\Provisioning;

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

        $calc = new SchemaDigestCalculator();
        $signed = $calc->computeAndSign(
            pdo: $pdo,
            signingKey: ['key_id' => 'k-test', 'secret_key_base64url' => $secB64],
            writeToBinding: false,
        );

        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $signed['schema_digest']);
        self::assertSame('k-test', $signed['signing_kid']);
        self::assertTrue($calc->verifySignature($signed['schema_digest'], $signed['signature'], $pubB64));
        self::assertFalse($calc->verifySignature(str_repeat('a', 64), $signed['signature'], $pubB64));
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
        self::assertNotContains('INSERT INTO provisioning.golden_templates', implode("\n", $executedSql));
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

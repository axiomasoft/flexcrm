<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Box;

use FlexCrm\Box\ControlPlane\TenantBindingRecord;
use FlexCrm\Box\ControlPlane\TenantBindingVerifier;
use FlexCrm\DbVerify\GrantsApplier;
use FlexCrm\DbVerify\RoleMatrixVerifier;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/../../tools/db-verify/src/GrantsApplier.php';
require_once __DIR__.'/../../tools/db-verify/src/RoleMatrixVerifier.php';

final class BoxRlsMatrixTest extends TestCase
{
    public function testBoxAccount5x16RlsMatrixReturns42501AndRejectsCrossSchemaLeak(): void
    {
        $applier = new GrantsApplier(dirname(__DIR__, 2));
        $verifier = new RoleMatrixVerifier($applier);

        $clean = $verifier->verify(new BoxMatrixFakePdo(leakedPair: null), 'account');
        self::assertTrue($clean['passed']);
        self::assertSame(0, $clean['violations']);
        self::assertNotEmpty($clean['rows']);
        foreach ($clean['rows'] as $row) {
            self::assertSame('42501', $row['state'], sprintf('Expected 42501 for %s.%s (%s)', $row['role'], $row['schema'], $row['operation']));
        }

        $leaked = $verifier->verify(new BoxMatrixFakePdo(leakedPair: ['crm_core_runtime', 'files.doc_nodes']), 'account');
        self::assertFalse($leaked['passed']);
        self::assertGreaterThan(0, $leaked['violations']);
    }

    public function testEd25519TenantBindingProvisioningAndVerification(): void
    {
        $dir = sys_get_temp_dir().'/flexcrm-box-keys-'.bin2hex(random_bytes(6));
        $keyPath = $dir.'/binding.key';
        $pubPath = $dir.'/binding.pub';
        try {
            $keys = TenantBindingVerifier::provisionKeyPairFiles($keyPath, $pubPath);
            self::assertFileExists($keyPath);
            self::assertFileExists($pubPath);

            $verifier = new TenantBindingVerifier();
            $accountId = '01940000-0000-7000-8000-000000000001';
            $unsigned = new TenantBindingRecord(
                bindingId: 1,
                planeKind: 'tenant_data',
                accountId: $accountId,
                incarnation: 1,
                recoveryGeneration: 0,
                resourceRef: 'account:'.$accountId,
                templateVersion: 1,
                schemaDigest: str_repeat('f', 64),
                schemaDigestSignature: null,
                signingKid: $keys['key_id'],
                legalHoldActive: false,
            );
            $sig = $verifier->signRecord($unsigned, (string) file_get_contents($keyPath));
            $signed = new TenantBindingRecord(
                bindingId: 1,
                planeKind: 'tenant_data',
                accountId: $accountId,
                incarnation: 1,
                recoveryGeneration: 0,
                resourceRef: 'account:'.$accountId,
                templateVersion: 1,
                schemaDigest: str_repeat('f', 64),
                schemaDigestSignature: $sig,
                signingKid: $keys['key_id'],
                legalHoldActive: false,
            );
            $verifier->verifyRecord($signed, (string) file_get_contents($pubPath));

            $wrongKeys = TenantBindingVerifier::generateKeyPair();
            $this->expectException(RuntimeException::class);
            $verifier->verifyRecord($signed, $wrongKeys['public_key']);
        } finally {
            @unlink($keyPath);
            @unlink($pubPath);
            @rmdir($dir);
        }
    }
}

final class BoxMatrixFakePdo extends PDO
{
    /** @param ?array{0: string, 1: string} $leakedPair */
    public function __construct(
        private readonly ?array $leakedPair,
    ) {}

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        if (str_contains($query, 'pg_catalog.pg_database')) {
            return new BoxMatrixStatement([['datname' => 'flexcrm_box', 'datistemplate' => false, 'datallowconn' => true]]);
        }
        if (str_contains($query, 'pg_catalog.pg_roles')) {
            return new BoxMatrixStatement([]);
        }

        return new BoxMatrixStatement([]);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $leakedPair = $this->leakedPair;

        return new class($query, $leakedPair) extends PDOStatement {
            /** @var list<mixed> */
            private array $params = [];

            /** @param ?array{0: string, 1: string} $leakedPair */
            public function __construct(
                private readonly string $query,
                private readonly ?array $leakedPair,
            ) {}

            public function execute(?array $params = null): bool
            {
                $this->params = array_values($params ?? []);

                return true;
            }

            public function fetchColumn(int $column = 0): mixed
            {
                if (str_contains($this->query, 'has_table_privilege')) {
                    $role = (string) ($this->params[0] ?? '');
                    $rel = (string) ($this->params[1] ?? '');

                    return $this->leakedPair !== null && $role === $this->leakedPair[0] && $rel === $this->leakedPair[1];
                }
                if (str_contains($this->query, 'pg_catalog.pg_class')) {
                    return false;
                }

                return false;
            }

            public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
            {
                if (str_contains($this->query, 'pg_catalog.pg_class')) {
                    $schema = (string) ($this->params[0] ?? '');
                    if ($schema === 'files') {
                        return ['files.doc_nodes'];
                    }

                    return [];
                }

                return [];
            }
        };
    }
}

final class BoxMatrixStatement extends PDOStatement
{
    /** @param list<array<string, mixed>> $rows */
    public function __construct(
        private readonly array $rows,
    ) {}

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->rows[0] ?? false;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->rows;
    }
}

<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tests;

use FlexChassis\Runtime\PostgresIdentity;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PostgresIdentityTest extends TestCase
{
    public static function mismatches(): iterable
    {
        yield ['database', 'elsewhere'];
        yield ['login', 'test_admin'];
        yield ['role', 'test_admin'];
        yield ['rolsuper', true];
        yield ['rolbypassrls', true];
        yield ['rolcanlogin', false];
        yield ['rolcreatedb', true];
        yield ['rolcreaterole', true];
        yield ['rolreplication', true];
    }

    #[DataProvider('mismatches')]
    public function testFailsClosedOnWrongDatabaseOrRole(string $key, mixed $value): void
    {
        $pdo = $this->pdo([$key => $value]);
        $this->expectException(RuntimeException::class);
        PostgresIdentity::verify($pdo, 'target', 'test_runtime', restricted: true);
    }

    public function testFailsClosedOnEmptyDatabaseOrLogin(): void
    {
        $pdo = $this->createStub(PDO::class);
        $this->expectException(RuntimeException::class);
        PostgresIdentity::verify($pdo, '', 'test_runtime');
    }

    public function testFailsClosedWhenQueryReturnsNoRow(): void
    {
        $response = $this->createStub(PDOStatement::class);
        $response->method('fetch')->willReturn(false);
        $pdo = $this->createStub(PDO::class);
        $pdo->method('query')->willReturn($response);
        $this->expectException(RuntimeException::class);
        PostgresIdentity::verify($pdo, 'target', 'test_runtime');
    }

    public function testAcceptsExactDatabaseAndRestrictedLogin(): void
    {
        PostgresIdentity::verify($this->pdo([]), 'target', 'test_runtime', restricted: true);
    }

    private function pdo(array $overrides): PDO
    {
        $response = $this->createStub(PDOStatement::class);
        $response->method('fetch')->willReturn(array_replace([
            'database' => 'target', 'login' => 'test_runtime', 'role' => 'test_runtime',
            'rolsuper' => false, 'rolbypassrls' => false, 'rolcanlogin' => true,
            'rolcreatedb' => false, 'rolcreaterole' => false, 'rolreplication' => false,
        ], $overrides));
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())->method('query')->with(self::stringContains('pg_catalog.current_database()'))->willReturn($response);
        return $pdo;
    }
}

<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Tests\Unit;

use FlexChassis\Kernel\Database\TenantBindingMismatchException;
use FlexChassis\Runtime\{ConnectionHygiene, SafeTenantRuntime, TenantSqlGuard};
use FlexCrm\Modules\KnowledgeRag\Infrastructure\Database\RagDatabase;
use FlexCrm\Modules\McpHub\Contracts\{McpCallContext, McpDeadline, McpIdentity, McpPrincipal};
use Illuminate\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\PostgresConnection;
use Illuminate\Foundation\Application;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RagDatabaseTenantProofTest extends TestCase
{
    private const string ACCOUNT = '01950000-0000-7000-8000-000000000001';
    private const string COMPANY = '01950000-0000-7000-8000-000000000002';
    private const string ACTOR = '01950000-0000-7000-8000-000000000003';
    private const string ROLE = '01950000-0000-7000-8000-000000000004';

    public function testSearchFrameFailsClosedWhenTenantBindingProofDoesNotMatch(): void
    {
        $this->bootConfig('pg:flexcrm', '7');
        $connection = $this->connection();
        $ran = false;
        $database = $this->database($connection);

        try {
            $database->run($this->context(), static function () use (&$ran): string {
                $ran = true;

                return 'chunks';
            });
            self::fail('A mismatched tenant binding must not run chunk SQL.');
        } catch (TenantBindingMismatchException $error) {
            self::assertStringContainsString(self::ACCOUNT, $error->getMessage());
        }

        self::assertFalse($ran);
        self::assertSame(1, $connection->selects);
        self::assertIsString($connection->sql);
        self::assertStringContainsString('public.tenant_binding', $connection->sql);
        $bindings = $connection->bindings ?? [];
        self::assertContains('flexcrm.knowkit_tenant_ulid', $bindings);
        self::assertContains(RagDatabase::tenantId(self::COMPANY), $bindings);
        self::assertContains(self::COMPANY, $bindings);
    }

    public function testMissingTenantResourceProofDoesNotOpenAQuery(): void
    {
        $this->bootConfig('', '7');
        $connection = $this->connection();
        $database = $this->database($connection);

        try {
            $database->run($this->context(), static fn (): null => null);
            self::fail('An empty tenant resource proof must fail before SQL.');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('resourceRef', $error->getMessage());
        }

        self::assertSame(0, $connection->selects);
    }

    public function testSystemCompanyModeDoesNotOpenAQuery(): void
    {
        $this->bootConfig('pg:flexcrm', '7');
        $connection = $this->connection();
        $database = $this->database($connection);

        try {
            $database->run($this->context(companyMode: 'system'), static fn (): null => null);
            self::fail('A system company mode must not search tenant chunks.');
        } catch (RuntimeException $error) {
            self::assertSame('RAG requires a current company binding.', $error->getMessage());
        }

        self::assertSame(0, $connection->selects);
    }

    private function bootConfig(string $resourceRef, string $generation): void
    {
        $app = new Application();
        $app->instance('config', new Repository([
            'proxyma' => ['policy' => ['project_defaults' => [
                'tenant_account_id' => self::ACCOUNT,
                'tenant_incarnation' => 'inc-1',
                'tenant_resource_ref' => $resourceRef,
                'tenant_recovery_generation' => $generation,
            ]]],
        ]));
    }

    private function database(PostgresConnection $connection): RagDatabase
    {
        $manager = $this->createMock(DatabaseManager::class);
        $manager->method('connection')->willReturn($connection);
        $manager->method('getConnections')->willReturn([]);

        return new RagDatabase($manager, new SafeTenantRuntime(new ConnectionHygiene($manager), new TenantSqlGuard()));
    }

    private function connection(): PostgresConnection
    {
        return new class(static function (): PDO {
            throw new RuntimeException('The tenant proof check must not open a session PDO.');
        }, 'flexcrm', '', ['username' => 'ai_gateway_runtime']) extends PostgresConnection {
            public int $selects = 0;
            public ?string $sql = null;
            /** @var list<mixed>|null */
            public ?array $bindings = null;

            public function beginTransaction() {}

            public function rollBack($toLevel = null) {}

            public function selectOne($query, $bindings = [], $useReadPdo = true)
            {
                $this->selects++;
                $this->sql = is_string($query) ? $query : null;
                $this->bindings = is_array($bindings) ? array_values($bindings) : null;

                return (object) ['binding_ok' => false];
            }
        };
    }

    private function context(string $companyMode = 'scoped'): McpCallContext
    {
        $identity = new McpIdentity(self::ACCOUNT, 'inc-1', self::COMPANY, $companyMode, self::ACTOR, self::ROLE, 'company_user', 1, 1, 1, 1);

        return new McpCallContext(new McpPrincipal($identity, 'user', null, [], [], [], []), new McpDeadline(5000, hrtime(true)), null);
    }
}

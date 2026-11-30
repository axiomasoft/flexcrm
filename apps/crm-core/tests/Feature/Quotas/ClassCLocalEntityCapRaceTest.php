<?php

declare(strict_types=1);

namespace FlexCrm\CrmCore\Tests\Feature\Quotas;

use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\AccessControl\Infrastructure\Quotas\LocalEntityCapGuard;
use FlexCrm\Modules\AccessControl\Infrastructure\Quotas\RedisGcraRateLimiter;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgConnectionResolver;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use Illuminate\Redis\Connections\PhpRedisConnection;
use LogicException;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

$modules = dirname(__DIR__, 5).'/modules/crm-core';
require_once $modules.'/AccessControl/src/Infrastructure/Quotas/LocalEntityCapGuard.php';
require_once $modules.'/OrgStructure/src/Application/Ports/OrgTransactionPort.php';
require_once $modules.'/OrgStructure/src/Infrastructure/Persistence/PgConnectionResolver.php';

#[Group('quota-unit')]
final class ClassCLocalEntityCapRaceTest extends TestCase
{
    private const string ACCOUNT = '01940000-0000-7000-8000-000000000001';
    private const string COMPANY = '01940000-0000-7000-8000-000000000002';
    private const string FOREIGN = '01940000-0000-7000-8000-000000000003';

    #[DataProvider('limits')]
    public function test_primary_definer_consumes_the_verified_cap_without_coercion(?string $limit): void
    {
        $db = $this->createMock(PostgresConnection::class);
        $guard = $this->guard($db, $limit);
        $db->expects(self::once())->method('selectOne')->with(
            'SELECT access.consume_entity_quota_v1(?::text, ?::text, ?::numeric(38,0), ?::numeric(38,0)) AS quota_count',
            ['org.department.create', 'org.departments.active', '1', $limit],
            false,
        )->willReturn((object) ['quota_count' => '1']);
        $guard->assertAndIncrement(Uuid::fromString(self::COMPANY), 'org.departments.max');
    }

    public static function limits(): iterable
    {
        yield ['99999999999999999999999999999999999999'];
        yield [null];
    }

    public function test_other_company_cannot_spend_a_limit_prepared_for_this_transaction_scope(): void
    {
        $db = $this->createMock(PostgresConnection::class);
        $db->expects(self::never())->method('selectOne');
        $guard = $this->guard($db, '5');
        $this->expectExceptionCode(403);
        $guard->assertAndIncrement(Uuid::fromString(self::FOREIGN), 'org.departments.max');
    }

    #[DataProvider('databaseErrors')]
    public function test_definer_denials_become_wire_problems(
        string $state, string $detail, string $errorCode, int $status, ?int $retryAfter,
    ): void {
        $db = $this->createMock(PostgresConnection::class);
        $guard = $this->guard($db, '5');
        $cause = new PDOException($detail);
        $cause->errorInfo = [$state, 7, $detail];
        $db->expects(self::once())->method('selectOne')->willThrowException(new QueryException('tenant', 'SELECT', [], $cause));
        try {
            $guard->assertAndIncrement(Uuid::fromString(self::COMPANY), 'org.departments.max');
            self::fail('The quota denial was accepted.');
        } catch (WireError $error) {
            self::assertSame($errorCode, $error->errorCode);
            self::assertSame($status, $error->status);
            self::assertSame($retryAfter, $error->retryAfter);
        }
    }

    public static function databaseErrors(): iterable
    {
        yield ['55P03', 'ERROR: command_in_progress', 'command_in_progress', 409, 1];
        yield ['P0001', 'ERROR: quota_exceeded', 'quota_exceeded', 402, null];
    }

    public function test_a_quota_limit_cannot_be_loaded_in_an_active_transaction(): void
    {
        $tx = $this->createStub(OrgTransactionPort::class);
        $tx->method('isActive')->willReturn(true);
        $tariffs = $this->createMock(TariffGatePort::class);
        $tariffs->expects(self::never())->method('limitFor');
        $this->expectException(LogicException::class);
        LocalEntityCapGuard::prepare($tx, new PgConnectionResolver($this->createStub(PostgresConnection::class)),
            $tariffs, self::ACCOUNT, 'org.department.create', 'org.departments.max');
    }

    public function test_rate_denial_is_tenant_scoped_and_includes_retry_after(): void
    {
        require_once dirname(__DIR__, 5).'/modules/crm-core/AccessControl/src/Infrastructure/Quotas/RedisGcraRateLimiter.php';
        $redis = $this->createMock(PhpRedisConnection::class);
        $redis->expects(self::once())->method('eval')->with(
            self::stringContains("redis.call('TIME')"), 1, 't:'.self::ACCOUNT.':rate:gcra:v1:'.hash('sha256', 'uploads'),
            1_000_000, 3,
        )->willReturn(2);
        $db = $this->createStub(DatabaseManager::class);
        $db->method('getConnections')->willReturn([]);
        try {
            (new RedisGcraRateLimiter($redis, $db))->consume(self::ACCOUNT, 'uploads', 1_000_000, 3);
            self::fail('The Redis denial was accepted.');
        } catch (WireError $error) {
            self::assertSame('rate_limit_exceeded', $error->errorCode);
            self::assertSame(429, $error->status);
            self::assertSame(2, $error->retryAfter);
        }
    }

    private function guard(PostgresConnection $db, ?string $limit): LocalEntityCapGuard
    {
        $tx = $this->createMock(OrgTransactionPort::class);
        $checks = 0;
        $tx->expects(self::exactly(2))->method('isActive')->willReturnCallback(static function () use (&$checks): bool {
            return ++$checks > 1;
        });
        $tx->method('scope')->willReturn(new ScopeContext(
            'flexcrm', self::ACCOUNT, 'inc-1', self::COMPANY, ScopeMode::Scoped, [self::COMPANY], self::ACCOUNT, self::ACCOUNT,
            SchemaSearchPath::from(['access', 'pg_temp']), scopeGucNoun: 'company',
        ));
        $tariffs = $this->createMock(TariffGatePort::class);
        $tariffs->expects(self::once())->method('limitFor')->with(self::ACCOUNT, 'org.departments.max', false, 5, true)->willReturn($limit);

        return LocalEntityCapGuard::prepare($tx, new PgConnectionResolver($db), $tariffs,
            self::ACCOUNT, 'org.department.create', 'org.departments.max', minimumEpoch: 5);
    }
}

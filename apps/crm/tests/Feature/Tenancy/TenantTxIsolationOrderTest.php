<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Tenancy;

use App\Tenancy\FlexCrmTenantSqlTransaction;
use App\Tenancy\OrgScopeFacility;
use FlexChassis\Kernel\Database\IsolationLevel;
use FlexChassis\Kernel\Database\TenantBindingMismatchException;
use FlexChassis\Kernel\Database\TenantConnectionLostException;
use FlexChassis\Kernel\Database\TenantContextSwitchException;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\Tenancy\TenantTransactionRunner;
use FlexChassis\Runtime\TenantSqlGuard;
use Illuminate\Container\Container;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\PostgresConnection;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tenant\Contracts\Runtime\FrameState;
use Tenant\Contracts\Runtime\PhaseContext;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\ExtensionRef;
use Tenant\Data\Context\IsolationContext;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Laravel\Configuration\TenantOptions;
use Tenant\Laravel\Data\ResourceDescriptor;

require_once __DIR__.'/SafeTenantRuntimeL1L2Test.php';

final class TenantTxIsolationOrderTest extends RuntimeTestCase
{
    public static function isolationLevels(): iterable
    {
        yield 'repeatable read' => [IsolationLevel::RepeatableRead];
        yield 'serializable' => [IsolationLevel::Serializable];
    }

    #[DataProvider('isolationLevels')]
    public function testIsolationPrecedesTheSingleInitializerAndNestedCallsUseSavepoints(IsolationLevel $level): void
    {
        $trace = [];
        $pdo = $this->createMock(PDO::class);
        $pdo->method('inTransaction')->willReturnOnConsecutiveCalls(false, true, true, true, true, true, true);
        $pdo->expects(self::once())->method('beginTransaction')->willReturnCallback(static function () use (&$trace): bool {
            $trace[] = 'BEGIN';

            return true;
        });
        $pdo->expects(self::exactly(2))->method('exec')->willReturnCallback(static function (string $sql) use (&$trace): int {
            $trace[] = $sql;

            return 0;
        });
        $statement = $this->createMock(PDOStatement::class);
        $statement->expects(self::once())->method('execute')->with([
            self::RESOURCE, self::INCARNATION, 'acc_fixture', 'crm_core_runtime',
            'org, access, crm, tasks, office_ops, commerce, vert_construction, integration, ext, pg_temp',
            self::ACCOUNT, self::COMPANY, 'scoped', self::ACTOR, self::ROLE, 'auditor',
            '', '', '', self::GENERATION,
        ])->willReturn(true);
        $statement->method('fetch')->willReturn(['recovery_generation' => self::GENERATION, 'visible_company_ids' => '{'.self::COMPANY.'}']);
        $pdo->expects(self::once())->method('prepare')->willReturnCallback(static function (string $sql) use (&$trace, $statement): PDOStatement {
            $trace[] = 'CTE';
            self::assertStringContainsString('pg_catalog.current_database()', $sql);
            foreach (['account_id', 'company_id', 'company_mode', 'visible_company_ids', 'actor_id', 'active_role_id', 'active_role_slug'] as $name) {
                self::assertStringContainsString("set_config('flexcrm.".$name."'", $sql);
            }
            self::assertStringContainsString('CAST(ctx.actor_id AS uuid), CAST(ctx.company_id AS uuid), ctx.company_mode', $sql);

            return $statement;
        });
        $pdo->expects(self::once())->method('commit')->willReturnCallback(static function () use (&$trace): bool {
            $trace[] = 'COMMIT';

            return true;
        });
        [$service, $db] = $this->transaction($pdo, 'acc_fixture', 'crm_core_runtime', $this->selection()->expectedBinding);
        self::assertSame('savepoint work', $service->run(function (PostgresConnection $db) use ($service, $level): string {
            self::assertSame(1, $db->transactionLevel());

            return $service->run(static function (PostgresConnection $nested): string {
                self::assertSame(2, $nested->transactionLevel());

                return 'savepoint work';
            }, $level);
        }, $level));
        self::assertSame(['BEGIN', $level->statement(), 'CTE', 'SAVEPOINT trans2', 'COMMIT'], $trace);
        self::assertSame(0, $db->transactionLevel());
    }

    public function testBindingMismatchRollsBackBeforeInvokingTheDomain(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('beginTransaction')->willReturn(true);
        $pdo->method('inTransaction')->willReturnOnConsecutiveCalls(false, true, true);
        $pdo->expects(self::once())->method('rollBack')->willReturn(true);
        $pdo->expects(self::never())->method('commit');
        $statement = $this->createStub(PDOStatement::class);
        $statement->method('execute')->willReturn(true);
        $statement->method('fetch')->willReturn(['recovery_generation' => null, 'visible_company_ids' => null]);
        $pdo->method('prepare')->willReturn($statement);
        [$service] = $this->transaction($pdo, 'acc_fixture', 'crm_core_runtime', $this->selection()->expectedBinding);

        $this->expectException(TenantBindingMismatchException::class);
        $service->run(static fn () => self::fail('Domain code ran without a binding.'));
    }

    public function testCrossTenantNestingAndPdoReplacementAreRejected(): void
    {
        $pdo = $this->createStub(PDO::class);
        $pdo->method('inTransaction')->willReturnOnConsecutiveCalls(false, true, true, true);
        $runner = new TenantTransactionRunner();
        $db = new PostgresConnection($pdo);
        $this->expectException(TenantConnectionLostException::class);
        $runner->run($db, new \stdClass(), null, static fn () => null, function () use ($runner, $db): void {
            try {
                $runner->run($db, new \stdClass(), null, static fn () => null, static fn () => null, static fn () => null);
                self::fail('Another tenant frame entered the transaction.');
            } catch (TenantContextSwitchException) {
                self::assertSame(1, $db->transactionLevel());
            }
            $db->setPdo($this->createStub(PDO::class));
        }, static fn () => null);
    }

    #[Group('postgres')]
    #[DataProvider('isolationLevels')]
    public function testPg19CommitRollbackVisibilityAndTempShadowing(IsolationLevel $level): void
    {
        [$pdo, $database] = $this->postgresFixture();
        $marker = $pdo->query('SELECT resource_ref, incarnation, recovery_generation FROM public.tenant_binding WHERE singleton')->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($marker);
        $scope = $this->scopeRef(['companyId' => self::liveValue('P25_TEST_COMPANY_ID'), 'actorId' => self::liveValue('P25_TEST_ACTOR_ID')]);
        $binding = new BindingExpectation($marker['resource_ref'], $marker['incarnation'], '1');
        [$service] = $this->transaction($pdo, $database, 'crm_core_runtime', $binding, $scope, $marker['recovery_generation']);

        $pdo->exec('CREATE TEMP TABLE org_companies (probe int)');
        $pdo->exec("SELECT pg_catalog.set_config('vaulter.tenant_id', 'old', false)");
        try {
            $service->run(static function () use ($pdo, $scope, $level): void {
                self::assertSame(strtolower($level->value), $pdo->query('SHOW transaction_isolation')->fetchColumn());
                self::assertStringEndsWith('pg_temp', $pdo->query('SHOW search_path')->fetchColumn());
                self::assertTrue($pdo->query("SELECT to_regclass('org_companies') = to_regclass('org.org_companies')")->fetchColumn());
                foreach ([
                    'account_id' => self::ACCOUNT, 'company_id' => $scope->refs['companyId'],
                    'company_mode' => 'scoped', 'visible_company_ids' => '{'.$scope->refs['companyId'].'}',
                    'actor_id' => $scope->refs['actorId'], 'active_role_id' => self::ROLE, 'active_role_slug' => 'auditor',
                ] as $name => $value) {
                    self::assertSame($value, $pdo->query("SELECT pg_catalog.current_setting('flexcrm.".$name."')")->fetchColumn());
                }
                self::assertSame('', $pdo->query("SELECT pg_catalog.current_setting('vaulter.tenant_id')")->fetchColumn());
            }, $level);
            self::assertSame('old', $pdo->query("SELECT pg_catalog.current_setting('vaulter.tenant_id')")->fetchColumn());
            self::assertSame('', $pdo->query("SELECT pg_catalog.current_setting('flexcrm.active_role_slug')")->fetchColumn());
            try {
                $service->run(static fn () => throw new RuntimeException('force rollback'), $level);
                self::fail('Rollback test did not throw.');
            } catch (RuntimeException $failure) {
                self::assertSame('force rollback', $failure->getMessage());
            }
            self::assertFalse($pdo->inTransaction());
            self::assertSame('', $pdo->query("SELECT pg_catalog.current_setting('flexcrm.visible_company_ids')")->fetchColumn());
        } finally {
            $pdo->exec('DROP TABLE pg_temp.org_companies');
            $pdo->exec('RESET vaulter.tenant_id');
        }
    }

    /** @return array{FlexCrmTenantSqlTransaction, PostgresConnection} */
    private function transaction(
        PDO $pdo,
        string $database,
        string $login,
        BindingExpectation $binding,
        ?ExtensionRef $scope = null,
        string $generation = self::GENERATION,
    ): array {
        require dirname(__DIR__, 3).'/bootstrap/providers.php';
        $selection = $this->selection($scope);
        $context = ContextState::active(new IsolationContext('tenant', $selection->identity, $selection->expectedProfile, $binding, $selection->extensions));
        $container = new Container();
        $connection = new PostgresConnection($pdo, $database);
        $databases = $this->createStub(DatabaseManager::class);
        $databases->method('connection')->willReturn($connection);
        $phase = $this->createStub(PhaseContext::class);
        $phase->method('candidate')->willReturn($context);
        $phase->method('require')->willReturn(new ResourceDescriptor(
            ['driver' => 'pgsql', 'database' => $database, 'username' => $login], 'test:', '/test', '/test', '/test',
            ['signed_route' => ['recovery_generation' => $generation], 'recovery_generation' => $generation],
        ));
        $facility = new OrgScopeFacility($container, new ConnectionHygiene($databases));
        $state = $this->createStub(FrameState::class);
        $facility->prepare($phase, $state);
        $facility->activate($phase, $state);
        $runtime = $this->createStub(TenantRuntime::class);
        $runtime->method('current')->willReturn($context);
        $options = TenantOptions::fromArray(require dirname(__DIR__, 3).'/config/tenant.php');

        return [new FlexCrmTenantSqlTransaction($container, $databases, $runtime, new TenantTransactionRunner(), new TenantSqlGuard(), $options), $connection];
    }
}

<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Tenancy;

use App\Tenancy\FlexCrmTenantSqlTransaction;
use App\Tenancy\OrgScopeFacility;
use FlexChassis\Kernel\Database\IsolationLevel;
use FlexChassis\Kernel\Database\TenantBindingMismatchException;
use FlexChassis\Kernel\Database\TenantConnectionLostException;
use FlexChassis\Kernel\Database\TenantContextSwitchException;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Runtime\Tenancy\ActiveScopeFrame;
use FlexChassis\Runtime\TenantSqlGuard;
use Illuminate\Container\Container;
use Illuminate\Contracts\Container\Container as ContainerContract;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\PostgresConnection;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\ExtensionRef;
use Tenant\Data\Context\IsolationContext;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Enums\IsolationMode;
use Tenant\Laravel\Configuration\TenantOptions;
use Tenant\Laravel\Data\ResourceDescriptor;

require_once __DIR__.'/SafeTenantRuntimeL1L2Test.php';

#[Group('postgres')]
final class TenantTxIsolationOrderTest extends RuntimeTestCase
{
    public static function isolationLevels(): iterable
    {
        yield 'repeatable read' => [IsolationLevel::RepeatableRead];
        yield 'serializable' => [IsolationLevel::Serializable];
    }

    #[DataProvider('isolationLevels')]
    public function testNestedCallsUseSavepointsAtTheRequestedIsolation(IsolationLevel $level): void
    {
        [$pdo, $database] = $this->postgresFixture();
        [$service, $db, $app] = $this->boundTransaction($pdo, $database);
        $nestedService = $app->make(FlexCrmTenantSqlTransaction::class);

        $result = $service->run(function (PostgresConnection $root) use ($nestedService, $level): string {
            self::assertSame(1, $root->transactionLevel());
            $verticals = "SELECT current_setting('flexcrm.active_company_id') AS company,
                current_setting('flexcrm.read_verticals') AS readable, current_setting('flexcrm.write_verticals') AS writable";
            $rootAccess = $root->selectOne($verticals);
            self::assertSame(self::liveValue('P25_TEST_COMPANY_ID'), $rootAccess->company);
            $root->scalar("SELECT pg_catalog.set_config('test.nested_work', 'outer', true)");
            try {
                $nestedService->run(static function (PostgresConnection $nested): void {
                    self::assertSame(2, $nested->transactionLevel());
                    $nested->scalar("SELECT pg_catalog.set_config('test.nested_work', 'inner', true)");
                    throw new RuntimeException('Roll back the savepoint');
                }, $level);
                self::fail('Nested callback did not throw.');
            } catch (RuntimeException $failure) {
                self::assertSame('Roll back the savepoint', $failure->getMessage());
            }
            self::assertSame(1, $root->transactionLevel());
            self::assertSame('outer', $root->scalar("SELECT current_setting('test.nested_work')"));

            return $nestedService->run(static function (PostgresConnection $nested) use ($level, $verticals, $rootAccess): string {
                self::assertSame(2, $nested->transactionLevel());
                self::assertSame(strtolower($level->value), $nested->scalar('SHOW transaction_isolation'));
                self::assertEquals($rootAccess, $nested->selectOne($verticals));

                return 'savepoint work';
            }, $level);
        }, $level);

        self::assertSame('savepoint work', $result);
        self::assertSame(0, $db->transactionLevel());
    }

    public function testBindingMismatchRollsBackBeforeInvokingTheDomain(): void
    {
        [$pdo, $database] = $this->postgresFixture();
        [$service] = $this->boundTransaction($pdo, $database, resourceRef: 'pg:missing-resource');

        $this->expectException(TenantBindingMismatchException::class);
        try {
            $service->run(static fn () => self::fail('Domain code ran without a binding.'));
        } finally {
            self::assertFalse($pdo->inTransaction());
        }
    }

    public static function contextChanges(): iterable
    {
        yield 'different account' => [self::COMPANY, []];
        yield 'different active role' => [self::ACCOUNT, [], self::INCARNATION];
        yield 'different tenant GUC' => [self::ACCOUNT, ['vaulter.tenant_id' => self::INCARNATION]];
        yield 'different vertical access' => [self::ACCOUNT, ['flexcrm.write_verticals' => 'construction']];
    }

    /** @param array<string, string> $gucs */
    #[DataProvider('contextChanges')]
    public function testNestedCallRejectsAChangedContext(string $accountId, array $gucs, string $roleId = self::ROLE): void
    {
        [$pdo, $database] = $this->postgresFixture();
        [$service, $db, $app] = $this->boundTransaction($pdo, $database);
        $frame = $app->make(OrgScopeFacility::ACTIVE);
        $changedScope = $this->scopeRef([...$this->liveScope()->refs, 'activeRoleId' => $roleId]);
        $isolation = new IsolationContext(IsolationMode::Tenant, new IsolationIdentity('account', $accountId),
            $frame->isolation->profile, $frame->isolation->binding, [$changedScope]);
        $changed = new ActiveScopeFrame($isolation, $this->resource($database, $gucs), $frame->recoveryGeneration);

        $service->run(function () use ($service, $db, $app, $frame, $changed): void {
            $app->instance(OrgScopeFacility::ACTIVE, $changed);
            try {
                $service->run(static fn () => self::fail('A different scope entered the transaction.'));
                self::fail('Expected the changed frame to be rejected.');
            } catch (TenantContextSwitchException) {
                self::assertSame(1, $db->transactionLevel());
            } finally {
                $app->instance(OrgScopeFacility::ACTIVE, $frame);
            }
        });
        self::assertFalse($pdo->inTransaction());
    }

    public function testPdoReplacementLeavesReplacementWorkToItsOwner(): void
    {
        [$pdo, $database] = $this->postgresFixture();
        [$service, $db] = $this->boundTransaction($pdo, $database);
        [$replacement] = $this->postgresFixture();

        try {
            $service->run(static function () use ($db, $replacement): void {
                $db->setPdo($replacement);
                $db->beginTransaction();
                $db->scalar("SELECT pg_catalog.set_config('test.replacement_work', 'owner', true)");
            });
            self::fail('Replacing the PDO committed the tenant transaction.');
        } catch (TenantConnectionLostException) {
            self::assertFalse($pdo->inTransaction());
            self::assertTrue($replacement->inTransaction());
            self::assertTrue(TenantSqlTransaction::isPoisoned($pdo));
            self::assertTrue(TenantSqlTransaction::isPoisoned($replacement));
            self::assertSame('owner', $db->scalar("SELECT pg_catalog.current_setting('test.replacement_work')"));
        } finally {
            $db->rollBack();
        }
    }

    #[DataProvider('isolationLevels')]
    public function testPg19CommitRollbackVisibilityAndTempShadowing(IsolationLevel $level): void
    {
        [$pdo, $database] = $this->postgresFixture();
        [$service] = $this->boundTransaction($pdo, $database);
        $scope = $this->liveScope();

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

    private function liveScope(): ExtensionRef
    {
        return $this->scopeRef(['companyId' => self::liveValue('P25_TEST_COMPANY_ID'), 'actorId' => self::liveValue('P25_TEST_ACTOR_ID')]);
    }

    /** @param array<string, string> $gucs */
    private function resource(string $database, array $gucs = []): ResourceDescriptor
    {
        return new ResourceDescriptor(
            ['driver' => 'pgsql', 'database' => $database, 'username' => 'crm_core_runtime'],
            'test:', '/test', '/test', '/test', [
                'transaction_gucs' => $gucs,
                'vertical_entitlements' => ['app:hospitality' => ['read_allowed' => true, 'write_allowed' => true]],
            ],
        );
    }

    /** @return array{FlexCrmTenantSqlTransaction, PostgresConnection, Container} */
    private function boundTransaction(PDO $pdo, string $database, ?string $resourceRef = null): array
    {
        $marker = $pdo->query('SELECT resource_ref, incarnation, recovery_generation FROM public.tenant_binding WHERE singleton')->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($marker);
        $selection = $this->selection($this->liveScope());
        $binding = new BindingExpectation($resourceRef ?? $marker['resource_ref'], $marker['incarnation'], '1');
        $isolation = new IsolationContext(IsolationMode::Tenant, $selection->identity, $selection->expectedProfile, $binding, $selection->extensions);
        $app = new Container();
        $app->instance(ContainerContract::class, $app);
        $app->singleton(TenantSqlGuard::class);
        $app->instance(OrgScopeFacility::ACTIVE, new ActiveScopeFrame($isolation, $this->resource($database), $marker['recovery_generation']));
        $runtime = $this->createStub(TenantRuntime::class);
        $runtime->method('current')->willReturnCallback(static fn () => ContextState::active($app->make(OrgScopeFacility::ACTIVE)->isolation));
        $app->instance(TenantRuntime::class, $runtime);
        $app->instance(TenantOptions::class, TenantOptions::fromArray(require dirname(__DIR__, 3).'/config/tenant.php'));
        $connection = new PostgresConnection($pdo, $database);
        $databases = $this->createStub(DatabaseManager::class);
        $databases->method('connection')->willReturn($connection);
        $app->instance(DatabaseManager::class, $databases);

        return [$app->make(FlexCrmTenantSqlTransaction::class), $connection, $app];
    }
}

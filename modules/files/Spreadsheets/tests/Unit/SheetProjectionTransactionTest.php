<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Tests;

use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\SheetProjectionBuildConnection;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\SheetTenantTransactions;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use PDO;
use PHPUnit\Framework\TestCase;

final class SheetProjectionTransactionTest extends TestCase
{
    public function testUpstreamSqlUsesShortTenantFramesAndRollsBackAtomically(): void
    {
        $scope = new ScopeContext(
            gucPrefix: 'flexcrm', accountId: 'account', incarnation: 'incarnation', scopeId: 'company',
            scopeMode: ScopeMode::Scoped, visibleScopeIds: ['company'], actorId: 'actor', activeRoleId: 'role',
            searchPath: SchemaSearchPath::from(['files']), scopeGucNoun: 'company',
        );
        $primary = new Connection(new PDO('sqlite::memory:'));
        $primary->statement('CREATE TABLE projection (id INTEGER PRIMARY KEY)');
        $guard = new TenantSqlGuard();
        $manager = $this->createStub(DatabaseManager::class);
        $manager->method('connection')->willReturn($primary);
        $frames = 0;
        $entries = 0;
        $tenant = new SheetTenantTransactions($manager,
            static function (Connection $connection, ScopeContext $scope, \Closure $work) use ($guard, &$frames): mixed {
                $frames++;

                return $connection->transaction(fn () => $guard->within($connection, $scope, fn () => $work($connection)));
            }, $guard);
        $projection = new SheetProjectionBuildConnection($scope, $tenant, static function () use (&$entries): void {
            $entries++;
        });

        $projection->transaction(static function (Connection $connection): void {
            self::assertSame(1, $connection->transactionLevel());
            self::assertTrue($connection->table('projection')->insert(['id' => 1]));
            self::assertInstanceOf(PDO::class, $connection->getRawPdo());
        });
        self::assertSame(0, $primary->transactionLevel());
        self::assertSame(1, $entries);
        self::assertSame(1, $projection->table('projection')->count());
        try {
            $projection->transaction(static function (Connection $connection): never {
                $connection->table('projection')->insert(['id' => 2]);
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException $exception) {
            self::assertSame('rollback', $exception->getMessage());
        }
        self::assertSame(0, $primary->transactionLevel());
        self::assertSame(1, $projection->table('projection')->count());
        self::assertSame(4, $frames);
        self::assertSame(2, $entries);
    }
}

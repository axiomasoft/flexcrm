<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Tests;

use FlexChassis\Kernel\Ports\TariffGatePort;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Spreadsheets\Application\Projection\Actions\ReadSheetProjectionAction;
use FlexCrm\Modules\Spreadsheets\Application\Token\SheetEntitlementReader;
use FlexCrm\Modules\Spreadsheets\Application\Token\TariffEntitlementRestriction;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetProjectionResultDto;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetRangeDto;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetTarget;
use FlexCrm\Modules\Spreadsheets\Domain\Projection\SheetProjectionRepository;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\SpreadsheetProblem;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\PgSheetPermissionFence;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\SheetTenantTransactions;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime\OutsideDatabaseTransaction;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime\SheetsCallTarget;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter\FilesSheetScope;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use PDO;
use PHPUnit\Framework\TestCase;

final class ReadSheetProjectionAuthorizationTest extends TestCase
{
    public function testCallerWithoutActiveRoleCannotReadProjectionOrFetchPolicy(): void
    {
        $scope = new FilesSheetScope(new ScopeContext(
            gucPrefix: 'flexcrm', accountId: 'account', incarnation: 'generation', scopeId: 'company',
            scopeMode: ScopeMode::Scoped, visibleScopeIds: ['company'], actorId: 'actor', activeRoleId: null,
            searchPath: SchemaSearchPath::from(['files']), scopeGucNoun: 'company',
        ));
        $target = new SheetsCallTarget('drive', 'company', 'actor', 'org_user', 'node');

        $store = $this->createMock(SheetProjectionRepository::class);
        $store->expects(self::never())->method('read');
        $policy = $this->createMock(SheetEntitlementReader::class);
        $policy->expects(self::never())->method('allows');
        $database = $this->createStub(DatabaseManager::class);
        $database->method('getConnections')->willReturn([]);
        $read = new ReadSheetProjectionAction(new TariffEntitlementRestriction($policy), $store, new OutsideDatabaseTransaction($database));
        try {
            $read->read($scope, $target, new SheetRangeDto('sheet', 'A1'));
            self::fail('An active role is required.');
        } catch (SpreadsheetProblem $problem) {
            self::assertSame(403, $problem->status);
            self::assertSame('forbidden', $problem->problem);
        }
    }

    public function testAuthorizedRoleDelegatesProjectionReadOnce(): void
    {
        $scope = new FilesSheetScope(new ScopeContext(
            gucPrefix: 'flexcrm', accountId: 'account', incarnation: 'generation', scopeId: 'company',
            scopeMode: ScopeMode::Scoped, visibleScopeIds: ['company'], actorId: 'actor', activeRoleId: 'role-1',
            searchPath: SchemaSearchPath::from(['files']), scopeGucNoun: 'company',
        ));
        $target = new SheetsCallTarget('drive', 'company', 'actor', 'org_user', 'node');
        $expected = new SheetProjectionResultDto(1, 2, str_repeat('a', 64), []);

        $store = $this->createMock(SheetProjectionRepository::class);
        $store->expects(self::once())->method('read')->willReturn($expected);
        $gate = $this->createMock(TariffGatePort::class);
        $gate->expects(self::once())->method('hasFeature')->with('account', 'vaulter.sheets')->willReturn(true);
        $database = $this->createStub(DatabaseManager::class);
        $database->method('getConnections')->willReturn([]);

        $read = new ReadSheetProjectionAction(
            new TariffEntitlementRestriction($this->createStub(SheetEntitlementReader::class), $gate),
            $store,
            new OutsideDatabaseTransaction($database),
        );
        self::assertSame($expected, $read->read($scope, $target, new SheetRangeDto('sheet', 'A1')));
    }

    public function testPermissionFenceRejectsDriftedVectorWithoutEloquentTableCall(): void
    {
        $scope = new ScopeContext(
            gucPrefix: 'flexcrm', accountId: 'account', incarnation: 'generation', scopeId: 'company-1',
            scopeMode: ScopeMode::Scoped, visibleScopeIds: ['company-1'], actorId: 'user-1', activeRoleId: 'role-1',
            searchPath: SchemaSearchPath::from(['files']), scopeGucNoun: 'company',
        );
        $db = $this->createMock(Connection::class);
        $db->method('transactionLevel')->willReturn(0);
        $db->expects(self::exactly(4))->method('scalar')->willReturn(true);
        $db->expects(self::once())->method('select')->with(
            self::stringContains('FROM files.v_collaboration_permission_versions'),
            ['company-1', 'global', 'drive:drive-1', 'node:node-1', 'subject:org_user:user-1'],
            false,
        )->willReturn([
            (object) ['scope_key' => 'global', 'version' => 1],
            (object) ['scope_key' => 'drive:drive-1', 'version' => 2],
            (object) ['scope_key' => 'node:node-1', 'version' => 3],
            (object) ['scope_key' => 'subject:org_user:user-1', 'version' => 9],
        ]);
        $db->expects(self::never())->method('table');

        $manager = $this->createStub(DatabaseManager::class);
        $manager->method('connection')->willReturn($db);
        $tx = new SheetTenantTransactions($manager, static fn (Connection $c, ScopeContext $s, \Closure $w) => $w($c), new TenantSqlGuard());
        $fence = new PgSheetPermissionFence($tx);

        $this->expectException(SpreadsheetProblem::class);
        $this->expectExceptionMessage('STALE_PERMISSION_VERSION');
        $fence->assertCurrent(
            new FilesSheetScope($scope),
            new SheetsCallTarget('drive-1', 'company-1', 'user-1', 'org_user', 'NODE-1'),
            ['global' => 1, 'drive' => 2, 'node' => 3, 'subject' => 4],
        );
    }
}

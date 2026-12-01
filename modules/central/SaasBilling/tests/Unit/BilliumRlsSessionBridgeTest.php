<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Tests\Unit;

use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Data\Runtime\Caller;
use Closure;
use FlexCrm\Modules\SaasBilling\Domain\BillingAdmissionDeniedException;
use FlexCrm\Modules\SaasBilling\Domain\BillingScope;
use FlexCrm\Modules\SaasBilling\Infrastructure\BilliumRlsSessionBridge;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BilliumRlsSessionBridgeTest extends TestCase
{
    public function test_host_read_runs_with_native_transaction_local_scope(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())->method('transaction')->willReturnCallback(
            static fn (Closure $work): mixed => $work($db),
        );
        $db->expects($this->once())->method('statement')->with('SET TRANSACTION READ ONLY')->willReturn(true);
        $db->expects($this->once())->method('selectOne')->with(
            'SELECT set_config(?, ?, true), set_config(?, ?, true), set_config(?, ?, true), set_config(?, ?, true)',
            ['billium.installation_ref', 'installation', 'billium.seller_ref', 'seller', 'billium.environment', 'test',
                'billium.intent_owner_namespace', 'namespace'],
            false,
        );

        $scope = new BillingScope('installation', 'seller', 'test', 'namespace');
        self::assertSame('materialized', $this->bridge($db)->read($scope->installationRef, $scope->sellerRef, $scope->environment, $scope->intentOwnerNamespace, static function (Connection $selected) use ($db): string {
            self::assertSame($db, $selected);

            return 'materialized';
        }));
    }

    #[DataProvider('foreignScopes')]
    public function test_foreign_scope_is_denied_before_any_transaction(BillingScope $scope): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('transaction');
        $this->expectException(BillingAdmissionDeniedException::class);
        $this->bridge($db)->read($scope->installationRef, $scope->sellerRef, $scope->environment, $scope->intentOwnerNamespace, static fn () => null);
    }

    public static function foreignScopes(): iterable
    {
        yield 'installation' => [new BillingScope('foreign', 'seller', 'test')];
        yield 'seller' => [new BillingScope('installation', 'foreign', 'test')];
        yield 'environment' => [new BillingScope('installation', 'seller', 'live')];
        yield 'namespace' => [new BillingScope('installation', 'seller', 'test', 'foreign')];
    }

    private function bridge(Connection $db): BilliumRlsSessionBridge
    {
        $db->method('transactionLevel')->willReturn(0);
        $databases = $this->createStub(DatabaseManager::class);
        $databases->method('connection')->willReturn($db);
        $databases->method('getConnections')->willReturn(['billing' => $db]);
        $callers = $this->createStub(CallerContext::class);
        $callers->method('current')->willReturn(new Caller(
            'seller', 'test', 'installation', 'actor', intentOwnerNamespaces: ['namespace'],
        ));

        return new BilliumRlsSessionBridge($databases, $callers, 'test');
    }
}

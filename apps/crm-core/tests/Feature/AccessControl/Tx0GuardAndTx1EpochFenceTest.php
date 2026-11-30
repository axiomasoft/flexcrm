<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\AccessControl;

use FlexChassis\Wire\WireError;
use FlexCrm\Modules\AccessControl\Application\AuthorityInOpenTransactionException;
use FlexCrm\Modules\AccessControl\Application\SixStageAccessPipeline;
use FlexCrm\Modules\AccessControl\Infrastructure\AzGuard\TenantDynamicConnectionResolver;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\PostgresConnection;
use PDO;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/AzGuardRealSpiPipelineTest.php';

final class Tx0GuardAndTx1EpochFenceTest extends AccessPipelinePostgresCase
{
    #[Group('unit')]
    public function testRefusesTransactionsOpenedOutsideLaravel(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())->method('inTransaction')->willReturn(true);
        $connection = new PostgresConnection($pdo, 'acc_fixture');
        self::assertSame(0, $connection->transactionLevel());
        $this->expectException(AuthorityInOpenTransactionException::class);
        SixStageAccessPipeline::assertOutsideTransaction($connection);
    }

    #[Group('pg-integration')]
    public function testColdTx0InitializesRlsAndTx1RejectsASubsequentFenceBump(): void
    {
        $this->startPostgres();
        $role = $this->seedRole('company_admin', ['crm.deal.view' => []]);
        $this->asRole($role, function (): void {
            $db = $this->app->make(TenantDynamicConnectionResolver::class)->connection();
            $pdo = $db->getPdo();
            $pid = $db->scalar('SELECT pg_catalog.pg_backend_pid()', [], false);
            self::assertFalse($pdo->inTransaction());
            self::assertNull($db->scalar("SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')", [], false));
            $authorization = $this->pipeline()->prepare('crm.deal.view', ['id']);
            self::assertSame($db, $authorization->connection);
            self::assertSame(0, $db->transactionLevel());
            self::assertFalse($pdo->inTransaction());
            self::assertNull($db->scalar("SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '')", [], false));
            self::assertSame($pid, $this->pipeline()->execute($authorization,
                static fn (ConnectionInterface $connection) => $connection->scalar('SELECT pg_catalog.pg_backend_pid()', [], false)));
            $this->pipeline()->execute($authorization, function () use ($db): void {
                try {
                    $this->pipeline()->prepare('crm.deal.view', ['id']);
                    self::fail('Tx0 joined the domain transaction.');
                } catch (AuthorityInOpenTransactionException) {
                    self::assertSame(1, $db->transactionLevel());
                }
            });
            $this->admin->table('access.acc_epoch_fence')->where('principal_id', self::ACTOR)->where('company_id', self::COMPANY)->increment('access_epoch');
            try {
                $this->pipeline()->execute($authorization, static fn () => self::fail('A stale authorization reached domain SQL.'));
                self::fail('The acquired fence was stale.');
            } catch (WireError $error) {
                self::assertSame(['authorization_stale_revoked', 403], [$error->errorCode, $error->status]);
                self::assertSame(0, $db->transactionLevel());
                self::assertSame($pdo, $db->getPdo());
            }
        });
    }
}

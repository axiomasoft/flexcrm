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

    #[Group('pg-integration')]
    public function testDepartmentAuthorizationRejectsRemovalAndLossOfQualifyingMembership(): void
    {
        $this->startPostgres();
        $department = $this->departments[0];
        foreach ([
            'lead_only' => ['role' => 'member'],
            'primary_only' => ['is_primary' => false],
            'any_membership' => null,
        ] as $filter => $change) {
            $membership = $this->admin->table('org.org_department_members')
                ->where('company_id', self::COMPANY)->where('department_id', $department)->where('user_id', self::ACTOR);
            $membership->updateOrInsert(
                ['company_id' => self::COMPANY, 'department_id' => $department, 'user_id' => self::ACTOR],
                ['role' => 'head', 'is_primary' => true],
            );
            $role = $this->seedRole('membership_'.$filter, ['crm.deal.view' => [
                'scope' => 'department', 'condition' => ['dept_membership_filter' => $filter],
            ]]);
            $this->asRole($role, function () use ($change, $membership, $department): void {
                $auth = $this->pipeline()->prepare('crm.deal.view', ['id'],
                    resource: ['company_id' => self::COMPANY, 'department_id' => $department]);
                self::assertTrue($this->pipeline()->execute($auth, static fn () => true));
                if ($change === null) {
                    $membership->delete();
                } else {
                    $membership->update($change);
                }
                $this->assertStaleAuthorization(fn () => $this->pipeline()->execute(
                    $auth, static fn () => self::fail('Revoked membership reached domain work.'),
                ));
            });
        }
    }

    #[Group('pg-integration')]
    public function testFrozenSeatRetainsReadsAndCannotPrepareOrExecuteWrites(): void
    {
        $this->startPostgres();
        $role = $this->seedRole('company_admin', ['crm.deal.view' => [], 'crm.deal.edit' => []]);
        $this->asRole($role, function (): void {
            $read = $this->pipeline()->prepare('crm.deal.view', ['id']);
            $write = $this->pipeline()->prepare('crm.deal.edit', ['id'], input: ['id' => self::ACTOR]);
            $this->admin->table('org.org_users')->where('id', self::ACTOR)->update([
                'is_company_owner' => false, 'seat_state' => 'frozen_over_quota',
            ]);
            self::assertTrue($this->pipeline()->execute($read, static fn () => true));
            self::assertSame('crm.deal.view', $this->pipeline()->prepare('crm.deal.view', ['id'])->permission);
            $this->assertStaleAuthorization(fn () => $this->pipeline()->execute(
                $write, static fn () => self::fail('Frozen seat reached domain work.'),
            ));

            try {
                $this->pipeline()->prepare('crm.deal.edit', ['id'], input: ['id' => self::ACTOR]);
                self::fail('A frozen seat prepared a mutation.');
            } catch (WireError $error) {
                self::assertSame(['seat_frozen_over_quota', 403], [$error->errorCode, $error->status]);
            }
        });
    }

    private function assertStaleAuthorization(callable $work): void
    {
        try {
            $work();
            self::fail('Expected stale authorization.');
        } catch (WireError $error) {
            self::assertSame(['authorization_stale_revoked', 403], [$error->errorCode, $error->status]);
        }
    }
}

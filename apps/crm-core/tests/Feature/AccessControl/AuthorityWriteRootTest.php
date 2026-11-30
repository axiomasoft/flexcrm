<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\AccessControl;

use AzGuard\AzGuard;
use AzGuard\Kernel\Identity\TenantRef;
use FlexChassis\Outbox\Intent\UuidV7;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\AccessControl\Application\AuthorityInOpenTransactionException;
use FlexCrm\Modules\AccessControl\Contracts\AuthorityWriteRootPort;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;

require_once __DIR__.'/AzGuardRealSpiPipelineTest.php';

final class AuthorityWriteRootTest extends AccessPipelinePostgresCase
{
    #[Group('unit')]
    public function testTheJointRootUsesTheLiveModuleBinding(): void
    {
        $this->app = $this->bootRuntime(static fn () => self::fail('Opening a database connection while resolving the authority root.'));
        self::assertInstanceOf(AuthorityWriteRootPort::class, $this->app->make(AuthorityWriteRootPort::class));
    }

    #[Group('pg-integration')]
    public function testTheJointRootInitializesBeforeThePanelLockAndCommitsOrRollsBackTogether(): void
    {
        $this->startPostgres();
        $role = $this->seedRole('company_admin', ['access.role.edit' => []]);
        $principals = [['principal_type' => 'user', 'principal_id' => self::ACTOR, 'company_id' => self::COMPANY]];
        $eventIds = [UuidV7::generate(), UuidV7::generate()];
        $before = $this->accessEpoch();
        $this->asRole($role, function () use ($role, $principals, $eventIds): void {
            $authorization = $this->pipeline()->prepare('access.role.edit', ['name'], input: ['name' => 'Renamed']);
            $root = $this->app->make(AuthorityWriteRootPort::class);
            $event = $this->event($role['id'], $eventIds[0], 1);
            $this->pipeline()->execute($authorization, static function () use ($root, $authorization, $principals, $event): void {
                try {
                    $root->run($authorization, static fn () => self::fail('Nested host mutation ran.'), $principals, $event);
                    self::fail('The authority root accepted an existing transaction.');
                } catch (AuthorityInOpenTransactionException) {
                    self::assertTrue($authorization->connection->getPdo()->inTransaction());
                }
            });
            $calls = 0;
            $authorization->connection->beforeExecuting(static function (string $sql, array $bindings, $db) use ($role, &$calls): void {
                if (!str_contains($sql, 'azg_panel_state') || !str_contains(strtolower($sql), 'for update')) {
                    return;
                }
                $gucs = $db->getPdo()->query(<<<'SQL'
                    SELECT pg_catalog.current_setting('flexcrm.account_id'), pg_catalog.current_setting('flexcrm.company_id'),
                           pg_catalog.current_setting('flexcrm.company_mode'), pg_catalog.current_setting('flexcrm.visible_company_ids'),
                           pg_catalog.current_setting('flexcrm.actor_id'), pg_catalog.current_setting('flexcrm.active_role_id'),
                           pg_catalog.current_setting('flexcrm.active_role_slug')
                    SQL)->fetch(\PDO::FETCH_NUM);
                self::assertSame([self::ACCOUNT, self::COMPANY, 'scoped', '{'.self::COMPANY.'}', self::ACTOR, $role['id'], $role['slug']], $gucs);
                $calls++;
            });
            $panel = $this->app->make(AzGuard::class)->panel('crm')->inTenant(TenantRef::of('account', self::ACCOUNT));
            $result = $root->run($authorization, static function (ConnectionInterface $db) use ($panel, $role): string {
                self::assertSame(1, $db->transactionLevel());
                self::assertSame(1, $db->table('access.acc_roles')->where('id', $role['id'])->update(['name' => 'Renamed']));
                $panel->touch();

                return 'committed';
            }, $principals, $event);
            self::assertSame('committed', $result);
            self::assertGreaterThanOrEqual(1, $calls);
            self::assertSame(0, $authorization->connection->transactionLevel());
        });
        self::assertSame($before + 1, $this->accessEpoch());
        self::assertSame('Renamed', $this->admin->table('access.acc_roles')->where('id', $role['id'])->value('name'));
        self::assertTrue($this->admin->table('integration.events')->where('event_id', $eventIds[0])->exists());
        $this->asRole($role, function () use ($role, $principals, $eventIds): void {
            $authorization = $this->pipeline()->prepare('access.role.edit', ['name'], input: ['name' => 'Discarded']);
            try {
                $this->app->make(AuthorityWriteRootPort::class)->run($authorization, static function (ConnectionInterface $db) use ($role): never {
                    $db->table('access.acc_roles')->where('id', $role['id'])->update(['name' => 'Discarded']);
                    throw new RuntimeException('fixture rollback');
                }, $principals, $this->event($role['id'], $eventIds[1], 2));
                self::fail('The write root did not propagate the rollback.');
            } catch (RuntimeException $error) {
                self::assertSame('fixture rollback', $error->getMessage());
            }
        });
        self::assertSame($before + 1, $this->accessEpoch());
        self::assertSame('Renamed', $this->admin->table('access.acc_roles')->where('id', $role['id'])->value('name'));
        self::assertFalse($this->admin->table('integration.events')->where('event_id', $eventIds[1])->exists());
    }

    private function event(string $role, string $id, int $sequence): \FlexChassis\Kernel\Events\EventEnvelope
    {
        return (new OutboxWriter(rejectFloats: true))->buildEnvelope($id, 'access.role.changed', 'crm-core', 'intra_account',
            self::ACCOUNT, self::COMPANY, 'company', self::COMPANY, 'human', self::ACTOR, $role,
            'access.role:'.$role, $sequence, $sequence, '00-'.str_repeat('a', 32).'-'.str_repeat('b', 16).'-01', ['role_id' => $role]);
    }
}

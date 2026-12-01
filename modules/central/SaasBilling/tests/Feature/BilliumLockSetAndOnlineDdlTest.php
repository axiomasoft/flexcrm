<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Tests\Feature;

use Billium\Core\Data\Runner\LockRequest;
use Billium\Core\Data\Runtime\Caller;
use Billium\Core\Database\OnlineDdl;
use Billium\Core\Enums\Runner\LockRank;
use Billium\Core\Enums\Runner\LockScope;
use Billium\Core\Internal\Runner\LockSet;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/BilliumSchemaAndPrivilegeAuditTest.php';

#[Group('postgres')]
final class BilliumLockSetAndOnlineDdlTest extends BilliumDatabaseTestCase
{
    public function test_lock_set_qualifies_installation_locks_in_billing(): void
    {
        $db = $this->owner();
        $db->beginTransaction();
        try {
            $ref = 'p82-lock-'.bin2hex(random_bytes(8));
            $id = $db->scalar('INSERT INTO billing.billium_installation_state (installation_ref) VALUES (?) RETURNING id', [$ref]);
            $locks = new LockSet(
                static fn (string $sql, array $bindings): array => array_column($db->select($sql, $bindings, false), 'lock_key'),
                new Caller('seller', 'test', $ref, 'actor'),
                'billing',
            );
            self::assertSame([$id], $locks->acquire(new LockRequest(
                LockRank::InstallationState,
                'billium_installation_state',
                [$id],
                shared: true,
                scope: LockScope::Installation,
            )));
        } finally {
            $db->rollBack();
        }
    }

    public function test_online_ddl_recovers_invalid_index_in_billing(): void
    {
        $db = $this->owner();
        $index = 'billium_p82_recovery_'.bin2hex(random_bytes(6));
        try {
            try {
                $db->statement("CREATE UNIQUE INDEX CONCURRENTLY {$index} ON billing.billium_event_contract (status)");
                self::fail('Expected duplicate seeded contract statuses.');
            } catch (QueryException $error) {
                self::assertSame('23505', $error->getCode());
            }
            $valid = static fn () => $db->scalar('SELECT indisvalid FROM pg_catalog.pg_index WHERE indexrelid = pg_catalog.to_regclass(?)', ['billing.'.$index]);
            self::assertFalse($valid());
            OnlineDdl::createIndexConcurrently(
                $db,
                $index,
                "CREATE INDEX CONCURRENTLY {$index} ON billing.billium_event_contract (status)",
                schema: 'billing',
            );
            self::assertTrue($valid());
            self::assertNull($db->scalar('SELECT pg_catalog.to_regclass(?)', ['public.'.$index]));
        } finally {
            $db->statement("DROP INDEX CONCURRENTLY IF EXISTS billing.{$index}");
        }
    }
}

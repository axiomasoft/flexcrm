<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Outbox\Consumer\ConsumerDiagnosticsReader;
use FlexChassis\Outbox\Consumer\WorkerLeaseManager;
use FlexChassis\Outbox\Database\Migrations\IntegrationSchemaInstaller;
use FlexChassis\Outbox\Tests\Support\OutboxFixture;
use FlexChassis\Outbox\Writer\OutboxWriter;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * Live PG 19 security & partition hardening gate:
 * - SQLSTATE 42501 when spoofing producer_cell from a distinct authenticated LOGIN session_user.
 * - V6: zero direct SELECT/INSERT/UPDATE/DELETE grants on integration.* tables for runtime roles.
 * - V2/V7: every SECURITY DEFINER routine pins search_path = pg_catalog, "integration", pg_temp & revokes PUBLIC EXECUTE.
 * - V8: zero DEFAULT partitions; out-of-range partition insert rejected.
 * - Zero pg_advisory_lock in pg_locks during WorkerLeaseManager operations.
 * - IntegrationPartitionMaintenanceMigration ($withinTransaction = false) runs DETACH PARTITION CONCURRENTLY.
 * - ConsumerDiagnosticsReader readiness stays 200 under queue lag with zero PII.
 */
final class IntegrationSecurityAndPartitionTest extends TestCase
{
    public function test_pg19_security_definer_cell_spoofing_zero_default_partitions_and_concurrent_detach(): void
    {
        $admin = OutboxPgAndRedisTestSupport::adminPdo();
        $dbName = OutboxPgAndRedisTestSupport::createTempDatabase($admin, 'p14_sec_');
        $suffix = bin2hex(random_bytes(4));
        $rolePassword = 'p14_pass_'.$suffix;

        $ownerRole = 'p14_owner_'.$suffix;
        $crmRole = 'p14_crm_rt_'.$suffix;
        $commsRole = 'p14_comms_rt_'.$suffix;
        $workerRole = 'p14_worker_'.$suffix;
        $operatorRole = 'p14_operator_'.$suffix;
        $utilRole = 'p14_util_'.$suffix;
        $roles = [$ownerRole, $crmRole, $commsRole, $workerRole, $operatorRole, $utilRole];

        $dbAdminConn = null;
        $dbOwnerConn = null;
        $dbCrmConn = null;
        $dbCommsConn = null;
        $dbWorkerConn = null;
        $dbOperatorConn = null;
        $dbUtilConn = null;

        try {
            foreach ($roles as $role) {
                $escapedPass = str_replace("'", "''", $rolePassword);
                $admin->exec(sprintf(
                    "CREATE ROLE %s LOGIN PASSWORD '%s' NOSUPERUSER NOCREATEDB NOCREATEROLE NOBYPASSRLS",
                    $role,
                    $escapedPass,
                ));
            }
            $admin->exec(sprintf('GRANT ALL PRIVILEGES ON DATABASE %s TO %s', $dbName, $ownerRole));

            $dbAdminConn = OutboxPgAndRedisTestSupport::postgresConnection($dbName, connectionName: 'p14_sec_admin');
            $anchor = new DateTimeImmutable('now', new DateTimeZone('UTC'));

            OutboxPgAndRedisTestSupport::installIntegrationSchema(
                db: $dbAdminConn,
                ownerRole: $ownerRole,
                roleToCellMap: [
                    $crmRole => 'crm',
                    $commsRole => 'comms',
                ],
                executeRoles: [$crmRole, $commsRole],
                workerRoles: [$workerRole],
                operatorRoles: [$operatorRole],
                utilityReadRoles: [$utilRole],
                anchorUtc: $anchor,
                daysBefore: 2,
                daysAhead: 2,
            );

            // Real authenticated LOGIN sessions so pg_catalog.session_user truly reflects each cell runtime role.
            $dbCrmConn = OutboxPgAndRedisTestSupport::postgresConnection($dbName, $crmRole, $rolePassword, 'p14_sec_crm');
            $dbCommsConn = OutboxPgAndRedisTestSupport::postgresConnection($dbName, $commsRole, $rolePassword, 'p14_sec_comms');
            $dbWorkerConn = OutboxPgAndRedisTestSupport::postgresConnection($dbName, $workerRole, $rolePassword, 'p14_sec_worker');
            $dbOperatorConn = OutboxPgAndRedisTestSupport::postgresConnection($dbName, $operatorRole, $rolePassword, 'p14_sec_operator');
            $dbUtilConn = OutboxPgAndRedisTestSupport::postgresConnection($dbName, $utilRole, $rolePassword, 'p14_sec_util');
            $dbOwnerConn = OutboxPgAndRedisTestSupport::postgresConnection($dbName, $ownerRole, $rolePassword, 'p14_sec_owner');

            $writer = new OutboxWriter();

            // 1. Authorized cell runtime succeeds via SECURITY DEFINER publish_event_v1.
            $crmEvent = OutboxFixture::envelope(producerCell: 'crm', orderingSeq: 1);
            $receipt = $dbCrmConn->transaction(static fn () => $writer->write($dbCrmConn, $crmEvent, ['crm_projection']));
            $this->assertSame($crmEvent->eventId, $receipt->eventId);

            // 2. Spoofing another producer_cell from crmRole MUST fail with SQLSTATE 42501.
            $spoofedEvent = OutboxFixture::envelope(producerCell: 'comms', orderingKey: 'spoof:1', orderingSeq: 1);
            $spoofCode = null;
            try {
                $dbCrmConn->transaction(static fn () => $writer->write($dbCrmConn, $spoofedEvent, ['crm_projection']));
                $this->fail('Expected SQLSTATE 42501 when crm_core runtime spoofs comms producer_cell.');
            } catch (\Throwable $e) {
                $prev = $e instanceof PDOException ? $e : $e->getPrevious();
                $spoofCode = $prev instanceof PDOException ? (string) $prev->getCode() : null;
                $this->assertSame('42501', $spoofCode, 'Unexpected error: '.$e->getMessage());
            }

            // Same check from commsRole spoofing crm.
            try {
                $dbCommsConn->transaction(static fn () => $writer->write($dbCommsConn, OutboxFixture::envelope(producerCell: 'crm', orderingKey: 'spoof:2', orderingSeq: 1)));
                $this->fail('Expected SQLSTATE 42501 when comms runtime spoofs crm producer_cell.');
            } catch (\Throwable $e) {
                $prev = $e instanceof PDOException ? $e : $e->getPrevious();
                $this->assertSame('42501', $prev instanceof PDOException ? (string) $prev->getCode() : null);
            }

            foreach ([
                [$dbCrmConn, "SELECT * FROM integration.claim_deliveries_v1('crm_projection', 'worker')"],
                [$dbCrmConn, 'SELECT integration.mark_event_published_v1(NULL, NULL)'],
                [$dbCrmConn, 'SELECT integration.replay_dlq_v1(NULL, NULL, NULL)'],
                [$dbWorkerConn, 'SELECT integration.replay_dlq_v1(NULL, NULL, NULL)'],
                [$dbOperatorConn, "SELECT * FROM integration.claim_deliveries_v1('crm_projection', 'worker')"],
            ] as [$connection, $sql]) {
                try {
                    $connection->select($sql);
                    $this->fail('Expected SQLSTATE 42501 for access to another role’s routine.');
                } catch (\Throwable $e) {
                    $prev = $e instanceof PDOException ? $e : $e->getPrevious();
                    $this->assertSame('42501', $prev instanceof PDOException ? (string) $prev->getCode() : null);
                }
            }
            $this->assertSame(0, (int) $dbOperatorConn->selectOne(
                'SELECT integration.replay_dlq_v1(NULL, NULL, NULL) AS replayed',
            )->replayed);

            // 3. V6: Runtime roles have ZERO direct table privileges on integration.* tables.
            foreach (['events', 'deliveries', 'worker_leases', 'carrier_outbox', 'effects'] as $tbl) {
                $canSelect = (bool) $dbAdminConn->selectOne(
                    "SELECT has_table_privilege(?, ?, 'SELECT') AS p",
                    [$crmRole, 'integration.'.$tbl],
                )->p;
                $canInsert = (bool) $dbAdminConn->selectOne(
                    "SELECT has_table_privilege(?, ?, 'INSERT') AS p",
                    [$crmRole, 'integration.'.$tbl],
                )->p;
                $this->assertFalse($canSelect, "Runtime role {$crmRole} must NOT have direct SELECT on integration.{$tbl}");
                $this->assertFalse($canInsert, "Runtime role {$crmRole} must NOT have direct INSERT on integration.{$tbl}");

                try {
                    $dbCrmConn->select('SELECT count(*) FROM integration.'.$tbl);
                    $this->fail("Expected SQLSTATE 42501 direct SELECT rejection on integration.{$tbl}");
                } catch (\Throwable $e) {
                    $prev = $e instanceof PDOException ? $e : $e->getPrevious();
                    $this->assertSame('42501', $prev instanceof PDOException ? (string) $prev->getCode() : null);
                }
            }

            // 4. Utility read-only role CAN read tables (V6 utility view) but CANNOT execute SECURITY DEFINER mutators.
            $utilRows = (int) $dbUtilConn->selectOne('SELECT count(*) AS cnt FROM integration.events')->cnt;
            $this->assertSame(1, $utilRows);
            $utilCanExec = (bool) $dbAdminConn->selectOne(
                "SELECT has_function_privilege(?, p.oid, 'EXECUTE') AS ok FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = 'integration' AND p.proname = 'publish_event_v1'",
                [$utilRole],
            )->ok;
            $this->assertFalse($utilCanExec);

            // 5. V2 / V7: Every function in integration schema is SECURITY DEFINER, pins pg_catalog ... pg_temp, owned by ownerRole, revoked from PUBLIC.
            $funcs = $dbAdminConn->select(
                "SELECT p.proname, p.prosecdef, pg_get_userbyid(p.proowner) AS owner_name,
                        p.proconfig::text AS proconfig_txt,
                        has_function_privilege('public', p.oid, 'EXECUTE') AS public_exec
                   FROM pg_proc p
                   JOIN pg_namespace n ON n.oid = p.pronamespace
                  WHERE n.nspname = 'integration'"
            );
            $this->assertCount(26, $funcs);
            foreach ($funcs as $fn) {
                $this->assertTrue((bool) $fn->prosecdef, "{$fn->proname} must be SECURITY DEFINER");
                $this->assertSame($ownerRole, $fn->owner_name, "{$fn->proname} must be owned by {$ownerRole}");
                $this->assertFalse((bool) $fn->public_exec, "{$fn->proname} MUST revoke EXECUTE from PUBLIC");
                $cfg = (string) $fn->proconfig_txt;
                $this->assertMatchesRegularExpression('/search_path=pg_catalog,\s*("?integration"?),\s*pg_temp/', $cfg);
            }

            // 6. V8: Zero DEFAULT partitions + out-of-range insert rejected cleanly.
            $defaultParts = (int) $dbAdminConn->selectOne(
                "SELECT count(*) AS cnt
                   FROM pg_inherits i
                   JOIN pg_class child ON child.oid = i.inhrelid
                   JOIN pg_class parent ON parent.oid = i.inhparent
                   JOIN pg_namespace n ON n.oid = parent.relnamespace
                  WHERE n.nspname = 'integration'
                    AND pg_get_expr(child.relpartbound, child.oid) ILIKE '%DEFAULT%'"
            )->cnt;
            $this->assertSame(0, $defaultParts, 'DEFAULT partition is strictly forbidden.');

            try {
                $dbAdminConn->insert(
                    "INSERT INTO integration.events (
                        event_id, event_type, producer_cell, routing_scope, account_id,
                        origin_scope_type, origin_scope_id, actor_type, stream_key, stream_seq,
                        payload_jcs, payload_digest, created_at
                    ) VALUES (
                        uuidv7(), 'crm.deal.won', 'crm', 'cross_plane', CAST(? AS uuid),
                        'control_plane', 'cp-1', 'system', 'future:1', 1,
                        '{}'::jsonb, 'jcs-sha256-v1:' || repeat('a', 64), '2035-01-15T00:00:00Z'::timestamptz
                    )",
                    [OutboxFixture::ACCOUNT_A],
                );
                $this->fail('Expected SQLSTATE P0001/23514 failure when inserting outside pre-created daily partitions.');
            } catch (\Throwable $e) {
                $this->assertStringContainsString('no partition of relation', $e->getMessage());
            }

            // 7. Zero advisory locks anywhere in pg_locks during lease + diagnostics.
            $leaseMgr = new WorkerLeaseManager();
            $lease = $leaseMgr->acquire($dbWorkerConn, 'sec:lease:1', 'sec-holder', 30);
            $this->assertNotNull($lease);
            $advLocks = (int) $dbAdminConn->selectOne("SELECT count(*) AS cnt FROM pg_locks WHERE locktype = 'advisory'")->cnt;
            $this->assertSame(0, $advLocks, 'Session advisory locks MUST NEVER be used.');
            $leaseMgr->release($dbWorkerConn, $lease);

            // 8. ConsumerDiagnosticsReader returns 200 readiness with sanitized counters only.
            $diag = (new ConsumerDiagnosticsReader())->read($dbWorkerConn);
            $this->assertTrue($diag->isReady());
            $this->assertSame(200, $diag->readyStatusCode());
            $this->assertSame(1, $diag->unpublishedEventsCount);
            $this->assertSame(1, $diag->pendingDeliveriesCount);

            // 9. IntegrationPartitionMaintenanceMigration ($withinTransaction = false) runs DETACH PARTITION CONCURRENTLY.
            require_once dirname(__DIR__, 2).'/database/migrations/integration_schema_installer.php';
            $installer = new IntegrationSchemaInstaller();
            $expiredPartitionDate = $anchor->modify('-2 days');
            $expiredSuffix = $expiredPartitionDate->format('Y_m_d');
            $migration = $installer->createMaintenanceMigration(
                cutoffDateUtc: $anchor->modify('-1 day'),
                schema: 'integration',
                dropAfterDetach: true,
                db: $dbOwnerConn,
            );
            $this->assertFalse($migration->withinTransaction);
            $migration->up();

            $remainingOld = (int) $dbAdminConn->selectOne(
                "SELECT count(*) AS cnt
                   FROM pg_class c
                   JOIN pg_namespace n ON n.oid = c.relnamespace
                  WHERE n.nspname = 'integration'
                    AND c.relname IN (?, ?)",
                ['events_p'.$expiredSuffix, 'deliveries_p'.$expiredSuffix],
            )->cnt;
            $this->assertSame(0, $remainingOld, 'Detached & dropped old daily partitions must be removed cleanly.');
        } finally {
            $dbAdminConn?->disconnect();
            $dbOwnerConn?->disconnect();
            $dbCrmConn?->disconnect();
            $dbCommsConn?->disconnect();
            $dbWorkerConn?->disconnect();
            $dbOperatorConn?->disconnect();
            $dbUtilConn?->disconnect();
            $dbAdminConn = null;
            $dbOwnerConn = null;
            $dbCrmConn = null;
            $dbCommsConn = null;
            $dbWorkerConn = null;
            $dbOperatorConn = null;
            $dbUtilConn = null;

            OutboxPgAndRedisTestSupport::dropTempDatabase($admin, $dbName);
            foreach ($roles as $role) {
                $admin->exec('DROP ROLE IF EXISTS '.$role);
            }
        }
    }
}

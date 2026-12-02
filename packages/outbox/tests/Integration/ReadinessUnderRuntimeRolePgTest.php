<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Tests\Integration;

use FlexChassis\Outbox\Consumer\ConsumerDiagnosticsReader;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * Mandatory PG 19 regression test for Bug #15:
 * - Unprivileged HTTP runtime role (`publisherRoles`) can invoke `integration.consumer_diagnostics_v1()`
 *   so `/ready` returns 200.
 * - Least-privilege invariant remains intact: the same role receives SQLSTATE 42501 on direct
 *   `SELECT * FROM integration.events`.
 */
final class ReadinessUnderRuntimeRolePgTest extends TestCase
{
    public function test_runtime_role_can_call_consumer_diagnostics_but_is_denied_direct_table_select(): void
    {
        $admin = OutboxPgAndRedisTestSupport::adminPdo();
        $dbName = OutboxPgAndRedisTestSupport::createTempDatabase($admin, 'e14_bug15_');
        $suffix = bin2hex(random_bytes(4));
        $password = 'e14_pass_'.$suffix;

        $ownerRole = 'e14_owner_'.$suffix;
        $runtimeRole = 'e14_app_rt_'.$suffix;
        $probeRole = 'e14_probe_'.$suffix;
        $roles = [$ownerRole, $runtimeRole, $probeRole];

        $adminConn = null;
        $runtimeConn = null;
        $probeConn = null;

        try {
            $escapedPass = str_replace("'", "''", $password);
            foreach ($roles as $role) {
                $admin->exec(sprintf(
                    "CREATE ROLE %s LOGIN PASSWORD '%s' NOSUPERUSER NOCREATEDB NOCREATEROLE NOBYPASSRLS",
                    $role,
                    $escapedPass,
                ));
            }
            $admin->exec(sprintf('GRANT ALL PRIVILEGES ON DATABASE %s TO %s', $dbName, $ownerRole));

            $adminConn = OutboxPgAndRedisTestSupport::postgresConnection($dbName, connectionName: 'e14_b15_admin');
            OutboxPgAndRedisTestSupport::installIntegrationSchema(
                db: $adminConn,
                ownerRole: $ownerRole,
                roleToCellMap: [$runtimeRole => 'core'],
                executeRoles: [$runtimeRole],
                readinessRoles: [$probeRole],
            );

            $runtimeConn = OutboxPgAndRedisTestSupport::postgresConnection($dbName, $runtimeRole, $password, 'e14_b15_rt');
            $probeConn = OutboxPgAndRedisTestSupport::postgresConnection($dbName, $probeRole, $password, 'e14_b15_probe');

            // Positive: publisher/HTTP runtime role succeeds on consumer_diagnostics_v1()
            $diagRuntime = (new ConsumerDiagnosticsReader())->read($runtimeConn);
            $this->assertTrue($diagRuntime->isReady());
            $this->assertSame(200, $diagRuntime->readyStatusCode());

            // Positive: dedicated readiness probe role succeeds on consumer_diagnostics_v1()
            $diagProbe = (new ConsumerDiagnosticsReader())->read($probeConn);
            $this->assertTrue($diagProbe->isReady());
            $this->assertSame(200, $diagProbe->readyStatusCode());

            // Verify statement_timeout = '2s' is configured on consumer_diagnostics_v1()
            $fnCfg = $adminConn->selectOne(
                "SELECT p.proconfig::text AS cfg, p.provolatile
                   FROM pg_catalog.pg_proc p
                   JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
                  WHERE n.nspname = 'integration' AND p.proname = 'consumer_diagnostics_v1'",
            );
            $this->assertSame('s', $fnCfg->provolatile, 'consumer_diagnostics_v1() must be STABLE.');
            $this->assertStringContainsString('statement_timeout=2s', (string) $fnCfg->cfg);

            // Negative: direct SELECT on integration.events fails with SQLSTATE 42501 for both roles
            foreach ([$runtimeConn, $probeConn] as $conn) {
                try {
                    $conn->select('SELECT * FROM integration.events');
                    $this->fail('Expected SQLSTATE 42501 permission denied on direct integration.events SELECT.');
                } catch (\Throwable $e) {
                    $prev = $e instanceof PDOException ? $e : $e->getPrevious();
                    $this->assertSame('42501', $prev instanceof PDOException ? (string) $prev->getCode() : null);
                }
            }
        } finally {
            $adminConn?->disconnect();
            $runtimeConn?->disconnect();
            $probeConn?->disconnect();
            $adminConn = null;
            $runtimeConn = null;
            $probeConn = null;

            OutboxPgAndRedisTestSupport::dropTempDatabase($admin, $dbName);
            foreach ($roles as $role) {
                $admin->exec('DROP ROLE IF EXISTS '.$role);
            }
        }
    }
}

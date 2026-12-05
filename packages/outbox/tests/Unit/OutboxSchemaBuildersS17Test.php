<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Outbox\Database\Migrations\IntegrationSchemaInstaller;
use FlexChassis\Outbox\Intent\CustodyStateMap;
use FlexChassis\Outbox\Schema\GrantDdlBuilder;
use FlexChassis\Outbox\Schema\OutboxRoleMap;
use FlexChassis\Outbox\Schema\OutboxSchemaConfig;
use FlexChassis\Outbox\Schema\PartitionMaintainer;
use FlexChassis\Outbox\Schema\RoutineDdlBuilder;
use FlexChassis\Outbox\Schema\SchemaDdlBuilder;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Verifies PSR-4 Outbox schema builders, S17 neutrality, Bug #14/#15/#16 DDL contracts,
 * and strict validation in OutboxSchemaConfig, OutboxRoleMap, and CustodyStateMap.
 */
final class OutboxSchemaBuildersS17Test extends TestCase
{
    public function test_builders_generate_parameterized_s17_clean_ddl_routines_and_grants(): void
    {
        $states = new CustodyStateMap(
            initialStatus: 'queued',
            inProgressStatus: 'dispatching',
            uncertainStatus: 'ambiguous',
            successStatus: 'settled',
            failureStatus: 'rejected',
            extraAllowedStatuses: ['archived_ok'],
            terminalSuccessStatuses: ['settled', 'archived_ok'],
        );

        $config = new OutboxSchemaConfig(
            schema: 'custom_outbox',
            scopeColumn: 'workspace_id',
            allowedOriginScopeTypes: ['control_plane', 'account', 'workspace', 'branch'],
            custodyStates: $states,
            maxAttempts: 9,
        );

        $roleMap = new OutboxRoleMap(
            roleToCellMap: [
                'app_http_role' => 'core',
                'billing_http_role' => 'billing',
            ],
            publisherRoles: ['app_http_role', 'billing_http_role'],
            workerRoles: ['app_worker_role'],
            operatorRoles: ['ops_role'],
            readinessRoles: ['health_probe_role'],
            utilityReadRoles: ['readonly_audit_role'],
            ownerRole: 'schema_owner_role',
            migratorRole: 'schema_migrator_role',
            maintenanceRole: 'schema_maint_role',
        );

        $tablesSql = (new SchemaDdlBuilder())->buildTablesSql($config);
        $routinesSql = (new RoutineDdlBuilder())->buildRoutinesSql($config, $roleMap);
        $grantsSql = (new GrantDdlBuilder())->buildOwnershipAndGrantsSql($config, $roleMap);
        $partSql = (new PartitionMaintainer())->buildDailyPartitionsSql(
            $config,
            new DateTimeImmutable('2026-12-01T00:00:00Z', new DateTimeZone('UTC')),
            daysBefore: 1,
            daysAhead: 1,
            ownerRole: 'schema_owner_role',
        );

        // S17-3: Custom scopeColumn & originScopeTypes, zero company_id
        $this->assertStringContainsString('"workspace_id" uuid NULL', $tablesSql);
        $this->assertStringContainsString("'workspace', 'branch'", $tablesSql);
        $this->assertStringNotContainsString('company_id', $tablesSql);

        // S17-6: Custom CustodyStateMap in effects table & finalize_effect_cas_v1
        $this->assertStringContainsString("DEFAULT 'queued'", $tablesSql);
        $this->assertStringContainsString("'settled', 'rejected', 'archived_ok'", $tablesSql);
        $this->assertStringContainsString("WHEN p_target_status IN ('settled', 'archived_ok')", $routinesSql);
        $this->assertStringNotContainsString('mark_recorded', $tablesSql.$routinesSql);
        $this->assertStringNotContainsString('archive_completed', $tablesSql.$routinesSql);

        // Bug #14: release_delivery_v1 & claim_deliveries_v1 close events.published_at.
        // The claim sweep is capped at v_safe_limit in lease_expires_at order (existing leased index)
        // and must not loop one event lock per backlog row. maxAttempts is parameterized (9 here).
        $this->assertStringContainsString('release_delivery_v1(', $routinesSql);
        $this->assertStringContainsString('WITH picked AS MATERIALIZED', $routinesSql);
        $this->assertStringContainsString('ORDER BY d.lease_expires_at ASC', $routinesSql);
        $this->assertStringContainsString('LIMIT v_safe_limit', $routinesSql);
        $this->assertStringContainsString('FOR UPDATE OF d SKIP LOCKED', $routinesSql);
        $this->assertStringContainsString('SELECT DISTINCT dlq_expired.event_created_at, dlq_expired.event_id', $routinesSql);
        $this->assertStringContainsString('ORDER BY e.created_at ASC, e.event_id ASC', $routinesSql);
        $this->assertStringContainsString('AND d.attempts >= 9', $routinesSql);
        $this->assertStringNotContainsString('FOR v_dlq_event IN', $routinesSql);

        // Upgrade-safe DROP FUNCTION IF EXISTS before CREATE OR REPLACE for changed signatures / RETURNS TABLE
        foreach ([
            'publish_event_v1(uuid, text, text, text, text, bigint, uuid, uuid, text, text, text, uuid, uuid, bigint, jsonb, varchar, varchar, uuid, uuid, timestamptz, jsonb, text[], integer)',
            'enqueue_outbox_v1(uuid, text, text, text, text, bigint, uuid, uuid, text, text, text, uuid, uuid, bigint, jsonb, varchar, varchar, uuid, uuid, timestamptz, jsonb, integer)',
            'claim_deliveries_v1(text, text, integer, integer, text, bigint)',
            'claim_intents_v1(text, integer, integer)',
        ] as $sig) {
            $dropPos = strpos($routinesSql, "DROP FUNCTION IF EXISTS \"custom_outbox\".{$sig};");
            $fnName = substr($sig, 0, (int) strpos($sig, '('));
            $createPos = strpos($routinesSql, "CREATE OR REPLACE FUNCTION \"custom_outbox\".{$fnName}(");
            $this->assertNotFalse($dropPos, "Missing DROP FUNCTION IF EXISTS for {$fnName}");
            $this->assertNotFalse($createPos, "Missing CREATE OR REPLACE FUNCTION for {$fnName}");
            $this->assertLessThan($createPos, $dropPos);
        }

        // Bug #15: consumer_diagnostics_v1 has statement_timeout='2s' and GRANT EXECUTE to readiness + publisher roles
        $this->assertStringContainsString("SET statement_timeout = '2s'", $routinesSql);
        $this->assertMatchesRegularExpression(
            '/GRANT EXECUTE ON FUNCTION "custom_outbox"\.consumer_diagnostics_v1\(\) TO .*"health_probe_role".*"app_http_role".*"billing_http_role"/',
            $grantsSql,
        );
        $this->assertStringContainsString('REVOKE ALL ON ALL TABLES IN SCHEMA "custom_outbox" FROM PUBLIC;', $grantsSql);

        // Bug #16 + #13: transition_intent_v1 lock-then-clock CTE & NULL preservation; claim_intents_v1 is_expired
        $this->assertStringContainsString('WITH locked_intent AS MATERIALIZED', $routinesSql);
        $this->assertStringContainsString('AND li.lease_expires_at > pg_catalog.clock_timestamp()', $routinesSql);
        $this->assertStringContainsString('WHEN p_error_redacted IS NULL THEN NULL', $routinesSql);
        $this->assertStringContainsString('is_expired boolean', $routinesSql);

        // S07: Every SECURITY DEFINER routine pins search_path = pg_catalog, "custom_outbox", pg_temp
        $definerCount = preg_match_all('/SECURITY DEFINER/', $routinesSql);
        $pinnedCount = preg_match_all('/SET search_path = pg_catalog, "custom_outbox", pg_temp/', $routinesSql);
        $this->assertSame(26, $definerCount);
        $this->assertSame($definerCount, $pinnedCount);

        // PartitionMaintainer emits zero DEFAULT partitions
        $this->assertStringContainsString('events_p2026_12_01', $partSql);
        $this->assertStringContainsString('deliveries_p2026_12_01', $partSql);
        $this->assertStringNotContainsString('DEFAULT', $partSql);
    }

    public function test_role_map_and_legacy_facade_reject_empty_role_to_cell_map(): void
    {
        require_once dirname(__DIR__, 2).'/database/migrations/integration_schema_installer.php';

        try {
            new OutboxRoleMap([]);
            $this->fail('Expected OutboxRoleMap to reject empty roleToCellMap.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $installer = new IntegrationSchemaInstaller();
        $this->expectException(InvalidArgumentException::class);
        $installer->installSql(roleToCellMap: null);
    }

    public function test_schema_config_rejects_scope_column_colliding_with_returns_table_columns(): void
    {
        foreach ([
            'attempts',
            'event_id',
            'delivery_id',
            'delivery_created_at',
            'event_created_at',
            'out_of_order_deferrals',
            'lease_token',
            'lease_expires_at',
            'last_acked_seq',
            'min_other_active_seq',
        ] as $reserved) {
            try {
                new OutboxSchemaConfig(scopeColumn: $reserved);
                $this->fail(sprintf('Expected OutboxSchemaConfig to reject reserved column "%s".', $reserved));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}

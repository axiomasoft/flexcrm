<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Repositories;

use FlexCrm\Modules\Provisioning\Application\Ports\FleetMigrationRepositoryPort;
use InvalidArgumentException;
use PDO;
use RuntimeException;

final class PostgresFleetMigrationRepository implements FleetMigrationRepositoryPort
{
    private const int CLAIM_SECONDS = 300;

    private const string ACCOUNT_QUERY = <<<'SQL'
        SELECT r.account_id, r.cluster_id, r.database_name, r.incarnation, r.direct_dsn_ref, r.route_state,
               s.status AS state_status, s.applied_release_tag, s.last_incarnation, s.drift_detected
          FROM provisioning.cp_control_routes r
          LEFT JOIN provisioning.cp_schema_states s ON s.account_id = r.account_id
        SQL;

    public function fetchMigration(object $controlConnection, string $releaseTag): ?array
    {
        $pdo = self::pdo($controlConnection);
        $stmt = $pdo->prepare(<<<'SQL'
            SELECT id, release_tag, phase, template_version,
                   pg_catalog.encode(target_schema_digest, 'hex') AS target_digest_hex,
                   status, max_concurrency_cell, iops_budget_pct, lock_timeout_ms,
                   (stats_json - '_claim' - '_claim_until')::text AS stats_json_text,
                   CASE WHEN (stats_json->>'_claim_until')::timestamptz > clock_timestamp()
                        THEN stats_json->>'_claim' END AS claim
              FROM provisioning.cp_fleet_migrations
             WHERE release_tag = ?
            SQL);
        $stmt->execute([$releaseTag]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $stats = json_decode((string) ($row['stats_json_text'] ?? '{}'), true, 512, JSON_THROW_ON_ERROR);
        $row['stats'] = is_array($stats) ? $stats : [];

        return $row;
    }

    public function insertMigration(
        object $controlConnection,
        string $id,
        string $releaseTag,
        string $phase,
        int $templateVersion,
        string $targetSchemaDigestHex,
        int $concurrency,
        int $iopsBudget,
        int $lockTimeoutMs,
        array $stats,
    ): void {
        $pdo = self::pdo($controlConnection);
        $encodedStats = json_encode($stats === [] ? (object) [] : $stats, JSON_THROW_ON_ERROR);
        $stmt = $pdo->prepare(<<<'SQL'
            INSERT INTO provisioning.cp_fleet_migrations (
                id, release_tag, phase, template_version, target_schema_digest,
                status, max_concurrency_cell, iops_budget_pct, lock_timeout_ms, stats_json
            ) VALUES (
                ?, ?, ?, ?, pg_catalog.decode(?, 'hex'),
                'pending', ?, ?, ?, ?::jsonb
            ) ON CONFLICT (release_tag) DO NOTHING
            SQL);
        $stmt->execute([
            $id, $releaseTag, $phase, $templateVersion, $targetSchemaDigestHex,
            $concurrency, $iopsBudget, $lockTimeoutMs, $encodedStats,
        ]);
    }

    public function claim(object $controlConnection, array $migration): ?string
    {
        $pdo = self::pdo($controlConnection);
        if ($pdo->inTransaction()) {
            throw new RuntimeException('Fleet execution requires an autocommit control connection.');
        }
        $token = bin2hex(random_bytes(16));
        $stmt = $pdo->prepare(<<<'SQL'
            UPDATE provisioning.cp_fleet_migrations
               SET stats_json = stats_json || pg_catalog.jsonb_build_object(
                   '_claim', ?::text, '_claim_until', clock_timestamp() + ?::integer * interval '1 second')
             WHERE id = ? AND status = ?
               AND COALESCE((stats_json->>'_claim_until')::timestamptz <= clock_timestamp(), true)
               AND pg_catalog.pg_try_advisory_xact_lock(6051, pg_catalog.hashtext(id::text))
            RETURNING id
            SQL);
        $stmt->execute([$token, self::CLAIM_SECONDS, $migration['id'], $migration['status']]);

        return $stmt->fetch(PDO::FETCH_ASSOC) !== false ? $token : null;
    }

    public function releaseClaim(object $controlConnection, string $migrationId, string $claim): void
    {
        $pdo = self::pdo($controlConnection);
        $stmt = $pdo->prepare(<<<'SQL'
            UPDATE provisioning.cp_fleet_migrations
               SET stats_json = stats_json - '_claim' - '_claim_until'
             WHERE id = ? AND stats_json->>'_claim' = ?
            SQL);
        $stmt->execute([$migrationId, $claim]);
    }

    public function updateMigrationStatus(
        object $controlConnection,
        string $migrationId,
        string $status,
        array $stats,
        ?string $completedAt = null,
        string $claim = '',
    ): void {
        $pdo = self::pdo($controlConnection);
        $encoded = json_encode($stats === [] ? (object) [] : $stats, JSON_THROW_ON_ERROR);
        $stmt = $pdo->prepare(<<<'SQL'
            UPDATE provisioning.cp_fleet_migrations
               SET status = ?,
                   stats_json = ?::jsonb || pg_catalog.jsonb_build_object(
                       '_claim', ?::text, '_claim_until', clock_timestamp() + ?::integer * interval '1 second'),
                   updated_at = CURRENT_TIMESTAMP,
                   completed_at = COALESCE(?::timestamptz, completed_at)
             WHERE id = ? AND stats_json->>'_claim' = ?
               AND (stats_json->>'_claim_until')::timestamptz > clock_timestamp()
            RETURNING id
            SQL);
        $stmt->execute([$status, $encoded, $claim, self::CLAIM_SECONDS, $completedAt, $migrationId, $claim]);
        if ($stmt->fetch(PDO::FETCH_ASSOC) === false) {
            throw new RuntimeException('Fleet migration lost its execution claim.');
        }
    }

    public function loadEligibleAccounts(object $controlConnection): array
    {
        return self::pdo($controlConnection)->query(self::ACCOUNT_QUERY."
             WHERE r.route_state = 'active' AND s.status IS DISTINCT FROM 'dormant_behind'
             ORDER BY r.account_id")->fetchAll(PDO::FETCH_ASSOC);
    }

    public function loadAccount(object $controlConnection, string $accountId): ?array
    {
        $stmt = self::pdo($controlConnection)->prepare(self::ACCOUNT_QUERY.' WHERE r.account_id = ?');
        $stmt->execute([$accountId]);
        $target = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($target) ? $target : null;
    }

    public function ensureSchemaStateRow(object $controlConnection, array $target, array $migration): void
    {
        $stmt = self::pdo($controlConnection)->prepare(<<<'SQL'
            INSERT INTO provisioning.cp_schema_states (
                account_id, current_template_version, applied_release_tag, last_incarnation,
                schema_digest, drift_detected, last_migration_id, status
            ) VALUES (
                ?, ?, ?, ?, pg_catalog.decode(?, 'hex'), false, ?, 'migrating'
            )
            ON CONFLICT (account_id) DO UPDATE
                SET status = 'migrating',
                    last_migration_id = EXCLUDED.last_migration_id
            SQL);
        $stmt->execute([
            $target['account_id'], (int) $migration['template_version'], (string) $migration['release_tag'],
            (string) $target['incarnation'], str_repeat('0', 64), $migration['id'],
        ]);
    }

    public function incrementLockTimeoutRetry(object $controlConnection, string $accountId): void
    {
        $stmt = self::pdo($controlConnection)->prepare(<<<'SQL'
            UPDATE provisioning.cp_schema_states
               SET lock_timeout_retries = lock_timeout_retries + 1
             WHERE account_id = ?
            SQL);
        $stmt->execute([$accountId]);
    }

    public function markTargetFailed(object $controlConnection, string $accountId, string $migrationId): void
    {
        $stmt = self::pdo($controlConnection)->prepare(<<<'SQL'
            UPDATE provisioning.cp_schema_states
               SET status = 'failed',
                   last_migration_id = ?,
                   last_verified_at = CURRENT_TIMESTAMP
             WHERE account_id = ?
            SQL);
        $stmt->execute([$migrationId, $accountId]);
    }

    public function recordTargetResult(
        object $controlConnection,
        array $target,
        int $templateVersion,
        string $releaseTag,
        string $incarnation,
        string $digestHex,
        bool $driftDetected,
        string $migrationId,
        string $status,
    ): bool {
        // Preserve previously committed version/release/timestamp when rolling back on drift.
        $stmt = self::pdo($controlConnection)->prepare(<<<'SQL'
            WITH params(tpl_ver, rel_tag, inc, dig_hex, is_drift, mig_id, new_status) AS (
                VALUES (?::integer, ?::text, ?::varchar, ?::text, ?::boolean, ?::uuid, ?::text)
            )
            UPDATE provisioning.cp_schema_states s
               SET current_template_version = CASE WHEN p.is_drift THEN s.current_template_version ELSE p.tpl_ver END,
                   applied_release_tag = CASE WHEN p.is_drift THEN s.applied_release_tag ELSE p.rel_tag END,
                   last_incarnation = p.inc,
                   schema_digest = pg_catalog.decode(p.dig_hex, 'hex'),
                   drift_detected = p.is_drift,
                   last_migration_id = p.mig_id,
                   status = p.new_status,
                   last_migrated_at = CASE WHEN p.is_drift THEN s.last_migrated_at ELSE CURRENT_TIMESTAMP END,
                   last_verified_at = CURRENT_TIMESTAMP
              FROM params p
             WHERE s.account_id = ?
               AND (s.last_migration_id = ? OR s.status = 'dormant_behind')
               AND EXISTS (
                   SELECT 1 FROM provisioning.cp_control_routes r
                    WHERE r.account_id = s.account_id AND r.route_state = 'active'
                      AND r.cluster_id = ? AND r.database_name = ? AND r.incarnation = ? AND r.direct_dsn_ref = ?
               )
            RETURNING s.account_id
            SQL);
        $stmt->execute([
            $templateVersion, $releaseTag, $incarnation, $digestHex, $driftDetected ? 'true' : 'false',
            $migrationId, $status, $target['account_id'], $migrationId,
            $target['cluster_id'], $target['database_name'], $incarnation, $target['direct_dsn_ref'],
        ]);

        return $stmt->fetch(PDO::FETCH_ASSOC) !== false;
    }

    private static function pdo(object $connection): PDO
    {
        if (!$connection instanceof PDO) {
            throw new InvalidArgumentException('PostgresFleetMigrationRepository requires a PDO connection.');
        }

        return $connection;
    }
}

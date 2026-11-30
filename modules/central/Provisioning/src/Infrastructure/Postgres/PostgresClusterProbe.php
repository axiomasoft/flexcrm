<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Postgres;

use PDO;
use RuntimeException;

/**
 * Low-level PostgreSQL 19 cluster and database lifecycle probes used by TenantDatabaseCloner.
 */
final class PostgresClusterProbe
{
    public static function systemIdentifier(PDO $management): string
    {
        $identifier = $management->query('SELECT system_identifier::text FROM pg_catalog.pg_control_system()')->fetchColumn();
        if (!is_string($identifier) || preg_match('/\A[0-9]{1,20}\z/', $identifier) !== 1) {
            throw new RuntimeException('Cannot establish the direct PostgreSQL cluster identity.');
        }

        return $identifier;
    }

    /** @return array{pid: int, started: string} */
    public static function backend(PDO $pdo): array
    {
        $backend = $pdo->query(<<<'SQL'
            SELECT pid, backend_start::text AS started
              FROM pg_catalog.pg_stat_activity WHERE pid = pg_catalog.pg_backend_pid()
            SQL)->fetch(PDO::FETCH_ASSOC);
        if (!is_array($backend) || !is_string($backend['started'])) {
            throw new RuntimeException('Cannot establish the direct PostgreSQL backend identity.');
        }

        return ['pid' => (int) $backend['pid'], 'started' => $backend['started']];
    }

    /** @param array{pid: int, started: string} $backend */
    public static function backendIsActive(PDO $management, array $backend): bool
    {
        $probe = $management->prepare(<<<'SQL'
            SELECT EXISTS (
                SELECT 1 FROM pg_catalog.pg_stat_activity
                WHERE pid = ? AND (backend_start IS NULL OR backend_start = ?::timestamptz)
            )
            SQL);
        $probe->execute([$backend['pid'], $backend['started']]);

        return $probe->fetchColumn() === true;
    }

    /** @return array{oid: string, datistemplate: bool, datallowconn: bool, owner: string}|null */
    public static function database(PDO $pdo, string $name): ?array
    {
        $statement = $pdo->prepare(
            'SELECT oid::text AS oid, datistemplate, datallowconn, pg_catalog.pg_get_userbyid(datdba) AS owner FROM pg_catalog.pg_database WHERE datname = ?',
        );
        $statement->execute([$name]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public static function assertNoDependants(PDO $pdo, string $name, string $oid): void
    {
        $live = self::database($pdo, $name);
        if ($live === null || $live['oid'] !== $oid || $live['datistemplate'] !== false
            || $pdo->query('SELECT pg_catalog.current_database()')->fetchColumn() === $name) {
            throw new RuntimeException('Compensation target changed before DROP.');
        }
        $statement = $pdo->prepare(<<<'SQL'
            SELECT EXISTS (SELECT 1 FROM pg_catalog.pg_prepared_xacts WHERE database = ?)
                OR EXISTS (SELECT 1 FROM pg_catalog.pg_replication_slots WHERE database = ?)
                OR EXISTS (SELECT 1 FROM pg_catalog.pg_subscription WHERE subdbid = ?::oid)
            SQL);
        $statement->execute([$name, $name, $oid]);
        if ($statement->fetchColumn() !== false) {
            throw new RuntimeException('Database has prepared transactions, slots or subscriptions.');
        }
    }

    public static function tagSimulationDatabase(PDO $management, string $database, string $runId): void
    {
        $pid = getmypid();
        if ($pid === false || $pid < 1 || $pid > 2147483647) {
            throw new RuntimeException('Cannot establish process ID for simulation database ownership tag.');
        }
        $tag = $management->quote('flexcrm-test-run:'.$runId.':kind=account:pid='.$pid);
        if ($tag === false) {
            throw new RuntimeException('Cannot quote simulation database ownership tag.');
        }
        $management->exec("COMMENT ON DATABASE {$database} IS {$tag}");
    }
}

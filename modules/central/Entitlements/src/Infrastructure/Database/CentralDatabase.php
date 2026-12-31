<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Database;

use Illuminate\Database\DatabaseManager;
use Illuminate\Database\PostgresConnection;
use PDO;
use RuntimeException;

final readonly class CentralDatabase
{
    public function __construct(private DatabaseManager $manager) {}

    public function verified(): PostgresConnection
    {
        return $this->connection('central');
    }

    public function verifiedControlPlane(bool $direct = false): PostgresConnection
    {
        if (!$direct) {
            return $this->connection('control_plane');
        }

        $control = $this->manager->connection('control_plane');
        $db = $this->connection('control_plane::direct');
        if ($db->getDatabaseName() !== $control->getDatabaseName() || $db->getConfig('username') !== $control->getConfig('username')) {
            throw new RuntimeException('Direct Tariffler storage must use the control database and login.');
        }

        return $db;
    }

    public function assertControlPlaneTransaction(PostgresConnection $db, bool $allowDirect = false): void
    {
        $pdo = $db->getRawPdo();
        $direct = $allowDirect && $db !== $this->manager->connection('control_plane');
        if ($db->transactionLevel() < 1 || !$pdo instanceof PDO || !$pdo->inTransaction()
            || !in_array($db->getConfig('username'), ['cp_worker', 'cp_runtime'], true)
            || $db !== $this->verifiedControlPlane($direct) || $db->getPdo() !== $pdo) {
            throw new RuntimeException('Tariffler requires an active transaction on the verified control plane.');
        }
    }

    private function connection(string $name): PostgresConnection
    {
        $db = $this->manager->connection($name);
        if (!$db instanceof PostgresConnection) {
            throw new RuntimeException("Entitlements requires a PostgreSQL {$name} connection.");
        }

        $user = $db->getConfig('username');
        $database = $db->getDatabaseName();
        if ($database === '' || $db->getTablePrefix() !== '' || !in_array($user, ['cp_runtime', 'cp_worker', 'cp_maintenance'], true)
            || $db->scalar(<<<'SQL'
                SELECT pg_catalog.current_database() = ?
                    AND session_user = ? AND current_user = session_user
                    AND pg_catalog.current_setting('server_version_num')::int / 10000 = 19
                    AND pg_catalog.to_regclass('public.tenant_binding') IS NULL
                    AND pg_catalog.current_setting('search_path') =
                        'provisioning, identity, entitlements, billing, ai_metering, cp_integration, ext, pg_temp'
                    AND pg_catalog.to_regclass('trf_spaces') = pg_catalog.to_regclass('entitlements.trf_spaces')
                    AND pg_catalog.to_regclass('trf_plan_versions') = pg_catalog.to_regclass('entitlements.trf_plan_versions')
                    AND pg_catalog.to_regclass('trf_stream_windows') = pg_catalog.to_regclass('entitlements.trf_stream_windows')
                    AND pg_catalog.to_regclass('trf_reservations') = pg_catalog.to_regclass('entitlements.trf_reservations')
                SQL, [$database, $user], false) !== true) {
            throw new RuntimeException("The {$name} connection does not match the configured restricted control database.");
        }

        return $db;
    }
}

<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Database;

use Illuminate\Database\DatabaseManager;
use Illuminate\Database\PostgresConnection;
use RuntimeException;

final readonly class CentralDatabase
{
    public function __construct(private DatabaseManager $manager) {}

    public function verified(): PostgresConnection
    {
        $db = $this->manager->connection('central');
        if (!$db instanceof PostgresConnection) {
            throw new RuntimeException('Entitlements requires a PostgreSQL central connection.');
        }

        $user = $db->getConfig('username');
        $database = $db->getDatabaseName();
        if ($database === '' || $db->getTablePrefix() !== '' || !in_array($user, ['cp_runtime', 'cp_worker', 'cp_maintenance'], true)
            || $db->scalar(<<<'SQL'
                SELECT pg_catalog.current_database() = ?
                    AND session_user = ? AND current_user = session_user
                    AND pg_catalog.current_setting('server_version_num')::int / 10000 = 19
                    AND pg_catalog.to_regclass('public.tenant_binding') IS NULL
                    AND pg_catalog.to_regclass('trf_spaces') = pg_catalog.to_regclass('entitlements.trf_spaces')
                SQL, [$database, $user], false) !== true) {
            throw new RuntimeException('The central connection does not match the configured restricted control database.');
        }

        return $db;
    }
}

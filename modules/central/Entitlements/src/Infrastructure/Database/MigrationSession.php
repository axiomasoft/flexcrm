<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Database;

use Illuminate\Database\Connection;
use RuntimeException;

final class MigrationSession
{
    public static function enter(Connection $db): void
    {
        if (!$db->pretending() && $db->transactionLevel() === 0) {
            throw new RuntimeException('Entitlements DDL requires a migration transaction.');
        }
        $database = $db->getDatabaseName();
        $valid = $db->scalar(<<<'SQL'
            SELECT pg_catalog.current_database() = ?
                AND pg_catalog.current_setting('server_version_num')::int / 10000 = 19
                AND session_user = 'cp_migrator'
                AND pg_catalog.to_regclass('public.tenant_binding') IS NULL
            SQL, [$database], false);
        if (!$db->pretending() && ($database === '' || $valid !== true)) {
            throw new RuntimeException('Entitlements DDL requires the configured PostgreSQL 19 control database and cp_migrator.');
        }
        $db->unprepared(<<<'SQL'
            SET LOCAL lock_timeout = '2s';
            SET LOCAL statement_timeout = '60s';
            SET LOCAL ROLE cp_owner;
            SET LOCAL search_path = entitlements, ext, pg_temp;
            SQL);
    }
}

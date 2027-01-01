<?php

declare(strict_types=1);

namespace FlexCrm\Tools\Testing;

use Flex\Runtime\Data\CellDatabaseOptions;
use Flex\Runtime\Data\PostgresEndpoint;

/** The migrator targets the same account database through a dedicated PostgreSQL route. */
final class CellDatabaseFixture
{
    public static function crm(): CellDatabaseOptions
    {
        $database = 'acc_0123456789abcdef0123456789abcdef';

        return new CellDatabaseOptions(
            tenant: new PostgresEndpoint('pgbouncer', 6432, $database, 'crm_core_runtime', ''),
            control: new PostgresEndpoint('pgbouncer', 6432, 'flexcrm_control', 'crm_core_runtime', ''),
            direct: new PostgresEndpoint('postgres', 5432, $database, 'crm_core_migrator', ''),
        );
    }
}

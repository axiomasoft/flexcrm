<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tests;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Testing\ServiceComponentTestCase;

final class ConnectionHygienePostgresTest extends ServiceComponentTestCase
{
    public function testResetsSessionGucsAndClearsTransportPoison(): void
    {
        $db = $this->runtimeConnection();
        $pdo = $db->getPdo();
        TenantSqlTransaction::markPoisoned($pdo);
        self::assertTrue(TenantSqlTransaction::isPoisoned($pdo));

        $db->selectOne("SELECT pg_catalog.set_config('test_runtime.marker', 'set', false)", [], false);
        $this->app->make(ConnectionHygiene::class)->resetAll();
        $row = $db->selectOne(<<<'SQL'
            SELECT pg_catalog.current_setting('test_runtime.marker', true) AS marker
            SQL, [], false);
        self::assertContains($row->marker, [null, '']);
        self::assertFalse(TenantSqlTransaction::isPoisoned($pdo));
    }
}

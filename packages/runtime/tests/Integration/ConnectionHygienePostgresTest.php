<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tests;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Testing\ServiceComponentTestCase;

final class ConnectionHygienePostgresTest extends ServiceComponentTestCase
{
    public function testResetsSessionGucsAndReleasesEveryAdvisoryLock(): void
    {
        $db = $this->runtimeConnection();
        $db->selectOne("SELECT pg_catalog.set_config('test_runtime.marker', 'set', false)", [], false);
        $db->selectOne('SELECT pg_catalog.pg_advisory_lock(20260515)', [], false);
        $this->app->make(ConnectionHygiene::class)->resetAll();
        $row = $db->selectOne(<<<'SQL'
            SELECT pg_catalog.current_setting('test_runtime.marker', true) AS marker,
                   EXISTS (SELECT FROM pg_catalog.pg_locks WHERE pid = pg_catalog.pg_backend_pid() AND locktype = 'advisory') AS locked
            SQL, [], false);
        self::assertContains($row->marker, [null, '']);
        self::assertFalse($row->locked);
    }
}

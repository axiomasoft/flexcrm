<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Partitions;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use LogicException;
use PDO;

final class TimelinePartitionManager
{
    public function detach(Connection $maintenance, Connection $ddl, DateTimeImmutable $month, string $resource, string $incarnation, string $generation): void
    {
        $utc = new DateTimeZone('UTC');
        $cutoff = (new DateTimeImmutable('first day of this month 00:00:00', $utc))->modify('-36 months');
        if ($month->getTimezone()->getName() !== 'UTC' || $month->format('d H:i:s.u') !== '01 00:00:00.000000' || $month >= $cutoff) {
            throw new LogicException('Detach requires an expired UTC calendar month.');
        }

        $probe = $this->autocommit($maintenance);
        $owner = $this->autocommit($ddl);
        // Catalog V1 permits only the migrator to inherit table ownership. The
        // maintenance login verifies binding, and the same-server DDL session owns the parents.
        $marker = $probe->prepare(<<<'SQL'
            SELECT EXISTS (
                SELECT 1 FROM public.tenant_binding
                WHERE singleton AND protocol = 'tenant.binding/1' AND owner_id = 'tenant-postgres'
                    AND resource_ref = ? AND incarnation = ? AND recovery_generation = ?
            )
            SQL);
        $sameServer = $this->server($probe, 'crm_core_maintenance') === $this->server($owner, 'crm_core_migrator');
        $verified = $sameServer && $marker->execute([$resource, $incarnation, $generation]) && $marker->fetchColumn() === true;
        $marker->closeCursor();
        if (!$verified) {
            throw new LogicException('Detach requires a verified PostgreSQL 19 tenant maintenance operation.');
        }
        try {
            $owner->exec("SET ROLE crm_core_owner");
            $owner->exec("SET lock_timeout = '2s'");
            $owner->exec("SET statement_timeout = '30s'");
            foreach (['crm_timeline_targets', 'crm_timeline'] as $parent) {
                $child = $parent.$month->format('_\yY\mm');
                $attached = $owner->prepare(<<<'SQL'
                    SELECT inhdetachpending FROM pg_catalog.pg_inherits
                    WHERE inhparent = pg_catalog.to_regclass(?) AND inhrelid = pg_catalog.to_regclass(?)
                    SQL);
                $attached->execute(['crm.'.$parent, 'crm.'.$child]);
                $state = $attached->fetch(PDO::FETCH_ASSOC);
                $attached->closeCursor();
                if ($state !== false) {
                    $mode = $state['inhdetachpending'] === true ? 'FINALIZE' : 'CONCURRENTLY';
                    $owner->exec("ALTER TABLE crm.$parent DETACH PARTITION crm.$child $mode");
                }
            }
        } finally {
            $ddl->disconnect();
        }
    }

    private function autocommit(Connection $db): PDO
    {
        $pdo = $db->getPdo();
        if ($db->transactionLevel() !== 0 || $pdo->inTransaction()) {
            throw new LogicException('Concurrent detach requires a direct autocommit session.');
        }

        return $pdo;
    }

    private function server(PDO $pdo, string $role): string
    {
        $probe = $pdo->prepare(<<<'SQL'
            SELECT pg_catalog.jsonb_build_array(pg_catalog.current_database(), oid, pg_catalog.inet_server_addr(),
                pg_catalog.inet_server_port(), pg_catalog.pg_postmaster_start_time())::text
            FROM pg_catalog.pg_database WHERE datname = pg_catalog.current_database()
              AND current_user = session_user AND session_user = ?
              AND pg_catalog.current_setting('server_version_num')::int / 10000 = 19
            SQL);
        $probe->execute([$role]);
        $identity = $probe->fetchColumn();
        $probe->closeCursor();

        return is_string($identity) ? $identity : throw new LogicException('Unexpected PostgreSQL detach session identity.');
    }
}

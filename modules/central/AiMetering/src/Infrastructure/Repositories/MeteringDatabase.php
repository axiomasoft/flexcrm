<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Infrastructure\Repositories;

use FlexCrm\Modules\AiMetering\Domain\MeteringProblem;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\PostgresConnection;
use PDO;
use Tariffler\Core\Database\CentralConnection;

final readonly class MeteringDatabase
{
    public function __construct(private DatabaseManager $manager) {}

    public function assertOutsideTransaction(): void
    {
        foreach ($this->manager->getConnections() as $db) {
            $pdo = $db->getRawPdo();
            if ($db->transactionLevel() !== 0 || ($pdo instanceof PDO && $pdo->inTransaction())) {
                throw new MeteringProblem('wire_inside_transaction', 503, 'AI metering requires Tx0.');
            }
        }
    }

    public function connection(): PostgresConnection
    {
        $db = $this->manager->connection('central');
        $user = $db->getConfig('username');
        if (!$db instanceof PostgresConnection || !in_array($user, ['cp_runtime', 'cp_worker'], true)
            || $db !== CentralConnection::database() || $db->getDatabaseName() === '' || $db->getTablePrefix() !== '') {
            throw MeteringProblem::unavailable();
        }
        if ($db->transactionLevel() === 0) {
            $direct = CentralConnection::database(direct: true);
            $this->assertControlDatabase($db, $db->getDatabaseName(), $user);
            if ($direct !== $db) {
                $this->assertControlDatabase($direct, $db->getDatabaseName(), $user);
            }
        }

        return $db;
    }

    private function assertControlDatabase(PostgresConnection $db, string $database, string $user): void
    {
        if ($db->transactionLevel() !== 0 || $db->getTablePrefix() !== ''
            || $db->scalar(<<<'SQL'
                SELECT pg_catalog.current_database() = ? AND session_user = ? AND current_user = session_user
                    AND pg_catalog.current_setting('server_version_num')::int / 10000 = 19
                    AND pg_catalog.to_regclass('public.tenant_binding') IS NULL
                    AND pg_catalog.to_regclass('trf_reservations') = pg_catalog.to_regclass('entitlements.trf_reservations')
                SQL, [$database, $user], false) !== true) {
            throw MeteringProblem::unavailable();
        }
    }
}

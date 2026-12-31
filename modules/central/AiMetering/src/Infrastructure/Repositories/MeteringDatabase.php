<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Infrastructure\Repositories;

use FlexCrm\Modules\AiMetering\Domain\Problems\AiMeteringProblems;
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
                throw AiMeteringProblems::wireInsideTransaction();
            }
        }
    }

    public function connection(): PostgresConnection
    {
        $db = $this->manager->connection('control_plane');
        if (!$db instanceof PostgresConnection || $db !== CentralConnection::database()) {
            throw AiMeteringProblems::unavailable();
        }
        $user = $db->getConfig('username');
        $database = $db->getDatabaseName();
        if (!in_array($user, ['cp_runtime', 'cp_worker'], true) || !is_string($database) || trim($database) === '') {
            throw AiMeteringProblems::unavailable();
        }

        $this->assertControlDatabase($db, $database, $user);
        if ($db->transactionLevel() === 0) {
            $direct = $this->manager->connection('control_plane::direct');
            if (!$direct instanceof PostgresConnection || $direct !== CentralConnection::database(direct: true)
                || $direct === $db || $direct->transactionLevel() !== 0 || $direct->getPdo() === $db->getPdo()) {
                throw AiMeteringProblems::unavailable();
            }
            $this->assertControlDatabase($direct, $database, $user);
        }

        return $db;
    }

    private function assertControlDatabase(PostgresConnection $db, string $database, string $user): void
    {
        $inTransaction = $db->transactionLevel() > 0;
        $pdo = $inTransaction ? $db->getRawPdo() : $db->getPdo();
        if (!$pdo instanceof PDO || $pdo !== $db->getPdo() || $pdo->inTransaction() !== $inTransaction
            || $db->getTablePrefix() !== '' || $db->getDatabaseName() !== $database
            || $db->getConfig('database') !== $database || $db->getConfig('username') !== $user
            || $db->scalar(<<<'SQL'
                SELECT pg_catalog.current_database() = ? AND session_user = ? AND current_user = session_user
                    AND pg_catalog.current_setting('server_version_num')::int / 10000 = 19
                    AND pg_catalog.to_regclass('public.tenant_binding') IS NULL
                    AND pg_catalog.current_setting('search_path') =
                        'provisioning, identity, entitlements, billing, ai_metering, cp_integration, ext, pg_temp'
                    AND pg_catalog.to_regclass('trf_reservations') = pg_catalog.to_regclass('entitlements.trf_reservations')
                    AND pg_catalog.to_regclass('cllm_metering_records') = pg_catalog.to_regclass('ai_metering.cllm_metering_records')
                SQL, [$database, $user], false) !== true || $db->getRawPdo() !== $pdo) {
            throw AiMeteringProblems::unavailable();
        }
    }
}

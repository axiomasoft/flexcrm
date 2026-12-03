<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Infrastructure;

use FlexChassis\Kernel\Database\TransactionState;
use Closure;
use FlexChassis\Runtime\PostgresIdentity;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;

final class IdentityDatabase
{
    private ?Connection $transaction = null;

    public function refuseInsideTransaction(string $errorCode): void
    {
        /** @var DatabaseManager $manager */
        $manager = DB::getFacadeRoot();
        foreach ($manager->getConnections() as $connection) {
            if (TransactionState::isOpen($connection)) {
                throw IdentityProblems::forCode($errorCode, 503);
            }
        }
    }

    public function connection(): Connection
    {
        $db = DB::connection('control_plane');
        $role = $db->getConfig('username');
        if (!in_array($role, ['cp_runtime', 'cp_worker'], true)) {
            throw IdentityProblems::forCode('identity_proof_unavailable', 503);
        }
        if ($db->transactionLevel() > 0) {
            if ($db !== $this->transaction) {
                throw IdentityProblems::forCode('identity_proof_unavailable', 503);
            }
            $row = $db->selectOne('SELECT pg_catalog.current_database() AS database, session_user AS login, current_user AS role', [], false);
            $this->assertTarget($db, $row);
        } else {
            try {
                $pdo = $db->getPdo();
                if (preg_match('/\A19(?:\.|devel|beta|rc|\z)/', (string) $pdo->getAttribute(PDO::ATTR_SERVER_VERSION)) !== 1) {
                    throw new RuntimeException('The IdP requires PostgreSQL 19.');
                }
                PostgresIdentity::verify($pdo, $db->getDatabaseName(), $role, true);
            } catch (RuntimeException) {
                throw IdentityProblems::forCode('identity_proof_unavailable', 503);
            }
        }

        return $db;
    }

    public function transaction(Closure $work): mixed
    {
        $db = $this->connection();
        if ($db->transactionLevel() !== 0) {
            return $work($db);
        }

        $this->transaction = $db;
        try {
            return $db->transaction(function () use ($db, $work): mixed {
                $this->pin($db);

                return $work($db);
            });
        } finally {
            $this->transaction = null;
        }
    }

    public function pin(Connection $db, ?string $account = null, ?string $actor = null, ?string $company = null, ?string $role = null): void
    {
        $row = $db->selectOne(<<<'SQL'
            SELECT pg_catalog.current_database() AS database, session_user AS login, current_user AS role,
                pg_catalog.current_setting('server_version_num')::int BETWEEN 190000 AND 199999 AS supported_version,
                pg_catalog.set_config('lock_timeout', '2s', true),
                pg_catalog.set_config('search_path', 'pg_catalog, pg_temp', true),
                pg_catalog.set_config('flexcrm.account_id', ?, true),
                pg_catalog.set_config('flexcrm.actor_id', ?, true),
                pg_catalog.set_config('flexcrm.company_id', ?, true),
                pg_catalog.set_config('flexcrm.active_role_id', ?, true)
        SQL, [$account ?? '', $actor ?? '', $company ?? '', $role ?? ''], false);
        $this->assertTarget($db, $row);
        if ($row->supported_version !== true) {
            throw IdentityProblems::forCode('identity_proof_unavailable', 503);
        }
    }

    private function assertTarget(Connection $db, ?object $row): void
    {
        if ($row?->database !== $db->getDatabaseName() || $row->login !== $db->getConfig('username') || $row->role !== $row->login) {
            throw IdentityProblems::forCode('identity_proof_unavailable', 503);
        }
    }
}

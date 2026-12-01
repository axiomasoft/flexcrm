<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories;

use FlexCrm\Modules\DocumentVault\Domain\Acl\AclCommitFence;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Throwable;

final readonly class AclReadConnection
{
    public const string REPLICA = 'files_acl_replica';

    public function __construct(private DatabaseManager $database, private AclCommitFence $fence) {}

    public function forActor(?string $company, ?string $user): Connection
    {
        $primary = $this->database->connection('pgsql');
        if ($company === null || $user === null || $primary->transactionLevel() > 0) {
            return $primary;
        }

        try {
            $replica = $this->database->connection(self::REPLICA);
            if ($this->fence->canRead($replica, $company, $user)) {
                return $replica;
            }
        } catch (Throwable) {
            // Deployments without a dedicated replica read from the primary.
        }

        return $primary;
    }

    public static function active(DatabaseManager $database): Connection
    {
        $primary = $database->connection('pgsql');
        $replica = $database->getConnections()[self::REPLICA] ?? null;

        return $primary->transactionLevel() === 0 && $replica?->transactionLevel() > 0 ? $replica : $primary;
    }
}

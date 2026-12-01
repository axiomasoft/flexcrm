<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;
use PDO;

final readonly class BillingConnections
{
    public function __construct(private DatabaseManager $databases) {}

    public function billing(): Connection
    {
        return $this->databases->connection('billing');
    }

    public function assertRoot(): void
    {
        foreach ($this->databases->getConnections() as $connection) {
            $pdo = $connection->getRawPdo();
            if ($connection->transactionLevel() !== 0 || ($pdo instanceof PDO && $pdo->inTransaction())) {
                throw new LogicException('Billing operations require transaction level zero.');
            }
        }
    }
}

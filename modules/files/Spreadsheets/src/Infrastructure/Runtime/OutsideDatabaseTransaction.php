<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime;

use FlexCrm\Modules\Spreadsheets\Domain\Shared\IdleTransaction;
use Illuminate\Database\DatabaseManager;
use LogicException;
use PDO;

final readonly class OutsideDatabaseTransaction implements IdleTransaction
{
    public function __construct(private DatabaseManager $database) {}

    public function assertIdle(): void
    {
        foreach ($this->database->getConnections() as $connection) {
            if ($connection->transactionLevel() !== 0) {
                throw new LogicException('Workbook sidecar work requires an idle database connection.');
            }
            foreach ([$connection->getRawPdo(), $connection->getRawReadPdo()] as $pdo) {
                if ($pdo instanceof PDO && $pdo->inTransaction()) {
                    throw new LogicException('Workbook sidecar work requires an idle database connection.');
                }
            }
        }
    }
}

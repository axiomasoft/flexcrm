<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Infrastructure\Persistence;

use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;

final readonly class PgOrgTransactionManager implements OrgTransactionPort
{
    private const int ADVISORY_LOCK_SEED = 6053;

    public function __construct(
        private PgConnectionResolver $connections,
    ) {}

    public function run(callable $fn): mixed
    {
        $db = $this->connections->connection();
        if ($db->transactionLevel() > 0) {
            return $fn();
        }

        return $db->transaction(static fn (): mixed => $fn());
    }

    public function acquireAdvisoryXactLock(string $lockKey): bool
    {
        $row = $this->connections->connection()->selectOne(
            'SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, ?)) AS locked',
            [$lockKey, self::ADVISORY_LOCK_SEED],
            false,
        );

        $locked = is_array($row) ? ($row['locked'] ?? false) : ($row->locked ?? false);

        return in_array($locked, [true, 1, '1', 't'], true);
    }
}

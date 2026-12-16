<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentVault\Domain\StorageGauge\StorageGauge;
use FlexCrm\Modules\DocumentVault\Domain\StorageGauge\StorageGaugeRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Queries\StorageUsage;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;

final readonly class PgStorageGaugeRepository implements StorageGaugeRepository
{
    public function __construct(
        private DatabaseManager $database,
        private OfficeFilesTransactionContext $transaction,
        private StorageUsage $usage,
    ) {}

    public function sample(ScopeContext $scope): StorageGauge
    {
        return $this->transaction->run($this->database->connection('pgsql'), $scope,
            fn (Connection $db): StorageGauge => $this->sampleInTransaction($db, $scope->scopeId));
    }

    public function sampleInTransaction(Connection $db, string $company): StorageGauge
    {
        return $this->usage->sampleInTransaction($db, $company);
    }

    public function assertUploadFits(Connection $db, string $company, int $bytes, ?string $limitGiB): void
    {
        $db->statement("SELECT pg_catalog.pg_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))", ['flexcrm:storage:'.$company]);
        $reserved = $this->usage->reservedBytes($db, $company);
        $this->sampleInTransaction($db, $company)->assertFits($bytes, $limitGiB, $reserved);
    }
}

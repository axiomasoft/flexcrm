<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Console;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\DocumentVault\Application\Services\CryptoShreddingAndPitrPurgeService;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\IdleTxGuard;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use Throwable;

/**
 * Scheduled worker command (`files-scheduler` `Schedule::alwaysOnOneServer()`) executing
 * Phase 2 S12 PITR-safe `S3 DeleteObject` + `HeadObject = 404` purge and RKN No. 179 act generation.
 */
final class FilesPitrPurgeWorkerCommand extends Command
{
    protected $signature = 'files:pitr-purge
        {--batch=100 : Maximum number of PITR-ready items to purge per run}
        {--pitr-lsn= : Verified cluster pitr_oldest_recoverable_lsn}
        {--account= : Optional account UUID to scope PITR purge claim}';

    protected $description = 'Purge crypto-shredded S3 objects once PITR horizon and S12 proofs are satisfied.';

    public function handle(
        DatabaseManager $database,
        CryptoShreddingAndPitrPurgeService $purgeService,
    ): int {
        try {
            $db = $database->connection('pgsql');
            IdleTxGuard::assertZeroTransactions($db);

            $pitrLsnOption = $this->option('pitr-lsn');
            $pitrOldestLsn = is_string($pitrLsnOption) && trim($pitrLsnOption) !== ''
                ? trim($pitrLsnOption)
                : $this->resolveVerifiedClusterPitrLsn($db);

            if ($pitrOldestLsn === null || $pitrOldestLsn === '') {
                $this->error('S12 fail-closed: verified cluster pitr_oldest_recoverable_lsn is unavailable.');

                return self::FAILURE;
            }

            $batch = max(1, min(1000, (int) $this->option('batch')));
            $accountOption = $this->option('account');
            $accountId = is_string($accountOption) && trim($accountOption) !== '' ? trim($accountOption) : null;
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

            $result = $purgeService->processPendingPurges($now, $pitrOldestLsn, $batch, $accountId);

            $this->line(json_encode([
                'purged_count' => $result->purgedCount,
                'skipped_by_s12_barrier' => $result->skippedByS12Barrier,
                'completed_jobs' => count($result->completedJobs),
                'outbox_events' => $result->outboxEvents,
            ], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable $failure) {
            $this->error('Files PITR purge worker failed: '.$failure->getMessage());

            return self::FAILURE;
        }
    }

    private function resolveVerifiedClusterPitrLsn(\Illuminate\Database\ConnectionInterface $db): ?string
    {
        $row = $db->selectOne(
            "SELECT pg_catalog.current_setting('flexcrm.pitr_oldest_recoverable_lsn', true) AS lsn",
            [],
            false,
        );
        $lsn = isset($row?->lsn) ? trim((string) $row->lsn) : '';

        return $lsn !== '' ? $lsn : null;
    }
}

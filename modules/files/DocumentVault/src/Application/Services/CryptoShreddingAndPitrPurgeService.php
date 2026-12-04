<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Services;

use DateTimeImmutable;
use FlexCrm\Modules\DocumentVault\Contracts\BlobDeletion;
use FlexCrm\Modules\DocumentVault\Contracts\BlobObjectDeletion;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\ErasureJobRepository;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldRepository;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\IdleTxGuard;
use Illuminate\Database\ConnectionInterface;

/**
 * Phase 2 PITR-safe S3 physical purge service (`S04` + `S12` hard barrier `B09`).
 *
 * Refuses `S3 DeleteObject` unless ALL three proofs hold simultaneously:
 * 1. `custody_verified_at IS NOT NULL` and matching `s3_version_id`;
 * 2. Cluster `pitr_oldest_recoverable_lsn > dek_shred_lsn` AND `NOW() > pitr_safe_after`;
 * 3. Live LegalHold re-check shows no active hold on the target.
 *
 * S3 `DeleteObject` and `HeadObject` (`exists() === false` / 404) execute strictly outside
 * any PostgreSQL transaction (`IdleTxGuard::assertZeroTransactions()`, `S04`).
 */
final readonly class CryptoShreddingAndPitrPurgeService
{
    public function __construct(
        private ErasureJobRepository $erasureJobs,
        private LegalHoldRepository $holds,
        private BlobObjectDeletion $s3Deletion,
        private Rkn179ActGenerator $rknGenerator = new Rkn179ActGenerator(),
        private ?ConnectionInterface $db = null,
    ) {}

    #[\NoDiscard]
    public function processPendingPurges(
        DateTimeImmutable $now,
        string $pitrOldestRecoverableLsn,
        int $limit = 100,
    ): PitrPurgeRunResult {
        IdleTxGuard::assertZeroTransactions($this->db);

        $candidates = $this->erasureJobs->claimPitrReadyItems($now, $pitrOldestRecoverableLsn, $limit);
        $purgedCount = 0;
        $skippedByS12Barrier = 0;
        $touchedJobs = [];
        $emittedOutboxEvents = [];

        foreach ($candidates as $item) {
            IdleTxGuard::assertZeroTransactions($this->db);

            if (! $this->passesS12HardBarrier($item, $now, $pitrOldestRecoverableLsn)) {
                ++$skippedByS12Barrier;

                continue;
            }

            $blob = new BlobDeletion(
                blobId: (string) ($item['blob_id'] ?? $item['target_id']),
                disk: (string) ($item['s3_disk'] ?? 's3'),
                objectKey: (string) $item['s3_object_key'],
                version: (string) $item['s3_version_id'],
            );

            // S04: S3 DeleteObject + HeadObject=404 strictly outside any PG transaction
            $this->s3Deletion->delete($blob);
            if ($this->s3Deletion->exists($blob)) {
                ++$skippedByS12Barrier;

                continue;
            }

            $accountId = (string) $item['account_id'];
            $jobId = (string) $item['erasure_job_id'];
            $this->erasureJobs->markItemS3Purged($accountId, (string) $item['item_id'], $now);
            ++$purgedCount;

            $touchedJobs[$accountId.'|'.$jobId] = [$accountId, $jobId];
        }

        $completedJobs = [];
        foreach ($touchedJobs as [$accountId, $jobId]) {
            $job = $this->erasureJobs->findById($accountId, $jobId);
            if ($job === null) {
                continue;
            }

            $items = is_array($job['items'] ?? null) ? $job['items'] : [];
            $remaining = [];
            $purgedItems = [];
            $blockedItems = [];

            foreach ($items as $jobItem) {
                $state = (string) ($jobItem['state'] ?? '');
                if ($state === 's3_purged') {
                    $purgedItems[] = $jobItem;
                } elseif ($state === 'blocked_by_legal_hold') {
                    $blockedItems[] = $jobItem;
                } else {
                    $remaining[] = $jobItem;
                }
            }

            if ($remaining !== []) {
                continue;
            }

            $artifacts = $this->rknGenerator->generate($job, $purgedItems, $blockedItems, $now);
            $completed = $this->erasureJobs->completeJobWithRkn179(
                accountId: $accountId,
                erasureJobId: $jobId,
                logExtractJsonb: $artifacts->logExtractJsonb,
                actNodeId: $artifacts->actNodeId,
                completedAt: $now,
            );
            $completedJobs[] = $completed;
            $emittedOutboxEvents[] = 'files.erasure.completed.v1';
        }

        return new PitrPurgeRunResult(
            purgedCount: $purgedCount,
            skippedByS12Barrier: $skippedByS12Barrier,
            completedJobs: $completedJobs,
            outboxEvents: $emittedOutboxEvents,
        );
    }

    /**
     * @param array<string, mixed> $item
     */
    private function passesS12HardBarrier(
        array $item,
        DateTimeImmutable $now,
        string $pitrOldestRecoverableLsn,
    ): bool {
        // Proof 1: custody verified + matching s3_version_id + object key
        if (($item['custody_verified_at'] ?? null) === null
            || empty($item['s3_version_id'])
            || empty($item['s3_object_key'])) {
            return false;
        }
        if (isset($item['custody_receipt_version_id'])
            && ! hash_equals((string) $item['custody_receipt_version_id'], (string) $item['s3_version_id'])) {
            return false;
        }

        // Proof 2: cluster PITR oldest recoverable LSN > dek_shred_lsn AND NOW() > pitr_safe_after
        $dekShredLsn = (string) ($item['dek_shred_lsn'] ?? '');
        $pitrSafeAfterRaw = $item['pitr_safe_after'] ?? null;
        if ($dekShredLsn === '' || ! is_string($pitrSafeAfterRaw) || $pitrSafeAfterRaw === '') {
            return false;
        }

        try {
            $pitrSafeAfter = new DateTimeImmutable($pitrSafeAfterRaw);
        } catch (\Throwable) {
            return false;
        }

        if ($now <= $pitrSafeAfter) {
            return false;
        }

        if (self::comparePgLsn($pitrOldestRecoverableLsn, $dekShredLsn) <= 0) {
            return false;
        }

        // Proof 3: live LegalHold re-check immediately before S3 DeleteObject
        $accountId = (string) ($item['account_id'] ?? '');
        $companyId = (string) ($item['company_id'] ?? '');
        $targetType = (string) ($item['target_type'] ?? 'blob_pointer');
        $targetId = strtolower((string) ($item['target_id'] ?? ''));

        if ($accountId === '' || $companyId === '' || $targetId === '') {
            return false;
        }

        $eval = $this->holds->evaluateBatch($accountId, $companyId, [
            ['target_type' => $targetType, 'target_id' => $targetId],
        ]);
        $entry = $eval[$targetType.':'.$targetId] ?? null;

        return ! (($entry['held'] ?? false) === true);
    }

    /**
     * Compares two PostgreSQL `pg_lsn` strings (`hi/lo` hex segments).
     */
    public static function comparePgLsn(string $a, string $b): int
    {
        $parse = static function (string $lsn): ?array {
            if (preg_match('/\A([0-9a-fA-F]{1,8})\/([0-9a-fA-F]{1,8})\z/', trim($lsn), $m) !== 1) {
                return null;
            }

            return [(int) hexdec($m[1]), (int) hexdec($m[2])];
        };

        $pa = $parse($a);
        $pb = $parse($b);
        if ($pa === null || $pb === null) {
            return 0;
        }

        return $pa <=> $pb;
    }
}

final readonly class PitrPurgeRunResult
{
    /**
     * @param list<array<string, mixed>> $completedJobs
     * @param list<string> $outboxEvents
     */
    public function __construct(
        public int $purgedCount,
        public int $skippedByS12Barrier,
        public array $completedJobs,
        public array $outboxEvents,
    ) {}
}

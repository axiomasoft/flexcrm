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
    private Rkn179ActGenerator $rknGenerator;

    public function __construct(
        private ErasureJobRepository $erasureJobs,
        private LegalHoldRepository $holds,
        private BlobObjectDeletion $s3Deletion,
        ?Rkn179ActGenerator $rknGenerator = null,
        private ?ConnectionInterface $db = null,
    ) {
        $this->rknGenerator = $rknGenerator ?? new Rkn179ActGenerator(
            actNodeWriter: fn (string $accountId, array $signedAct, array $logExtract): string
                => $this->erasureJobs->persistRkn179Act($accountId, $signedAct, $logExtract),
        );
    }

    #[\NoDiscard]
    public function processPendingPurges(
        DateTimeImmutable $now,
        string $pitrOldestRecoverableLsn,
        int $limit = 100,
        ?string $accountId = null,
    ): PitrPurgeRunResult {
        IdleTxGuard::assertZeroTransactions($this->db);

        $candidates = $this->erasureJobs->claimPitrReadyItems($now, $pitrOldestRecoverableLsn, $limit, $accountId);
        $purgedCount = 0;
        $skippedByS12Barrier = 0;
        $touchedJobs = [];
        $emittedOutboxEvents = [];

        /** @var array<string, array{account_id: string, job_id: string, item_id: string, lease: ?string, purged_blobs: int, failed: bool}> $itemStates */
        $itemStates = [];

        foreach ($candidates as $item) {
            IdleTxGuard::assertZeroTransactions($this->db);

            $itemAccountId = (string) $item['account_id'];
            $itemId = (string) $item['item_id'];
            $jobId = (string) $item['erasure_job_id'];
            $leaseToken = isset($item['claim_lease_token']) && is_string($item['claim_lease_token'])
                ? $item['claim_lease_token']
                : null;
            $itemKey = $itemAccountId.'|'.$itemId;
            $itemStates[$itemKey] ??= [
                'account_id' => $itemAccountId,
                'job_id' => $jobId,
                'item_id' => $itemId,
                'lease' => $leaseToken,
                'purged_blobs' => 0,
                'failed' => false,
            ];

            $blob = $this->deletionTarget($item, $now, $pitrOldestRecoverableLsn);
            if ($blob === null) {
                $itemStates[$itemKey]['failed'] = true;
                ++$skippedByS12Barrier;

                continue;
            }

            // S04: S3 DeleteObject + HeadObject=404 strictly outside any PG transaction
            $this->s3Deletion->delete($blob);
            if ($this->s3Deletion->exists($blob)) {
                $itemStates[$itemKey]['failed'] = true;
                ++$skippedByS12Barrier;

                continue;
            }

            ++$itemStates[$itemKey]['purged_blobs'];
        }

        foreach ($itemStates as $state) {
            if ($state['failed'] || $state['purged_blobs'] === 0) {
                $this->erasureJobs->releaseItemClaimLease($state['account_id'], $state['item_id'], $state['lease']);

                continue;
            }

            $this->erasureJobs->markItemS3Purged($state['account_id'], $state['item_id'], $now, $state['lease']);
            ++$purgedCount;
            $touchedJobs[$state['account_id'].'|'.$state['job_id']] = [$state['account_id'], $state['job_id']];
        }

        $completedJobs = [];
        foreach ($touchedJobs as [$jobAccountId, $jobId]) {
            $job = $this->erasureJobs->findById($jobAccountId, $jobId);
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
                accountId: $jobAccountId,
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
    private function deletionTarget(
        array $item,
        DateTimeImmutable $now,
        string $pitrOldestRecoverableLsn,
    ): ?BlobDeletion {
        // Proof 1 (fail-closed): custody verified + non-empty s3_version_id + matching custody_receipt_version_id + object key
        $custodyVerifiedAt = $item['custody_verified_at'] ?? null;
        $s3VersionId = isset($item['s3_version_id']) && is_string($item['s3_version_id']) ? $item['s3_version_id'] : '';
        $custodyReceiptVersionId = isset($item['custody_receipt_version_id']) && is_string($item['custody_receipt_version_id'])
            ? $item['custody_receipt_version_id']
            : '';
        $s3ObjectKey = isset($item['s3_object_key']) && is_string($item['s3_object_key']) ? $item['s3_object_key'] : '';

        $disk = $item['s3_disk'] ?? null;
        if (! is_string($disk) || ! is_string($custodyVerifiedAt) || trim($custodyVerifiedAt) === ''
            || $s3VersionId === ''
            || $custodyReceiptVersionId === ''
            || $s3ObjectKey === ''
            || ! hash_equals($custodyReceiptVersionId, $s3VersionId)) {
            return null;
        }

        try {
            $blob = new BlobDeletion(
                id: (string) ($item['blob_id'] ?? $item['target_id']),
                objectKey: $s3ObjectKey,
                disk: $disk,
                version: $s3VersionId,
            );
        } catch (\InvalidArgumentException) {
            return null;
        }

        // Proof 2: cluster PITR oldest recoverable LSN > dek_shred_lsn AND NOW() > pitr_safe_after
        $dekShredLsn = (string) ($item['dek_shred_lsn'] ?? '');
        $pitrSafeAfterRaw = $item['pitr_safe_after'] ?? null;
        if ($dekShredLsn === '' || ! is_string($pitrSafeAfterRaw) || $pitrSafeAfterRaw === '') {
            return null;
        }

        try {
            $pitrSafeAfter = new DateTimeImmutable($pitrSafeAfterRaw);
        } catch (\Throwable) {
            return null;
        }

        if ($now <= $pitrSafeAfter) {
            return null;
        }

        if (self::comparePgLsn($pitrOldestRecoverableLsn, $dekShredLsn) <= 0) {
            return null;
        }

        // Proof 3: live LegalHold re-check immediately before S3 DeleteObject across target, blob_pointer, and linked node_id
        $accountId = (string) ($item['account_id'] ?? '');
        $companyId = (string) ($item['company_id'] ?? '');
        $targetType = (string) ($item['target_type'] ?? 'blob_pointer');
        $targetId = strtolower((string) ($item['target_id'] ?? ''));

        if ($accountId === '' || $companyId === '' || $targetId === '') {
            return null;
        }

        $evalTargets = [
            ['target_type' => $targetType, 'target_id' => $targetId],
        ];
        $blobPointerId = isset($item['blob_pointer_id']) && is_string($item['blob_pointer_id'])
            ? strtolower($item['blob_pointer_id'])
            : null;
        if ($blobPointerId !== null && $blobPointerId !== '' && $blobPointerId !== $targetId) {
            $evalTargets[] = ['target_type' => 'blob_pointer', 'target_id' => $blobPointerId];
        }
        $nodeId = isset($item['node_id']) && is_string($item['node_id'])
            ? strtolower($item['node_id'])
            : null;
        if ($nodeId !== null && $nodeId !== '' && $nodeId !== $targetId) {
            $evalTargets[] = ['target_type' => 'node', 'target_id' => $nodeId];
        }

        $eval = $this->holds->evaluateBatch($accountId, $companyId, $evalTargets);
        foreach ($evalTargets as $check) {
            $entry = $eval[$check['target_type'].':'.$check['target_id']] ?? null;
            if (($entry['held'] ?? null) !== false) {
                return null;
            }
        }

        return $blob;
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

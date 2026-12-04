<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure;

use Closure;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\AgentRuntime\Domain\TransactionBoundaryViolationException;
use JsonException;

/**
 * Durable crash-safe local receipt store for Step 7 of the 7-step `ControLLM` financial barrier (`S05`):
 * - Executes real POSIX `fsync()` + atomic rename strictly BEFORE `capture_v2` / `record_overdraft_v2`.
 * - Tracks finalization markers (`.captured`) so `ReconcileMeteredDispatchAction` can recover
 *   unfinalized receipts after a `SIGKILL` between Step 6/7 `fsync` and `apps/central` settlement.
 */
final readonly class ReceiptStore
{
    private const string DISPATCH_ID_PATTERN = '/\A[A-Za-z0-9_-]{8,128}\z/';

    /**
     * @param Closure(): int $transactionLevelProbe
     * @param ?Closure(string, string, string): void $onFsyncObserver `(string $dispatchId, string $path, string $receiptSha256)`
     */
    public function __construct(
        private string $storageDirectory,
        private Closure $transactionLevelProbe,
        private ?Closure $onFsyncObserver = null,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {
        if (trim($storageDirectory, " \n\r\t\v") === '') {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'ai.receipt_store_directory_invalid',
                detail: 'ReceiptStore requires a non-empty storageDirectory.',
                httpStatusOverride: 500,
            );
        }
    }

    /**
     * Persists a canonical RFC 8785 JCS metered dispatch receipt to disk with `fsync()` + atomic rename (`S05`).
     *
     * @param array<string, mixed> $receipt
     * @return array{
     *   dispatch_id: string,
     *   path: string,
     *   receipt_sha256: string,
     *   fsynced: bool,
     *   finalized: bool
     * }
     */
    #[\NoDiscard]
    public function persistWithFsync(string $dispatchId, array $receipt): array
    {
        $txLevel = ($this->transactionLevelProbe)();
        if ($txLevel !== 0) {
            throw new TransactionBoundaryViolationException('tenant', $txLevel);
        }

        $safeId = $this->assertSafeDispatchId($dispatchId);
        $this->ensureDirectoryExists();

        $canonicalReceipt = $this->jcs->canonicalizeValue($receipt, zeroFloat: true);
        $receiptSha256 = hash('sha256', $canonicalReceipt);

        $envelopeJson = $this->jcs->canonicalizeValue([
            'dispatch_id' => $safeId,
            'receipt_sha256' => $receiptSha256,
            'receipt' => $receipt,
        ], zeroFloat: true);

        $finalPath = $this->receiptPath($safeId);
        $tmpPath = $finalPath.'.tmp.'.bin2hex(random_bytes(6));

        $this->atomicWriteWithFsync($tmpPath, $finalPath, $envelopeJson);

        if ($this->onFsyncObserver !== null) {
            ($this->onFsyncObserver)($safeId, $finalPath, $receiptSha256);
        }

        return [
            'dispatch_id' => $safeId,
            'path' => $finalPath,
            'receipt_sha256' => $receiptSha256,
            'fsynced' => true,
            'finalized' => false,
        ];
    }

    /**
     * Marks a persisted fsync receipt as settled with `apps/central` (`capture_v2` / `record_overdraft_v2` succeeded).
     */
    public function markFinalized(string $dispatchId): void
    {
        $safeId = $this->assertSafeDispatchId($dispatchId);
        $this->ensureDirectoryExists();

        $markerPath = $this->finalizedMarkerPath($safeId);
        $tmpPath = $markerPath.'.tmp.'.bin2hex(random_bytes(6));
        $payload = $this->jcs->canonicalizeValue([
            'dispatch_id' => $safeId,
            'finalized' => true,
        ], zeroFloat: true);

        $this->atomicWriteWithFsync($tmpPath, $markerPath, $payload);
    }

    /**
     * Reads and verifies a single stored receipt by `dispatchId`.
     *
     * @return ?array{
     *   dispatch_id: string,
     *   path: string,
     *   receipt_sha256: string,
     *   finalized: bool,
     *   receipt: array<string, mixed>
     * }
     */
    #[\NoDiscard]
    public function readReceipt(string $dispatchId): ?array
    {
        $safeId = $this->assertSafeDispatchId($dispatchId);
        $path = $this->receiptPath($safeId);
        if (! is_file($path)) {
            return null;
        }

        $parsed = $this->parseAndVerifyReceiptFile($path);
        $parsed['finalized'] = is_file($this->finalizedMarkerPath($safeId));

        return $parsed;
    }

    /**
     * Returns all fsynced receipts on disk that have not yet been finalized (`SIGKILL` recovery scan).
     *
     * @return list<array{
     *   dispatch_id: string,
     *   path: string,
     *   receipt_sha256: string,
     *   receipt: array<string, mixed>
     * }>
     */
    #[\NoDiscard]
    public function listUnfinalizedReceipts(): array
    {
        $dir = rtrim($this->storageDirectory, '/');
        if (! is_dir($dir)) {
            return [];
        }

        $entries = scandir($dir);
        if (! is_array($entries)) {
            return [];
        }

        sort($entries, SORT_STRING);
        $pending = [];

        foreach ($entries as $entry) {
            if (! str_ends_with($entry, '.receipt.json')) {
                continue;
            }
            $dispatchId = substr($entry, 0, -strlen('.receipt.json'));
            if (preg_match(self::DISPATCH_ID_PATTERN, $dispatchId) !== 1) {
                continue;
            }
            if (is_file($this->finalizedMarkerPath($dispatchId))) {
                continue;
            }

            $pending[] = $this->parseAndVerifyReceiptFile($dir.'/'.$entry);
        }

        return $pending;
    }

    /**
     * @return array{
     *   dispatch_id: string,
     *   path: string,
     *   receipt_sha256: string,
     *   receipt: array<string, mixed>
     * }
     */
    private function parseAndVerifyReceiptFile(string $path): array
    {
        $raw = file_get_contents($path);
        if (! is_string($raw) || $raw === '') {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'ai.receipt_corrupted',
                detail: sprintf('Metering receipt "%s" could not be read.', basename($path)),
                httpStatusOverride: 500,
            );
        }

        try {
            $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'ai.receipt_corrupted',
                detail: sprintf('Metering receipt "%s" contains invalid JSON.', basename($path)),
                httpStatusOverride: 500,
                previous: $exception,
            );
        }

        if (! is_array($decoded)
            || ! is_string($decoded['dispatch_id'] ?? null)
            || ! is_string($decoded['receipt_sha256'] ?? null)
            || ! is_array($decoded['receipt'] ?? null)
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'ai.receipt_corrupted',
                detail: sprintf('Metering receipt "%s" is missing mandatory envelope fields.', basename($path)),
                httpStatusOverride: 500,
            );
        }

        /** @var array<string, mixed> $receipt */
        $receipt = $decoded['receipt'];
        $recomputedSha = hash('sha256', $this->jcs->canonicalizeValue($receipt, zeroFloat: true));
        if (! hash_equals($recomputedSha, $decoded['receipt_sha256'])) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'ai.receipt_integrity_mismatch',
                detail: sprintf('Metering receipt "%s" SHA-256 integrity check failed.', basename($path)),
                httpStatusOverride: 500,
            );
        }

        return [
            'dispatch_id' => $decoded['dispatch_id'],
            'path' => $path,
            'receipt_sha256' => $decoded['receipt_sha256'],
            'receipt' => $receipt,
        ];
    }

    private function atomicWriteWithFsync(string $tmpPath, string $finalPath, string $bytes): void
    {
        $handle = fopen($tmpPath, 'wb');
        if ($handle === false) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'ai.receipt_write_failed',
                detail: sprintf('Failed to open temporary receipt file "%s".', basename($tmpPath)),
                httpStatusOverride: 500,
            );
        }

        try {
            $written = fwrite($handle, $bytes);
            if ($written !== strlen($bytes) || ! fflush($handle) || ! fsync($handle)) {
                throw new DomainProblem(
                    category: ProblemCategory::Internal,
                    errorCode: 'ai.receipt_fsync_failed',
                    detail: sprintf('Failed to fsync receipt file "%s" to durable storage (S05).', basename($finalPath)),
                    httpStatusOverride: 500,
                );
            }
        } finally {
            fclose($handle);
        }

        if (! rename($tmpPath, $finalPath)) {
            @unlink($tmpPath);

            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'ai.receipt_write_failed',
                detail: sprintf('Failed atomic rename for receipt "%s".', basename($finalPath)),
                httpStatusOverride: 500,
            );
        }

        // Best-effort directory fsync for POSIX rename durability
        $dirHandle = @fopen(dirname($finalPath), 'r');
        if (is_resource($dirHandle)) {
            @fsync($dirHandle);
            fclose($dirHandle);
        }
    }

    private function ensureDirectoryExists(): void
    {
        $dir = rtrim($this->storageDirectory, '/');
        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'ai.receipt_store_directory_invalid',
                detail: sprintf('Unable to create ReceiptStore directory "%s".', $dir),
                httpStatusOverride: 500,
            );
        }
    }

    private function assertSafeDispatchId(string $dispatchId): string
    {
        if (preg_match(self::DISPATCH_ID_PATTERN, $dispatchId) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.invalid_dispatch_id',
                detail: sprintf('Invalid dispatch_id "%s" for ReceiptStore.', $dispatchId),
                httpStatusOverride: 422,
            );
        }

        return $dispatchId;
    }

    private function receiptPath(string $safeDispatchId): string
    {
        return rtrim($this->storageDirectory, '/').'/'.$safeDispatchId.'.receipt.json';
    }

    private function finalizedMarkerPath(string $safeDispatchId): string
    {
        return rtrim($this->storageDirectory, '/').'/'.$safeDispatchId.'.captured';
    }
}

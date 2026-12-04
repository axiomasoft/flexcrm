<?php

declare(strict_types=1);

namespace App\Http\Streaming;

use Closure;
use FlexCrm\Modules\DocumentVault\Application\Services\SegmentedSecretStreamCipher;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\IdleTxGuard;
use Illuminate\Database\ConnectionInterface;

/**
 * S04 Data-Plane zero-transaction streaming pipeline (`DB::transactionLevel() === 0`).
 *
 * Delegates to {@see SegmentedSecretStreamCipher::streamSinglePass4MiB()} with `O(4 MiB)` bounded memory:
 * `SHA-256` -> `ClamAV 1.5.5 (zINSTREAM\0)` -> `SegmentedSecretStreamCipher (XChaCha20-Poly1305)` -> `S3 PUT (If-None-Match: "*")`.
 * Zero plaintext is ever buffered in full or written to local disk / S3.
 */
final readonly class ZeroTxStream
{
    public const int CHUNK_BYTES = SegmentedSecretStreamCipher::SEGMENT_BYTES;
    public const int CLAMAV_FRAME_BYTES = SegmentedSecretStreamCipher::CLAMAV_FRAME_BYTES;
    public const string CLAMAV_STREAM_PREFIX = SegmentedSecretStreamCipher::CLAMAV_STREAM_PREFIX;
    public const string S3_CONDITIONAL_PUT_HEADER = SegmentedSecretStreamCipher::S3_CONDITIONAL_PUT_HEADER;
    public const string S3_CONDITIONAL_PUT_VALUE = SegmentedSecretStreamCipher::S3_CONDITIONAL_PUT_VALUE;

    public function __construct(
        private SegmentedSecretStreamCipher $cipher = new SegmentedSecretStreamCipher(),
    ) {}

    /**
     * Streams a TUS upload body through Phase A -> B -> C -> D without holding a DB transaction during I/O.
     *
     * @param resource $sourceStream
     * @param Closure(): array<string, mixed> $phaseAReadMeta Runs short meta-TX (must commit/close before returning)
     * @param Closure(string, bool): ?string $clamAvTransport Incremental `zINSTREAM\0` chunk/final sender
     * @param Closure(string, Closure(): ?string, array<string, string>): array<string, mixed> $s3ConditionalWriter Pull-based writer with `If-None-Match: "*"`
     * @param Closure(array<string, mixed>): array<string, mixed> $phaseDCommitMeta Runs short final UPDATE TX
     * @param ?Closure(string): string $dekWrapper Optional KMS/KEK wrapper for generated 256-bit DEK
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function upload(
        mixed $sourceStream,
        string $identity,
        ?ConnectionInterface $db,
        Closure $phaseAReadMeta,
        Closure $clamAvTransport,
        Closure $s3ConditionalWriter,
        Closure $phaseDCommitMeta,
        ?string $expectedSha256 = null,
        ?Closure $dekWrapper = null,
    ): array {
        // Phase A: Short metadata transaction (<= 2-3 ms)
        $meta = $phaseAReadMeta();

        // Phase B: S04 barrier — guarantee connection is returned to PgBouncer transaction pool
        IdleTxGuard::assertZeroTransactions($db);

        $storageKey = (string) ($meta['storage_key'] ?? 'blobs/'.bin2hex(random_bytes(16)).'.enc');

        // Phase C: Single-pass O(4 MiB) streaming pipeline
        $streamed = $this->cipher->streamSinglePass4MiB(
            sourceStream: $sourceStream,
            identity: $identity,
            storageKey: $storageKey,
            clamAvTransport: $clamAvTransport,
            s3ConditionalWriter: $s3ConditionalWriter,
            beforeChunkIo: static fn () => IdleTxGuard::assertZeroTransactions($db),
            expectedSha256: $expectedSha256,
            dekWrapper: $dekWrapper,
        );

        // Phase D: Final short UPDATE TX (<= 3 ms)
        return $phaseDCommitMeta($streamed);
    }

    /**
     * Streams and decrypts an encrypted S3 object without holding any DB transaction (`S04`).
     *
     * @param Closure(): array{identity: string, dek: string, storage_key: string} $phaseAReadMeta
     * @param Closure(string): resource $s3Reader
     * @param resource $outputStream
     */
    #[\NoDiscard]
    public function download(
        ?ConnectionInterface $db,
        Closure $phaseAReadMeta,
        Closure $s3Reader,
        mixed $outputStream,
    ): int {
        if (! is_resource($outputStream)) {
            throw DocumentVaultProblems::fromCode('stream_unavailable', 503, retryable: true);
        }

        $meta = $phaseAReadMeta();
        IdleTxGuard::assertZeroTransactions($db);

        $cipherStream = $s3Reader($meta['storage_key']);
        if (! is_resource($cipherStream)) {
            throw DocumentVaultProblems::fromCode('blob_not_found', 404);
        }

        $dek = $meta['dek'];
        try {
            IdleTxGuard::assertZeroTransactions($db);

            return $this->cipher->decryptStream($cipherStream, $outputStream, $meta['identity'], $dek);
        } finally {
            sodium_memzero($dek);
            fclose($cipherStream);
        }
    }

    public static function encodeClamFrames(string $bytes): string
    {
        return SegmentedSecretStreamCipher::encodeClamFrames($bytes);
    }
}

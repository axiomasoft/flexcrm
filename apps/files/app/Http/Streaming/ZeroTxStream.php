<?php

declare(strict_types=1);

namespace App\Http\Streaming;

use Closure;
use FlexCrm\Modules\DocumentVault\Application\Services\SegmentedSecretStreamCipher;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\IdleTxGuard;
use Illuminate\Database\ConnectionInterface;
use Throwable;

/**
 * S04 Data-Plane zero-transaction streaming pipeline (`DB::transactionLevel() === 0`).
 *
 * Processes uploads in a single pass of `4 MiB` (`4_194_304` byte) chunks:
 * `SHA-256` -> `ClamAV 1.5.5 (zINSTREAM\0)` -> `SegmentedSecretStreamCipher (XChaCha20-Poly1305)` -> `S3 PUT (If-None-Match: "*")`.
 * Zero plaintext is ever written to local disk or S3.
 */
final readonly class ZeroTxStream
{
    public const int CHUNK_BYTES = 4_194_304;
    public const int CLAMAV_FRAME_BYTES = 65_536;
    public const string CLAMAV_STREAM_PREFIX = "zINSTREAM\0";
    public const string S3_CONDITIONAL_PUT_HEADER = 'If-None-Match';
    public const string S3_CONDITIONAL_PUT_VALUE = '*';

    public function __construct(
        private SegmentedSecretStreamCipher $cipher = new SegmentedSecretStreamCipher(),
    ) {}

    /**
     * Streams a TUS upload body through Phase A -> B -> C -> D without holding a DB transaction during I/O.
     *
     * @param resource $sourceStream
     * @param Closure(): array<string, mixed> $phaseAReadMeta Runs short meta-TX (must commit/close before returning)
     * @param Closure(string): string $clamAvTransport Sends raw `zINSTREAM\0` payload and returns `stream: OK\0` / `FOUND`
     * @param Closure(string, resource|string, array<string, string>): array<string, mixed> $s3ConditionalWriter Writes ciphertext with `If-None-Match: "*"`
     * @param Closure(array{sha256_plain: string, ciphertext_bytes: int, plaintext_bytes: int, dek_wrapped: string, s3_receipt: array<string, mixed>}): array<string, mixed> $phaseDCommitMeta Runs short final UPDATE TX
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
        if (! is_resource($sourceStream)) {
            throw DocumentVaultProblems::fromCode('invalid_upload_chunk', 422, detail: 'Upload body must be a readable stream resource.');
        }

        // Phase A: Short metadata transaction (<= 2-3 ms)
        $meta = $phaseAReadMeta();

        // Phase B: S04 barrier — guarantee connection is returned to PgBouncer transaction pool
        IdleTxGuard::assertZeroTransactions($db);

        // Phase C: Single-pass 4 MiB pipeline (0 plaintext on disk/S3)
        $dek = $this->cipher->generateKey();
        $shaCtx = hash_init('sha256');
        $encryptor = $this->cipher->createIncrementalEncryptor($identity, $dek);
        $clamPayload = self::CLAMAV_STREAM_PREFIX;
        $ciphertextBuffer = fopen('php://temp', 'w+b');
        if ($ciphertextBuffer === false) {
            sodium_memzero($dek);
            throw DocumentVaultProblems::fromCode('stream_allocation_failed', 503, retryable: true);
        }

        $plaintextBytes = 0;
        $ciphertextBytes = 0;
        $chunksProcessed = 0;

        try {
            $pending = self::readChunk($sourceStream, self::CHUNK_BYTES);
            if ($pending === '') {
                IdleTxGuard::assertZeroTransactions($db);
                $sealed = $encryptor('', true);
                fwrite($ciphertextBuffer, $sealed);
                $ciphertextBytes += strlen($sealed);
                ++$chunksProcessed;
            } else {
                while ($pending !== '') {
                    IdleTxGuard::assertZeroTransactions($db);

                    $next = self::readChunk($sourceStream, self::CHUNK_BYTES);
                    $isLast = $next === '';

                    $plaintextBytes += strlen($pending);
                    hash_update($shaCtx, $pending);
                    $clamPayload .= self::encodeClamFrames($pending);

                    $sealed = $encryptor($pending, $isLast);
                    fwrite($ciphertextBuffer, $sealed);
                    $ciphertextBytes += strlen($sealed);

                    $pending = $next;
                    ++$chunksProcessed;
                }
            }

            $clamPayload .= pack('N', 0);
            $sha256Plain = hash_final($shaCtx);

            if ($expectedSha256 !== null && ! hash_equals(strtolower($expectedSha256), $sha256Plain)) {
                throw DocumentVaultProblems::fromCode(
                    'sha256_mismatch',
                    422,
                    detail: 'Uploaded content SHA-256 does not match the declared digest.',
                );
            }

            IdleTxGuard::assertZeroTransactions($db);
            $this->assertClamClean($clamAvTransport, $clamPayload);

            rewind($ciphertextBuffer);
            $storageKey = (string) ($meta['storage_key'] ?? ('blobs/'.$sha256Plain.'.enc'));
            $headers = [
                self::S3_CONDITIONAL_PUT_HEADER => self::S3_CONDITIONAL_PUT_VALUE,
                'Content-Type' => 'application/octet-stream',
                'X-Vault-Cipher' => 'XChaCha20-Poly1305',
            ];

            IdleTxGuard::assertZeroTransactions($db);
            $s3Receipt = $s3ConditionalWriter($storageKey, $ciphertextBuffer, $headers);

            $dekWrapped = $dekWrapper !== null
                ? $dekWrapper($dek)
                : base64_encode($dek);

            // Phase D: Final short UPDATE TX (<= 3 ms)
            return $phaseDCommitMeta([
                'sha256_plain' => $sha256Plain,
                'plaintext_bytes' => $plaintextBytes,
                'ciphertext_bytes' => $ciphertextBytes,
                'chunks_processed' => $chunksProcessed,
                'dek_wrapped' => $dekWrapped,
                's3_receipt' => $s3Receipt,
                's3_headers' => $headers,
            ]);
        } finally {
            sodium_memzero($dek);
            fclose($ciphertextBuffer);
        }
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
        $frames = '';
        $offset = 0;
        $total = strlen($bytes);
        while ($offset < $total) {
            $slice = substr($bytes, $offset, self::CLAMAV_FRAME_BYTES);
            $frames .= pack('N', strlen($slice)).$slice;
            $offset += strlen($slice);
        }

        return $frames;
    }

    private function assertClamClean(Closure $clamAvTransport, string $clamPayload): void
    {
        try {
            $reply = $clamAvTransport($clamPayload);
        } catch (Throwable $failure) {
            throw DocumentVaultProblems::fromCode(
                'malware_scan_unavailable',
                503,
                retryable: true,
                detail: 'ClamAV 1.5.5 malware scanner is unavailable.',
            );
        }

        $trimmed = rtrim((string) $reply, "\0\r\n ");
        if (str_contains($trimmed, 'FOUND')) {
            throw DocumentVaultProblems::fromCode(
                'blob_infected',
                422,
                detail: 'ClamAV malware scanner detected an infected payload.',
            );
        }

        if ($trimmed !== 'stream: OK') {
            throw DocumentVaultProblems::fromCode(
                'malware_scan_unavailable',
                503,
                retryable: true,
                detail: 'ClamAV malware scanner returned an unexpected response.',
            );
        }
    }

    /**
     * @param resource $stream
     */
    private static function readChunk(mixed $stream, int $maxBytes): string
    {
        $buf = '';
        while (strlen($buf) < $maxBytes && ! feof($stream)) {
            $part = fread($stream, $maxBytes - strlen($buf));
            if ($part === false || $part === '') {
                break;
            }
            $buf .= $part;
        }

        return $buf;
    }
}

<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Services;

use Closure;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use HashContext;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Single-pass 4 MiB segmented XChaCha20-Poly1305 cipher (`ext-sodium` secretstream, S04 Data-Plane).
 *
 * Wire format:
 * - 23-byte magic header `"VAULTER-SECRETSTREAM-1\0"`
 * - 24-byte `sodium_crypto_secretstream_xchacha20poly1305` stream header
 * - N encrypted records of at most `4 MiB + 17 bytes` (`4_194_321` bytes)
 */
final readonly class SegmentedSecretStreamCipher
{
    public const string HEADER_MAGIC = "VAULTER-SECRETSTREAM-1\0";
    public const int HEADER_MAGIC_BYTES = 23;
    public const int SEGMENT_BYTES = 4_194_304;
    public const int STREAM_HEADER_BYTES = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES;
    public const int AEAD_OVERHEAD_BYTES = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;
    public const int KEY_BYTES = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES;

    public const int CLAMAV_FRAME_BYTES = 65_536;
    public const string CLAMAV_STREAM_PREFIX = "zINSTREAM\0";
    public const string S3_CONDITIONAL_PUT_HEADER = 'If-None-Match';
    public const string S3_CONDITIONAL_PUT_VALUE = '*';

    /**
     * Generates a fresh 256-bit XChaCha20-Poly1305 DEK.
     */
    #[\NoDiscard]
    public function generateKey(): string
    {
        return sodium_crypto_secretstream_xchacha20poly1305_keygen();
    }

    /**
     * Executes a single-pass `O(4 MiB)` bounded-memory streaming pipeline:
     * `read(<=4 MiB)` -> `SHA-256` -> `ClamAV (zINSTREAM\0)` -> `XChaCha20-Poly1305` -> `S3 (If-None-Match: "*")`.
     *
     * @param resource $sourceStream
     * @param Closure(string, bool): ?string $clamAvTransport Incremental ClamAV frame sender (`($frameBytes, $isFinal)` -> reply on final)
     * @param Closure(string, Closure(): ?string, array<string, string>): array<string, mixed> $s3ConditionalWriter Pull-based writer receiving `($storageKey, $nextCipherChunk, $headers)`
     * @param ?Closure(): void $beforeChunkIo Optional S04 zero-TX guard invoked before every I/O step
     * @param ?Closure(string): string $dekWrapper Optional KMS wrapper for the DEK
     * @return array{
     *     sha256_plain: ?string,
     *     hash_state: ?string,
     *     plaintext_bytes: int,
     *     ciphertext_bytes: int,
     *     chunks_processed: int,
     *     is_final: bool,
     *     dek_wrapped: ?string,
     *     s3_receipt: array<string, mixed>,
     *     s3_headers: array<string, string>,
     * }
     */
    #[\NoDiscard]
    public function streamSinglePass4MiB(
        mixed $sourceStream,
        string $identity,
        string $storageKey,
        Closure $clamAvTransport,
        Closure $s3ConditionalWriter,
        ?Closure $beforeChunkIo = null,
        ?string $expectedSha256 = null,
        ?Closure $dekWrapper = null,
        ?int $maxChunkBytes = null,
        ?int $totalExpectedBytes = null,
        int $baseOffset = 0,
        ?HashContext $initialHashContext = null,
        array $extraS3Headers = [],
        #[SensitiveParameter] ?string $sessionDek = null,
    ): array {
        if (! is_resource($sourceStream)) {
            throw DocumentVaultProblems::fromCode('invalid_upload_chunk', 422, detail: 'Upload body must be a readable stream resource.');
        }

        if ($beforeChunkIo !== null) {
            $beforeChunkIo();
        }

        if ($sessionDek !== null) {
            self::assertKey($sessionDek);
            $dek = $sessionDek;
        } else {
            $dek = $this->generateKey();
        }
        $shaCtx = $initialHashContext !== null ? hash_copy($initialHashContext) : hash_init('sha256');
        $encryptor = $this->createIncrementalEncryptor($identity, $dek);

        $plaintextBytes = 0;
        $ciphertextBytes = 0;
        $chunksProcessed = 0;
        $clamStarted = false;
        $streamFinished = false;
        $finalSha256 = null;
        $isFinalUpload = $totalExpectedBytes === null;

        try {
            $pending = self::readBoundedChunk($sourceStream, self::SEGMENT_BYTES, $maxChunkBytes, $plaintextBytes);
            $eofReached = false;

            $nextCipherChunk = function () use (
                $sourceStream,
                &$pending,
                &$eofReached,
                &$plaintextBytes,
                &$ciphertextBytes,
                &$chunksProcessed,
                &$clamStarted,
                &$streamFinished,
                &$finalSha256,
                &$isFinalUpload,
                $maxChunkBytes,
                $totalExpectedBytes,
                $baseOffset,
                $shaCtx,
                $encryptor,
                $clamAvTransport,
                $beforeChunkIo,
                $expectedSha256,
            ): ?string {
                if ($streamFinished) {
                    return null;
                }

                if ($beforeChunkIo !== null) {
                    $beforeChunkIo();
                }

                if ($chunksProcessed === 0 && $pending === '') {
                    if ($totalExpectedBytes !== null && $totalExpectedBytes > 0) {
                        throw DocumentVaultProblems::fromCode('invalid_upload_chunk', 422, detail: 'Empty PATCH chunk is invalid while upload bytes remain.');
                    }
                    $isFinalUpload = true;
                    $this->sendClamHeaderAndFrames($clamAvTransport, $clamStarted, '');
                    $this->finalizeClamScan($clamAvTransport);
                    $finalSha256 = hash_final($shaCtx);
                    $this->assertExpectedSha256($expectedSha256, $finalSha256);

                    $sealed = $encryptor('', true);
                    $ciphertextBytes += strlen($sealed);
                    ++$chunksProcessed;
                    $streamFinished = true;

                    return $sealed;
                }

                if ($pending !== '') {
                    $accountedRead = $plaintextBytes + strlen($pending);
                    $remainingBudget = $maxChunkBytes !== null ? max(0, $maxChunkBytes - $accountedRead) : null;
                    $next = $remainingBudget === 0
                        ? self::assertNoOverflow($sourceStream, $maxChunkBytes)
                        : self::readBoundedChunk($sourceStream, self::SEGMENT_BYTES, $maxChunkBytes, $accountedRead);

                    $isLastChunkInStream = $next === '';
                    if ($isLastChunkInStream && $maxChunkBytes !== null && ($accountedRead + strlen($next)) >= $maxChunkBytes) {
                        self::assertNoOverflow($sourceStream, $maxChunkBytes);
                    }

                    $chunkLen = strlen($pending);
                    $plaintextBytes += $chunkLen;
                    hash_update($shaCtx, $pending);
                    $this->sendClamHeaderAndFrames($clamAvTransport, $clamStarted, $pending);

                    $sealed = $encryptor($pending, $isLastChunkInStream);
                    $ciphertextBytes += strlen($sealed);
                    $pending = $next;
                    ++$chunksProcessed;

                    if ($isLastChunkInStream) {
                        $eofReached = true;
                        $isFinalUpload = $totalExpectedBytes === null || ($baseOffset + $plaintextBytes) === $totalExpectedBytes;
                        $this->finalizeClamScan($clamAvTransport);
                        if ($isFinalUpload) {
                            $finalSha256 = hash_final($shaCtx);
                            $this->assertExpectedSha256($expectedSha256, $finalSha256);
                        }
                        $streamFinished = true;
                    }

                    return $sealed;
                }

                if (! $eofReached) {
                    $eofReached = true;
                    $isFinalUpload = $totalExpectedBytes === null || ($baseOffset + $plaintextBytes) === $totalExpectedBytes;
                    if ($clamStarted) {
                        $this->finalizeClamScan($clamAvTransport);
                    }
                    if ($isFinalUpload) {
                        $finalSha256 = hash_final($shaCtx);
                        $this->assertExpectedSha256($expectedSha256, $finalSha256);
                    }
                }
                $streamFinished = true;

                return null;
            };

            $headers = [
                self::S3_CONDITIONAL_PUT_HEADER => self::S3_CONDITIONAL_PUT_VALUE,
                'Content-Type' => 'application/octet-stream',
                'X-Vault-Cipher' => 'XChaCha20-Poly1305',
            ] + $extraS3Headers;

            if ($beforeChunkIo !== null) {
                $beforeChunkIo();
            }

            $s3Receipt = $s3ConditionalWriter($storageKey, $nextCipherChunk, $headers);
            while (! $streamFinished) {
                if ($nextCipherChunk() === null) {
                    break;
                }
            }

            $dekWrapped = $dekWrapper !== null ? $dekWrapper($dek) : base64_encode($dek);

            return [
                'sha256_plain' => $finalSha256,
                'hash_state' => $isFinalUpload ? null : base64_encode(serialize($shaCtx)),
                'plaintext_bytes' => $plaintextBytes,
                'ciphertext_bytes' => $ciphertextBytes,
                'chunks_processed' => $chunksProcessed,
                'is_final' => $isFinalUpload,
                'dek_wrapped' => $dekWrapped,
                's3_receipt' => $s3Receipt,
                's3_headers' => $headers,
            ];
        } finally {
            sodium_memzero($dek);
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

    private function sendClamHeaderAndFrames(Closure $clamAvTransport, bool &$clamStarted, string $plaintextChunk): void
    {
        $payload = '';
        if (! $clamStarted) {
            $payload .= self::CLAMAV_STREAM_PREFIX;
            $clamStarted = true;
        }
        if ($plaintextChunk !== '') {
            $payload .= self::encodeClamFrames($plaintextChunk);
        }

        if ($payload === '') {
            return;
        }

        try {
            $earlyReply = $clamAvTransport($payload, false);
        } catch (Throwable) {
            throw DocumentVaultProblems::fromCode(
                'malware_scan_unavailable',
                503,
                retryable: true,
                detail: 'ClamAV 1.5.5 malware scanner is unavailable.',
            );
        }

        if (is_string($earlyReply) && str_contains($earlyReply, 'FOUND')) {
            throw DocumentVaultProblems::fromCode(
                'blob_infected',
                422,
                detail: 'ClamAV malware scanner detected an infected payload.',
            );
        }
    }

    private function finalizeClamScan(Closure $clamAvTransport): void
    {
        try {
            $reply = $clamAvTransport(pack('N', 0), true);
        } catch (Throwable) {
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

    private function assertExpectedSha256(?string $expectedSha256, string $actualSha256): void
    {
        if ($expectedSha256 !== null && ! hash_equals(strtolower($expectedSha256), $actualSha256)) {
            throw DocumentVaultProblems::fromCode(
                'sha256_mismatch',
                422,
                detail: 'Uploaded content SHA-256 does not match the declared digest.',
            );
        }
    }

    /**
     * @param resource $stream
     */
    private static function readBoundedChunk(mixed $stream, int $targetBytes, ?int $maxTotalBytes, int $alreadyRead): string
    {
        $limit = $maxTotalBytes !== null ? min($targetBytes, max(0, $maxTotalBytes - $alreadyRead)) : $targetBytes;
        if ($limit === 0) {
            return '';
        }

        $buf = '';
        while (strlen($buf) < $limit && ! feof($stream)) {
            $part = fread($stream, $limit - strlen($buf));
            if ($part === false || $part === '') {
                break;
            }
            $buf .= $part;
        }

        return $buf;
    }

    /**
     * @param resource $stream
     */
    private static function assertNoOverflow(mixed $stream, ?int $maxTotalBytes): string
    {
        if ($maxTotalBytes === null || feof($stream)) {
            return '';
        }

        $extra = fread($stream, 1);
        if (is_string($extra) && $extra !== '') {
            throw DocumentVaultProblems::fromCode(
                'payload_too_large',
                413,
                detail: 'Uploaded chunk exceeds declared upload session byte_size.',
            );
        }

        return '';
    }

    /**
     * Encrypts a plaintext stream into a ciphertext stream in 4 MiB segments without buffering the whole object.
     *
     * @param resource $plaintext
     * @param resource $ciphertext
     */
    public function encryptStream(
        mixed $plaintext,
        mixed $ciphertext,
        string $identity,
        #[SensitiveParameter] string $dek,
    ): int {
        self::assertKey($dek);
        if (! is_resource($plaintext) || ! is_resource($ciphertext)) {
            throw new InvalidArgumentException('Plaintext and ciphertext must be valid PHP stream resources.');
        }

        [$state, $streamHeader] = sodium_crypto_secretstream_xchacha20poly1305_init_push($dek);
        fwrite($ciphertext, self::HEADER_MAGIC.$streamHeader);
        $writtenBytes = self::HEADER_MAGIC_BYTES + self::STREAM_HEADER_BYTES;
        $segmentIndex = 0;

        $pending = $this->readSegment($plaintext);
        if ($pending === '') {
            $sealed = sodium_crypto_secretstream_xchacha20poly1305_push(
                $state,
                '',
                self::segmentAad($identity, 0),
                SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL,
            );
            fwrite($ciphertext, pack('N', strlen($sealed)).$sealed);

            return $writtenBytes + 4 + strlen($sealed);
        }

        while ($pending !== '') {
            $next = $this->readSegment($plaintext);
            $isLast = $next === '';
            $tag = $isLast
                ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL
                : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;

            $sealed = sodium_crypto_secretstream_xchacha20poly1305_push(
                $state,
                $pending,
                self::segmentAad($identity, $segmentIndex),
                $tag,
            );
            $frame = pack('N', strlen($sealed)).$sealed;
            fwrite($ciphertext, $frame);
            $writtenBytes += strlen($frame);

            $pending = $next;
            ++$segmentIndex;
        }

        return $writtenBytes;
    }

    /**
     * Decrypts a segmented ciphertext stream into a plaintext stream, verifying AEAD tags and `TAG_FINAL`.
     *
     * @param resource $ciphertext
     * @param resource $plaintext
     */
    public function decryptStream(
        mixed $ciphertext,
        mixed $plaintext,
        string $identity,
        #[SensitiveParameter] string $dek,
    ): int {
        self::assertKey($dek);
        if (! is_resource($ciphertext) || ! is_resource($plaintext)) {
            throw new InvalidArgumentException('Ciphertext and plaintext must be valid PHP stream resources.');
        }

        $magic = self::readExact($ciphertext, self::HEADER_MAGIC_BYTES);
        if (! hash_equals(self::HEADER_MAGIC, $magic)) {
            throw new RuntimeException('Invalid SegmentedSecretStreamCipher header magic.');
        }

        $streamHeader = self::readExact($ciphertext, self::STREAM_HEADER_BYTES);
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($streamHeader, $dek);
        $segmentIndex = 0;
        $plaintextBytes = 0;
        $finalSeen = false;

        while (! feof($ciphertext)) {
            $lenRaw = fread($ciphertext, 4);
            if ($lenRaw === false || $lenRaw === '') {
                break;
            }
            if (strlen($lenRaw) !== 4) {
                throw new RuntimeException('Truncated ciphertext segment length frame.');
            }
            /** @var array{1: int} $unpacked */
            $unpacked = unpack('N', $lenRaw);
            $frameLen = $unpacked[1];
            if ($frameLen < self::AEAD_OVERHEAD_BYTES || $frameLen > self::SEGMENT_BYTES + self::AEAD_OVERHEAD_BYTES) {
                throw new RuntimeException('Ciphertext segment length exceeds 4 MiB bound.');
            }

            $sealed = self::readExact($ciphertext, $frameLen);
            $pulled = sodium_crypto_secretstream_xchacha20poly1305_pull(
                $state,
                $sealed,
                self::segmentAad($identity, $segmentIndex),
            );
            if ($pulled === false) {
                throw new RuntimeException('XChaCha20-Poly1305 AEAD verification failed.');
            }

            [$plainChunk, $tag] = $pulled;
            if ($plainChunk !== '') {
                fwrite($plaintext, $plainChunk);
                $plaintextBytes += strlen($plainChunk);
            }

            ++$segmentIndex;
            if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                $finalSeen = true;
                break;
            }
        }

        if (! $finalSeen) {
            throw new RuntimeException('Ciphertext stream truncated before TAG_FINAL.');
        }

        return $plaintextBytes;
    }

    /**
     * Opens an incremental single-pass chunk encryptor closure for streaming pipelines (`ZeroTxStream`).
     *
     * @return \Closure(string, bool): string Accepts `(plaintextChunk, isLast)` and emits framed ciphertext bytes
     */
    #[\NoDiscard]
    public function createIncrementalEncryptor(
        string $identity,
        #[SensitiveParameter] string $dek,
    ): \Closure {
        self::assertKey($dek);
        [$state, $streamHeader] = sodium_crypto_secretstream_xchacha20poly1305_init_push($dek);
        $headerEmitted = false;
        $segmentIndex = 0;
        $finalized = false;

        return static function (string $chunk, bool $isLast) use (
            &$state,
            &$headerEmitted,
            &$segmentIndex,
            &$finalized,
            $streamHeader,
            $identity,
        ): string {
            if ($finalized) {
                throw new RuntimeException('Cannot encrypt additional chunks after final segment.');
            }
            if (strlen($chunk) > self::SEGMENT_BYTES) {
                throw new InvalidArgumentException('Chunk exceeds 4 MiB segment limit.');
            }

            $out = '';
            if (! $headerEmitted) {
                $out .= self::HEADER_MAGIC.$streamHeader;
                $headerEmitted = true;
            }

            $tag = $isLast
                ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL
                : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;

            $sealed = sodium_crypto_secretstream_xchacha20poly1305_push(
                $state,
                $chunk,
                self::segmentAad($identity, $segmentIndex),
                $tag,
            );
            ++$segmentIndex;
            if ($isLast) {
                $finalized = true;
            }

            return $out.pack('N', strlen($sealed)).$sealed;
        };
    }

    private static function assertKey(#[SensitiveParameter] string $dek): void
    {
        if (strlen($dek) !== self::KEY_BYTES) {
            throw new InvalidArgumentException(sprintf('DEK must be strictly %d bytes.', self::KEY_BYTES));
        }
    }

    private static function segmentAad(string $identity, int $index): string
    {
        return $identity.'|'.$index;
    }

    /**
     * @param resource $stream
     */
    private function readSegment(mixed $stream): string
    {
        $buffer = '';
        while (strlen($buffer) < self::SEGMENT_BYTES && ! feof($stream)) {
            $chunk = fread($stream, self::SEGMENT_BYTES - strlen($buffer));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $buffer .= $chunk;
        }

        return $buffer;
    }

    /**
     * @param resource $stream
     */
    private static function readExact(mixed $stream, int $length): string
    {
        $buffer = '';
        while (strlen($buffer) < $length && ! feof($stream)) {
            $chunk = fread($stream, $length - strlen($buffer));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $buffer .= $chunk;
        }
        if (strlen($buffer) !== $length) {
            throw new RuntimeException('Unexpected EOF while reading encrypted stream.');
        }

        return $buffer;
    }
}

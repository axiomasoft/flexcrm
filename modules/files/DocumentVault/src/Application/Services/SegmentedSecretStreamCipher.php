<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Services;

use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;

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

    /**
     * Generates a fresh 256-bit XChaCha20-Poly1305 DEK.
     */
    #[\NoDiscard]
    public function generateKey(): string
    {
        return sodium_crypto_secretstream_xchacha20poly1305_keygen();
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

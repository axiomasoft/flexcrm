<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Crypto;

use InvalidArgumentException;
use SensitiveParameter;
use Vaulter\Media\Encryption\SegmentedSecretStreamCipher as SodiumSegments;

final readonly class SegmentedSecretStreamCipher
{
    public const HEADER = "VAULTER-SECRETSTREAM-1\0";
    public const HEADER_BYTES = 23;
    public const SEGMENT_BYTES = 4_194_304;
    public const RECORD_BYTES = 4_194_345;

    public function __construct(private SodiumSegments $segments) {}

    /** @param resource $plaintext @param resource $ciphertext */
    public function encrypt(mixed $plaintext, mixed $ciphertext, int $size, string $identity, #[SensitiveParameter] string $dek): void
    {
        if ($size < 0) {
            throw new InvalidArgumentException('Plaintext size must be nonnegative.');
        }
        $this->segments->encrypt($plaintext, $ciphertext, self::HEADER, $size, $identity, $dek);
    }

    /** @return array{offset: int, length: int, plaintext: int} */
    public function record(int $index, int $size): array
    {
        if ($index < 0 || $size < 0 || $index > intdiv(max(0, $size - 1), self::SEGMENT_BYTES)) {
            throw new InvalidArgumentException('Encrypted segment is outside the object.');
        }
        $length = min(self::SEGMENT_BYTES, $size - $index * self::SEGMENT_BYTES);

        return [
            'offset' => self::HEADER_BYTES + $index * self::RECORD_BYTES,
            'length' => $length + SodiumSegments::OVERHEAD,
            'plaintext' => $length,
        ];
    }

    public function decrypt(string $record, int $length, string $identity, int $index, #[SensitiveParameter] string $dek): string
    {
        return $this->segments->decrypt($record, $length, $identity, $index, $dek);
    }
}

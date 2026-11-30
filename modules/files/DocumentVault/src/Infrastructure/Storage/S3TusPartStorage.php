<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Storage;

use FlexChassis\Kernel\Database\LocalPortTransactionGuard;
use FlexCrm\Modules\DocumentVault\Contracts\TusPartStorage;
use FlexCrm\Modules\DocumentVault\Contracts\TusPart;
use Illuminate\Database\DatabaseManager;
use RuntimeException;
use Vaulter\Media\Cas\FlysystemStorageDriver;

final readonly class S3TusPartStorage implements TusPartStorage
{
    public function __construct(private DatabaseManager $database, private FlysystemStorageDriver $storage) {}

    public function write(TusPart $part, string $bytes): void
    {
        LocalPortTransactionGuard::refuseInsideTransaction($this->database->connection('pgsql'), self::class, __FUNCTION__);
        $deadline = hrtime(true) + 60_000_000_000;
        FlysystemStorageDriver::withinS3Budget(
            static fn (): float => max(0, $deadline - hrtime(true)) / 1_000_000_000,
            function () use ($part, $bytes): void {
                $stream = fopen('php://temp/maxmemory:8388608', 'w+b');
                try {
                    if ($stream === false || fwrite($stream, $bytes) !== $part->size || !rewind($stream)) {
                        throw new RuntimeException('Vault upload part could not be staged.');
                    }
                    $identity = $this->storage->writeObject($part->objectKey(), $stream, 'vaulter_s3', true, [
                        'ChecksumSHA256' => base64_encode(hex2bin($part->sha256)),
                    ]);
                    if ($identity === null) {
                        $this->read($part);
                    }
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
            },
        );
    }

    public function read(TusPart $part): string
    {
        LocalPortTransactionGuard::refuseInsideTransaction($this->database->connection('pgsql'), self::class, __FUNCTION__);
        $stream = $this->storage->readObject($part->objectKey(), 'vaulter_s3', null, null);
        if (!is_resource($stream)) {
            throw new RuntimeException('Vault upload part is missing.');
        }
        try {
            $bytes = stream_get_contents($stream, $part->size + 1);
            if ($bytes === false || strlen($bytes) !== $part->size || !hash_equals($part->sha256, hash('sha256', $bytes))) {
                throw new RuntimeException('Vault upload part failed verification.');
            }

            return $bytes;
        } finally {
            fclose($stream);
        }
    }
}

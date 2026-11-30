<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Storage;

use FlexChassis\Kernel\Database\LocalPortTransactionGuard;
use FlexCrm\Modules\DocumentVault\Contracts\BlobReader;
use FlexCrm\Modules\DocumentVault\Contracts\VaultBlob;
use FlexCrm\Modules\DocumentVault\Contracts\VaultKeyManagement;
use FlexCrm\Modules\DocumentVault\Domain\Crypto\BlobDataKey;
use FlexCrm\Modules\DocumentVault\Infrastructure\Crypto\SegmentedSecretStreamCipher;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\VaulterBlob;
use Illuminate\Database\DatabaseManager;
use RuntimeException;
use Throwable;
use Vaulter\Media\Cas\FlysystemStorageDriver;
use Vaulter\Media\Cas\Sha256ContentStore;
use Vaulter\Media\Encryption\EncryptedReadStream;

final readonly class EncryptedBlobReader implements BlobReader
{
    public function __construct(
        private DatabaseManager $database,
        private Sha256ContentStore $legacy,
        private FlysystemStorageDriver $storage,
        private SegmentedSecretStreamCipher $cipher,
        private VaultKeyManagement $keys,
    ) {}

    public function open(VaultBlob $blob): mixed
    {
        LocalPortTransactionGuard::refuseInsideTransaction($this->database->connection('pgsql'), self::class, __FUNCTION__);
        if ($blob->keyId === null || $blob->wrappedKey === null) {
            throw new RuntimeException('An encrypted Vault stream requires a key envelope.');
        }
        if (!str_starts_with($blob->wrappedKey, 'files-v1:')) {
            return $this->legacy->readBlob(VaulterBlob::forRead($blob)) ?: throw new RuntimeException('Vault blob is unavailable.');
        }

        if ($this->read($blob, 0, SegmentedSecretStreamCipher::HEADER_BYTES) !== SegmentedSecretStreamCipher::HEADER) {
            throw new RuntimeException('Invalid encrypted Vault header.');
        }
        $identity = BlobDataKey::identity($blob->company, $blob->storageKey, $blob->sha256, $blob->size);
        $dek = $this->keys->unwrap($blob->keyId, BlobDataKey::decode($blob->wrappedKey));
        $close = static function () use (&$dek): void {
            if ($dek !== null) {
                sodium_memzero($dek);
            }
        };
        $read = function (int $index) use ($blob, $identity, &$dek): string {
            $segment = $this->cipher->record($index, $blob->size);

            return $this->cipher->decrypt($this->read($blob, $segment['offset'], $segment['length']), $segment['plaintext'], $identity, $index, $dek);
        };
        try {
            if ($blob->size === 0) {
                $read(0);
            }

            return EncryptedReadStream::open($blob->size, $read, $close);
        } catch (Throwable $failure) {
            $close();
            throw $failure;
        }
    }

    private function read(VaultBlob $blob, int $offset, int $length): string
    {
        $stream = $this->storage->readObject($blob->storageKey, $blob->disk, $blob->version, $blob->etag, $offset, $length);
        if (!is_resource($stream)) {
            throw new RuntimeException('Encrypted Vault bytes are unavailable.');
        }
        try {
            $bytes = stream_get_contents($stream, $length + 1);
            if (!is_string($bytes) || strlen($bytes) !== $length) {
                throw new RuntimeException('Vault returned an invalid object range.');
            }

            return $bytes;
        } finally {
            fclose($stream);
        }
    }
}

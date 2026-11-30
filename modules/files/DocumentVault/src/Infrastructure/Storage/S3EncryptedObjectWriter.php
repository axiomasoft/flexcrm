<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Storage;

use FlexChassis\Kernel\Database\LocalPortTransactionGuard;
use FlexCrm\Modules\DocumentVault\Contracts\BlobReader;
use FlexCrm\Modules\DocumentVault\Contracts\EncryptedObjectWriter;
use FlexCrm\Modules\DocumentVault\Contracts\StagedUpload;
use FlexCrm\Modules\DocumentVault\Contracts\VaultBlob;
use FlexCrm\Modules\DocumentVault\Contracts\VaultKeyManagement;
use FlexCrm\Modules\DocumentVault\Domain\Crypto\BlobDataKey;
use FlexCrm\Modules\DocumentVault\Infrastructure\Crypto\SegmentedSecretStreamCipher;
use Illuminate\Database\DatabaseManager;
use RuntimeException;
use Vaulter\Media\Cas\FlysystemStorageDriver;

final readonly class S3EncryptedObjectWriter implements EncryptedObjectWriter
{
    public function __construct(
        private DatabaseManager $database,
        private FlysystemStorageDriver $storage,
        private BlobReader $blobs,
        private SegmentedSecretStreamCipher $cipher,
        private VaultKeyManagement $keys,
    ) {}

    public function promote(VaultBlob $intent, StagedUpload $staged, int $deadline): array
    {
        LocalPortTransactionGuard::refuseInsideTransaction($this->database->connection('pgsql'), self::class, __FUNCTION__);

        return FlysystemStorageDriver::withinS3Budget(
            static fn (): float => max(0, $deadline - hrtime(true)) / 1_000_000_000,
            fn (): array => $this->persist($intent, $staged),
        );
    }

    /** @return array{version: string, etag: string} */
    private function persist(VaultBlob $intent, StagedUpload $staged): array
    {
        if ($intent->version !== null) {
            $existing = $this->storage->identify($intent->storageKey, $intent->disk, $intent->version, $intent->etag);
            if ($existing === null) {
                throw new RuntimeException('The committed Vault object is missing.');
            }

            return $this->verifyExisting($intent, $existing);
        }
        if ($intent->keyId === null || $intent->wrappedKey === null) {
            throw new RuntimeException('Encrypted Vault promotion requires a wrapped DEK.');
        }
        $ciphertext = tmpfile();
        if ($ciphertext === false) {
            throw new RuntimeException('Unable to allocate encrypted Vault staging.');
        }
        $source = null;
        $dek = null;
        try {
            $source = $staged->readStream();
            $dek = $this->keys->unwrap($intent->keyId, BlobDataKey::decode($intent->wrappedKey));
            $identity = BlobDataKey::identity($intent->company, $intent->storageKey, $intent->sha256, $intent->size);
            $this->cipher->encrypt($source, $ciphertext, $intent->size, $identity, $dek);
            rewind($ciphertext);
            $hash = hash_init('sha256');
            hash_update_stream($hash, $ciphertext);
            rewind($ciphertext);
            $written = $this->storage->writeObject($intent->storageKey, $ciphertext, $intent->disk, true, [
                'ChecksumSHA256' => base64_encode(hash_final($hash, true)),
            ]);
            if ($written !== null) {
                return $written;
            }
        } finally {
            if ($dek !== null) {
                sodium_memzero($dek);
            }
            if (is_resource($source)) {
                fclose($source);
            }
            fclose($ciphertext);
        }

        $existing = $this->storage->identify($intent->storageKey, $intent->disk)
            ?? throw new RuntimeException('The conflicting Vault object cannot be identified.');

        return $this->verifyExisting($intent, $existing);
    }

    /** @param array{version: string, etag: string} $identity @return array{version: string, etag: string} */
    private function verifyExisting(VaultBlob $intent, array $identity): array
    {
        $blob = new VaultBlob(
            $intent->id,
            $intent->company,
            $intent->scopeKey,
            $intent->storageKey,
            $intent->sha256,
            $intent->size,
            $intent->disk,
            $identity['version'],
            $identity['etag'],
            $intent->keyId,
            $intent->wrappedKey,
        );
        $stream = $this->blobs->open($blob);
        try {
            $hash = hash_init('sha256');
            $size = hash_update_stream($hash, $stream);
            if ($size !== $intent->size || !hash_equals($intent->sha256, hash_final($hash))) {
                throw new RuntimeException('Vault CAS conflict disagrees with staged content.');
            }

            return $identity;
        } finally {
            fclose($stream);
        }
    }
}
